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

        // A completed session may still be waiting for its funds. Cards never are: no status change, only a trace.
        $paymentStatus = $session->payment_status ?? null;
        if ($paymentStatus !== 'paid') {
            $this->logger->warning('Checkout completed without funds', ['quote' => (string) $quote->getId(), 'session' => $sessionId, 'paymentStatus' => $paymentStatus]);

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

            // After a refused card, Stripe announces the subscription before the payment: its event has already been handled.
            $alreadyAnnounced = $subscriptionId !== null && $subscriptionId === $quote->getStripeSubscriptionId();
            $quote->setStatus($alreadyAnnounced ? QuoteStatus::Active : QuoteStatus::DepositPaid);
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
        $subscriptionId = (string) $event->data->object->id;
        $quote = $this->findByMetadata($event);
        if ($quote === null) {
            return;
        }

        $this->em->wrapInTransaction(function () use ($quote, $subscriptionId): void {
            $this->em->refresh($quote, LockMode::PESSIMISTIC_WRITE);
            if (self::followsAnotherSubscription($quote, $subscriptionId)) {
                // Second payment (onCheckoutCompleted sends the alert): the quote keeps following its first subscription.
                return;
            }
            $quote->setStripeSubscriptionId($subscriptionId);
            if ($quote->getStatus() === QuoteStatus::DepositPaid) {
                $quote->setStatus(QuoteStatus::Active);
            }
        });
    }

    /** Stripe ends a subscription that was never paid without sending this event: here, the client did pay. */
    private function onSubscriptionDeleted(Event $event): void
    {
        $subscription = CancelledSubscription::fromStripe($event->data->object);
        $quote = $this->quotes->findBySubscription($subscription->subscriptionId) ?? $this->findByMetadata($event);
        if ($quote === null) {
            return;
        }

        // Same lock as a payment: of two deliveries of the event, only one finds a running quote and sends the alert.
        $cancelled = $this->em->wrapInTransaction(function () use ($quote, $subscription): bool {
            $this->em->refresh($quote, LockMode::PESSIMISTIC_WRITE);
            // `signed`: the payment event is late. Once cancelled, it will be treated as a replay.
            $running = in_array($quote->getStatus(), [QuoteStatus::Signed, QuoteStatus::DepositPaid, QuoteStatus::Active], true);
            if (!$running || self::followsAnotherSubscription($quote, $subscription->subscriptionId)) {
                return false;
            }
            $quote->setStripeSubscriptionId($subscription->subscriptionId);
            $quote->setStatus(QuoteStatus::Cancelled);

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

    private function findByMetadata(Event $event): ?Quote
    {
        $quoteId = $event->data->object->metadata['quote_id'] ?? null;

        return is_string($quoteId) ? $this->quotes->findByClientReference($quoteId) : null;
    }

    /** True when a paid quote is tied to another subscription than this one (the client paid twice). */
    private static function followsAnotherSubscription(Quote $quote, string $subscriptionId): bool
    {
        $recordedId = $quote->getStripeSubscriptionId();

        return $recordedId !== null && $recordedId !== $subscriptionId && in_array($quote->getStatus(), self::PAID_STATUSES, true);
    }

    private function onInvoiceFailed(Event $event): void
    {
        $invoice = FailedInvoice::fromStripe($event->data->object);
        $quote = $invoice === null ? null : $this->quotes->findBySubscription($invoice->subscriptionId);
        if ($invoice === null || $quote === null) {
            return;
        }
        if ($invoice->firstPayment && in_array($quote->getStatus(), self::PAID_STATUSES, true)) {
            // Delivered late: the client has paid with another card since.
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
