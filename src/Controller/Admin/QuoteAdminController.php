<?php

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Dto\AcceptQuoteRequest;
use App\Dto\CreatePhoneQuoteRequest;
use App\Dto\DeclineQuoteRequest;
use App\Entity\EmailRecipient;
use App\Entity\Quote;
use App\Entity\QuoteSignature;
use App\Exception\InvalidQuoteTransition;
use App\Repository\EmailRecipientRepository;
use App\Repository\PackageRepository;
use App\Repository\QuoteRepository;
use App\Repository\QuoteSignatureRepository;
use App\Service\Pdf\SignedQuoteArchive;
use App\Service\Quote\PaymentLinkTokens;
use App\Service\Quote\PhoneQuoteIssuer;
use App\Service\Quote\QuoteReviewService;
use App\Service\RequestPayloadDeserializer;
use App\Service\Unsubscribe\UnsubscribeList;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

#[Route('/api/admin/quotes', name: 'api_admin_quotes_')]
#[IsGranted('ROLE_ADMIN')]
final class QuoteAdminController extends AbstractController
{
    public function __construct(
        private readonly QuoteRepository $quotes,
        private readonly QuoteSignatureRepository $signatures,
        private readonly PackageRepository $packages,
        private readonly QuoteReviewService $review,
        private readonly RequestPayloadDeserializer $deserializer,
        private readonly PaymentLinkTokens $tokens,
        private readonly SignedQuoteArchive $archive,
        private readonly PhoneQuoteIssuer $phoneQuotes,
        private readonly UnsubscribeList $unsubscribe,
        private readonly EmailRecipientRepository $recipients,
    ) {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        $now = $this->tokens->now();
        $quotes = $this->quotes->findRecent();
        $unsubscribed = $this->recipients->unsubscribedAmong(array_map(static fn (Quote $q) => $q->getClientEmail(), $quotes));
        $items = array_map(fn (Quote $q) => [
            'id' => (string) $q->getId(),
            'package' => $q->getPackage()->getSlug()->value,
            'clientName' => $q->getClientName(),
            'clientEmail' => $q->getClientEmail(),
            'status' => $q->getStatus()->value,
            'origin' => $q->getOrigin()->value,
            'totalOneShot' => $q->getTotalOneShotCents(),
            'totalMonthly' => $q->getTotalMonthlyCents(),
            'paymentLinkExpired' => $q->isPaymentLinkExpired($now),
            'createdAt' => $q->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'clientUnsubscribed' => isset($unsubscribed[EmailRecipient::normalize($q->getClientEmail())]),
        ], $quotes);

        return $this->json(['quotes' => $items]);
    }

    #[Route('', name: 'create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        [$dto, $errors] = $this->deserializer->deserializeAndValidate($request, CreatePhoneQuoteRequest::class);
        if ($errors !== []) {
            return $this->json(['error' => 'Champs invalides.', 'fields' => $errors], 400);
        }
        \assert($dto instanceof CreatePhoneQuoteRequest && $dto->package !== null);

        $package = $this->packages->findOneBySlug($dto->package);
        if ($package === null || !$package->isActive()) {
            return $this->json(['error' => 'Champs invalides.', 'fields' => ['package' => 'Forfait inactif ou introuvable.']], 400);
        }
        $since = $this->unsubscribe->unsubscribedAt($dto->clientEmail);
        if ($since !== null) {
            return $this->unsubscribed($since);
        }

        ['quote' => $q, 'mailSent' => $mailSent] = $this->phoneQuotes->issue($dto, $package);

