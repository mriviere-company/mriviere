<?php

declare(strict_types=1);

namespace App\Controller;

use App\Config\QuoteStatus;
use App\Entity\Quote;
use App\Repository\QuoteRepository;
use App\Service\MailerService;
use App\Service\Payment\CancelledSubscription;
use App\Service\Payment\FailedInvoice;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Stripe\Event;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

final class StripeWebhookController extends AbstractController
{
    /** Statuses reached once the client has paid. The payment and its Stripe ids are then recorded for good. */
    private const PAID_STATUSES = [QuoteStatus::DepositPaid, QuoteStatus::Active, QuoteStatus::Cancelled];

    public function __construct(
        private readonly QuoteRepository $quotes,
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
        private readonly MailerService $mailer,
        private readonly string $stripeWebhookSecret,
    ) {
    }

    #[Route('/stripe/webhook', name: 'stripe_webhook', methods: ['POST'])]
    public function webhook(Request $request): JsonResponse
    {
        $payload = $request->getContent();
        $signature = $request->headers->get('Stripe-Signature') ?? '';

        try {
            $event = Webhook::constructEvent($payload, $signature, $this->stripeWebhookSecret);
        } catch (SignatureVerificationException $e) {
            $this->logger->warning('Stripe signature invalid', ['error' => $e->getMessage()]);
            return $this->json(['error' => 'Signature invalide.'], 400);
        } catch (\UnexpectedValueException $e) {
            return $this->json(['error' => 'Payload invalide.'], 400);
        }

        match ($event->type) {
            'checkout.session.completed' => $this->onCheckoutCompleted($event),
            'customer.subscription.created' => $this->onSubscriptionCreated($event),
            'customer.subscription.deleted' => $this->onSubscriptionDeleted($event),
            'invoice.payment_failed' => $this->onInvoiceFailed($event),
            default => null,
        };

        return $this->json(['received' => true]);
    }

    private function onCheckoutCompleted(Event $event): void
    {
        $session = $event->data->object;
        $sessionId = (string) $session->id;
        $quote = $this->quotes->findByCheckoutSession($sessionId);
        if ($quote === null && is_string($session->client_reference_id ?? null)) {
            $quote = $this->quotes->findByClientReference($session->client_reference_id);
        }
        if ($quote === null) {
            $metaQuoteId = $session->metadata['quote_id'] ?? null;
            if (is_string($metaQuoteId)) {
                $quote = $this->quotes->findByClientReference($metaQuoteId);
            }
        }
        if ($quote === null) {
            return;
        }

        $subscriptionId = is_string($session->subscription ?? null) ? $session->subscription : null;
        $customerId = is_string($session->customer ?? null) ? $session->customer : null;

        // Read-decide-write under a row lock: a concurrent delivery of the same event (Stripe retries)
        // waits here, then sees the recorded payment and is treated as a replay.
        $unexpectedFrom = $this->em->wrapInTransaction(function () use ($quote, $sessionId, $subscriptionId, $customerId): ?QuoteStatus {
            $this->em->refresh($quote, LockMode::PESSIMISTIC_WRITE);
            $previousStatus = $quote->getStatus();

            if (in_array($previousStatus, self::PAID_STATUSES, true)) {
                // Already paid: the same session (or subscription) is a replay; another one is a second payment,
                // flagged without touching the recorded status or Stripe ids.
                $isReplay = $sessionId === $quote->getStripeCheckoutSessionId()
                    || ($subscriptionId !== null && $subscriptionId === $quote->getStripeSubscriptionId());

                return $isReplay ? null : $previousStatus;
            }

            $quote->setStatus(QuoteStatus::DepositPaid);
            if ($subscriptionId !== null) {
                $quote->setStripeSubscriptionId($subscriptionId);
            }
            if ($customerId !== null) {
                $quote->setStripeCustomerId($customerId);
            }
            $this->em->flush();

            return $previousStatus === QuoteStatus::Signed ? null : $previousStatus;
        });

        // After commit: the alert never holds the lock nor reports an unrecorded payment.
        if ($unexpectedFrom !== null) {
            $this->alertUnexpectedPayment($quote, $unexpectedFrom, $sessionId, $customerId, $subscriptionId);
        }
    }