        return $this->json([...$this->detail($q), 'mailSent' => $mailSent], 201);
    }

    #[Route('/{id}', name: 'show', methods: ['GET'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function show(string $id): JsonResponse
    {
        try {
            $uuid = Uuid::fromString($id);
        } catch (\Throwable) {
            return $this->json(['error' => 'Identifiant invalide.'], 400);
        }

        $q = $this->quotes->findById($uuid);
        if ($q === null) {
            return $this->json(['error' => 'Devis introuvable.'], 404);
        }

        return $this->json($this->detail($q));
    }

    #[Route('/{id}/accept', name: 'accept', methods: ['POST'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function accept(string $id, Request $request): JsonResponse
    {
        $q = $this->find($id);
        if ($q === null) {
            return $this->json(['error' => 'Devis introuvable.'], 404);
        }

        [$dto, $errors] = $this->deserializer->deserializeAndValidate($request, AcceptQuoteRequest::class);
        if ($errors !== []) {
            return $this->json(['error' => 'Champs invalides.', 'fields' => $errors], 400);
        }
        \assert($dto instanceof AcceptQuoteRequest && $dto->package !== null);

        $package = $this->packages->findOneBySlug($dto->package);
        if ($package === null || !$package->isActive()) {
            return $this->json(['error' => 'Champs invalides.', 'fields' => ['package' => 'Forfait inactif ou introuvable.']], 400);
        }
        $since = $this->unsubscribe->blockedSince($q);
        if ($since !== null) {
            return $this->unsubscribed($since);
        }

        try {
            $mailSent = $this->review->accept($q, $package, $dto->totalOneShot, $dto->totalMonthly, $this->clean($dto->message));
        } catch (InvalidQuoteTransition) {
            return $this->conflict($q);
        }

        return $this->json([...$this->detail($q), 'mailSent' => $mailSent]);
    }

    #[Route('/{id}/decline', name: 'decline', methods: ['POST'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function decline(string $id, Request $request): JsonResponse
    {
        $q = $this->find($id);
        if ($q === null) {
            return $this->json(['error' => 'Devis introuvable.'], 404);
        }

        $dto = new DeclineQuoteRequest();
        if ($request->getContent() !== '') {
            [$parsed, $errors] = $this->deserializer->deserializeAndValidate($request, DeclineQuoteRequest::class);
            if ($errors !== []) {
                return $this->json(['error' => 'Champs invalides.', 'fields' => $errors], 400);
            }
            \assert($parsed instanceof DeclineQuoteRequest);
            $dto = $parsed;
        }

        try {
            $this->review->decline($q, $this->clean($dto->message));
        } catch (InvalidQuoteTransition) {
            return $this->conflict($q);
        }

        return $this->json($this->detail($q));
    }

    #[Route('/{id}/signatures/{signatureId}/pdf', name: 'signature_pdf', methods: ['GET'], requirements: ['id' => '[0-9a-fA-F-]{36}', 'signatureId' => '\d+'])]
    public function signaturePdf(string $id, int $signatureId): Response
    {
        $q = $this->find($id);
        $signature = $q === null ? null : $this->signatures->findOneForQuote($q, $signatureId);
        $path = $signature?->getPdfPath();
        if ($q === null || $path === null || !$this->archive->exists($path)) {
            return $this->json(['error' => 'PDF introuvable.'], 404);
        }

        $filename = sprintf('devis-%s-signature-%d.pdf', substr((string) $q->getId(), 0, 8), $signatureId);

        return new Response($this->archive->read($path), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function find(string $id): ?Quote
    {
        try {
            return $this->quotes->findById(Uuid::fromString($id));
        } catch (\Throwable) {
            return null;
        }
    }

    private function clean(?string $message): ?string
    {
        $message = $message === null ? null : trim($message);

        return $message === '' ? null : $message;
    }

    private function unsubscribed(\DateTimeImmutable $since): JsonResponse
    {
        return $this->json(['error' => sprintf('Cette adresse s\'est désabonnée le %s : aucun devis ne peut lui être envoyé par courriel.', $since->format('Y-m-d'))], 409);
    }

    private function conflict(Quote $q): JsonResponse
    {
        return $this->json(['error' => sprintf('Transition impossible depuis le statut %s.', $q->getStatus()->value)], 409);
    }

    /** @return array<string, mixed> */
    private function detail(Quote $q): array
    {
        return [
            'id' => (string) $q->getId(),
            'package' => $q->getPackage()->getSlug()->value,
            'clientName' => $q->getClientName(),
            'clientCompany' => $q->getClientCompany(),
            'clientEmail' => $q->getClientEmail(),
            'clientPhone' => $q->getClientPhone(),
            'clientAddress' => $q->getClientAddress(),
            'projectDescription' => $q->getProjectDescription(),
            'totalOneShot' => $q->getTotalOneShotCents(),
            'totalMonthly' => $q->getTotalMonthlyCents(),
            'status' => $q->getStatus()->value,
            'origin' => $q->getOrigin()->value,
            'clientUnsubscribedAt' => $this->unsubscribe->unsubscribedAt($q->getClientEmail())?->format(\DateTimeInterface::ATOM),
            'createdAt' => $q->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'stripeCheckoutSessionId' => $q->getStripeCheckoutSessionId(),
            'stripeSubscriptionId' => $q->getStripeSubscriptionId(),
            'adminMessage' => $q->getAdminMessage(),
            'acceptedAt' => $q->getAcceptedAt()?->format(\DateTimeInterface::ATOM),
            'paymentLinkExpiresAt' => $q->getPaymentTokenExpiresAt()?->format(\DateTimeInterface::ATOM),
            'paymentLinkExpired' => $q->isPaymentLinkExpired($this->tokens->now()),
            'signatures' => array_map(static fn (QuoteSignature $s) => [
                'id' => $s->getId(),
                'signerName' => $s->getSignerName(),
                'signedAt' => $s->getSignedAt()->format(\DateTimeInterface::ATOM),
                'ip' => $s->getIp(),
                'invalidatedAt' => $s->getInvalidatedAt()?->format(\DateTimeInterface::ATOM),
                'current' => $s->isCurrent(),
                'hasPdf' => $s->getPdfPath() !== null,
            ], $this->signatures->findAllFor($q)),
        ];
    }
}