    private function alertUnexpectedPayment(Quote $quote, QuoteStatus $previousStatus, string $sessionId, ?string $customerId, ?string $subscriptionId): void
    {
        $this->logger->warning('Unexpected Stripe payment on quote', [
            'quote' => (string) $quote->getId(),
            'previousStatus' => $previousStatus->value,
            'session' => $sessionId,
        ]);
        try {
            $this->mailer->sendUnexpectedPaymentAlert($quote, $previousStatus, $sessionId, $customerId, $subscriptionId);
        } catch (\Throwable $e) {
            $this->logger->error('Unexpected payment alert email failed', ['quote' => (string) $quote->getId(), 'error' => $e->getMessage()]);
        }
    }

    private function onSubscriptionCreated(Event $event): void
    {
        $sub = $event->data->object;
        $quoteId = $sub->metadata['quote_id'] ?? null;
        if (!is_string($quoteId)) {
            return;
        }

        try {
            $uuid = Uuid::fromString($quoteId);
        } catch (\Throwable) {
            return;
        }

        $quote = $this->quotes->findById($uuid);
        if ($quote === null) {
            return;
        }

        $subscriptionId = (string) $sub->id;
        $recordedId = $quote->getStripeSubscriptionId();
        if ($recordedId !== null && $recordedId !== $subscriptionId && in_array($quote->getStatus(), self::PAID_STATUSES, true)) {
            // Second payment (onCheckoutCompleted sends the alert): the quote keeps following its first subscription.
            return;
        }

        $quote->setStripeSubscriptionId($subscriptionId);
        if ($quote->getStatus() === QuoteStatus::DepositPaid) {
            $quote->setStatus(QuoteStatus::Active);
        }
        $this->em->flush();
    }

    private function onSubscriptionDeleted(Event $event): void
    {
        $subscription = CancelledSubscription::fromStripe($event->data->object);
        $quote = $this->quotes->findBySubscription($subscription->subscriptionId);
        if ($quote === null) {
            return;
        }

        // Same lock as a payment: of two deliveries of the event, only one finds a running quote and sends the alert.
        $cancelled = $this->em->wrapInTransaction(function () use ($quote): bool {
            $this->em->refresh($quote, LockMode::PESSIMISTIC_WRITE);
            if (!in_array($quote->getStatus(), [QuoteStatus::DepositPaid, QuoteStatus::Active], true)) {
                return false;
            }
            $quote->setStatus(QuoteStatus::Cancelled);
            $this->em->flush();

            return true;
        });
        if (!$cancelled) {
            return;
        }

        $this->logger->warning('Subscription cancelled', [
            'quote' => (string) $quote->getId(),
            'subscription' => $subscription->subscriptionId,
            'reason' => $subscription->reason,
        ]);
        try {
            $this->mailer->sendSubscriptionCancelledAlert($quote, $subscription);
        } catch (\Throwable $e) {
            $this->logger->error('Cancelled subscription alert email failed', ['quote' => (string) $quote->getId(), 'error' => $e->getMessage()]);
        }
    }

    private function onInvoiceFailed(Event $event): void
    {
        $invoice = FailedInvoice::fromStripe($event->data->object);
        $quote = $invoice === null ? null : $this->quotes->findBySubscription($invoice->subscriptionId);
        if ($invoice === null || $quote === null) {
            return;
        }

        $this->logger->warning('Invoice payment failed', [
            'quote' => (string) $quote->getId(),
            'subscription' => $invoice->subscriptionId,
            'attempt' => $invoice->attemptCount,
        ]);
        try {
            $this->mailer->sendInvoiceFailedAlert($quote, $invoice);
        } catch (\Throwable $e) {
            $this->logger->error('Failed payment alert email failed', ['quote' => (string) $quote->getId(), 'error' => $e->getMessage()]);
        }
    }
}
