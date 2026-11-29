<?php

declare(strict_types=1);

namespace App\Controller\Api;

use Psr\Log\LoggerInterface;
use App\Dto\QuoteRequest;
use App\Entity\Quote;
use App\Repository\PackageRepository;
use App\Exception\InvalidPaymentLink;
use App\Exception\InvalidQuoteTransition;
use App\Exception\PaymentAlreadyInProgress;
use App\Exception\PaymentLinkExpired;
use App\Repository\QuoteRepository;
use App\Repository\QuoteSignatureRepository;
use App\Service\Legal\CgvProvider;
use App\Service\Pdf\SignedQuoteArchive;
use App\Service\Quote\PaymentLinkTokens;
use App\Service\Quote\QuoteCheckoutService;
use App\Service\Quote\QuoteSignatureService;
use App\Util\EmailMasker;
use App\Service\MailerService;
use App\Service\RequestPayloadDeserializer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

#[Route('/api/quotes', name: 'api_quotes_')]
final class QuoteController extends AbstractController
{
    public function __construct(
        private readonly RequestPayloadDeserializer $deserializer,
        private readonly EntityManagerInterface $em,
        private readonly PackageRepository $packages,
        private readonly QuoteRepository $quotes,
        private readonly MailerService $mailer,
        private readonly RateLimiterFactory $quoteLimiter,
        private readonly RateLimiterFactory $quotePaymentLimiter,
        private readonly QuoteSignatureRepository $signatures,
        private readonly PaymentLinkTokens $tokens,
        private readonly QuoteSignatureService $signatureService,
        private readonly QuoteCheckoutService $checkoutService,
        private readonly CgvProvider $cgv,
        private readonly LoggerInterface $logger,
        private readonly SignedQuoteArchive $archive,
    ) {
    }

    #[Route('', name: 'create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $limit = $this->quoteLimiter->create($request->getClientIp() ?? 'anon')->consume();
        if (!$limit->isAccepted()) {
            return $this->json(['error' => 'Trop de demandes en peu de temps. Réessayez plus tard.'], 429);
        }

        [$dto, $errors] = $this->deserializer->deserializeAndValidate($request, QuoteRequest::class);
        if ($errors !== []) {
            return $this->json(['error' => 'Champs invalides.', 'fields' => $errors], 400);
        }
        \assert($dto instanceof QuoteRequest);

        $package = $dto->package !== null ? $this->packages->findOneBySlug($dto->package) : null;
        if ($package === null || !$package->isActive()) {
            return $this->json(['error' => 'Forfait introuvable.'], 404);
        }

        $quote = new Quote(
            package: $package,
            clientName: $dto->clientName,
            clientEmail: $dto->clientEmail,
            clientPhone: $dto->clientPhone,
            projectDescription: $dto->projectDescription,
        );
        $quote->setClientCompany($dto->clientCompany);
        $quote->setClientAddress($dto->clientAddress);
        $quote->setOptions($dto->options);
        $quote->setIp($request->getClientIp());
        $quote->setLocale($dto->locale);

        $this->em->persist($quote);
        $this->em->flush();

        try {
            $this->mailer->sendQuoteClientReceipt($quote);
            $this->mailer->sendQuoteAdminNotification($quote);
        } catch (\Throwable $e) {
            // Persistance OK : la demande reste visible dans l'admin, mais l'échec doit laisser une trace.
            $this->logger->error('Envoi des courriels de demande de devis impossible : ' . $e->getMessage(), ['quote' => (string) $quote->getId(), 'exception' => $e]);
        }

        return $this->json([
            'id' => (string) $quote->getId(),
            'status' => 'pending',
        ], 201);
    }

    #[Route('/{id}', name: 'show', methods: ['GET'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function show(string $id): JsonResponse
    {
        try {
            $uuid = Uuid::fromString($id);
        } catch (\Throwable) {
            return $this->json(['error' => 'Identifiant invalide.'], 400);
        }

        $quote = $this->quotes->findById($uuid);
        if ($quote === null) {
            return $this->json(['error' => 'Devis introuvable.'], 404);
        }

        return $this->json([
            'id' => (string) $quote->getId(),
            'status' => $quote->getStatus()->value,
            'maskedEmail' => EmailMasker::mask($quote->getClientEmail()),
        ]);
    }

    #[Route('/{id}/payment', name: 'payment', methods: ['GET'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function payment(Request $request, string $id): JsonResponse
    {
        if ($limited = $this->rateLimited($request)) {
            return $limited;
        }
        $quote = $this->findByToken($id, $request->query->getString('t'));
        if ($quote === null) {
            return $this->linkInvalid();
        }

        return $this->json($this->paymentView($quote));
    }

    #[Route('/{id}/sign', name: 'sign', methods: ['POST'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function sign(Request $request, string $id): JsonResponse
    {
        if ($limited = $this->rateLimited($request)) {
            return $limited;
        }
        $quote = $this->findById($id);
        if ($quote === null) {
            return $this->linkInvalid();
        }
        $data = $this->jsonBody($request);

        try {
            $this->signatureService->sign(
                $quote,
                $this->str($data, 't'),
                $this->str($data, 'signerName'),
                ($data['accepted'] ?? false) === true,
                $this->str($data, 'signature'),
                $request->getClientIp() ?? '',
                (string) $request->headers->get('User-Agent', ''),
            );
        } catch (InvalidPaymentLink) {
            return $this->linkInvalid();
        } catch (PaymentLinkExpired) {
            return $this->json(['error' => 'link_expired'], 410);
        } catch (InvalidQuoteTransition) {
            return $this->json(['error' => 'not_signable', 'status' => $quote->getStatus()->value], 409);
        } catch (\InvalidArgumentException) {
            return $this->json(['error' => 'invalid_signature'], 400);
        }

        return $this->json($this->paymentView($quote));
    }

    #[Route('/{id}/checkout', name: 'checkout', methods: ['POST'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function checkout(Request $request, string $id): JsonResponse
    {
        if ($limited = $this->rateLimited($request)) {
            return $limited;
        }
        $quote = $this->findById($id);
        if ($quote === null) {
            return $this->linkInvalid();
        }

        try {
            $url = $this->checkoutService->checkoutUrl($quote, $this->str($this->jsonBody($request), 't'));
        } catch (InvalidPaymentLink) {
            return $this->linkInvalid();
        } catch (PaymentLinkExpired) {
            return $this->json(['error' => 'link_expired'], 410);
        } catch (InvalidQuoteTransition) {
            return $this->json(['error' => 'not_payable', 'status' => $quote->getStatus()->value], 409);
        } catch (PaymentAlreadyInProgress) {
            return $this->json(['error' => 'payment_processing'], 409);
        }

        return $this->json(['checkoutUrl' => $url]);
    }

    #[Route('/{id}/signed-pdf', name: 'signed_pdf', methods: ['GET'], requirements: ['id' => '[0-9a-fA-F-]{36}'])]
    public function signedPdf(Request $request, string $id): Response
    {
        if ($limited = $this->rateLimited($request)) {
            return $limited;
        }
        $quote = $this->findByToken($id, $request->query->getString('t'));
        $signature = $quote === null ? null : $this->signatures->findCurrentFor($quote);
        $path = $signature?->getPdfPath();
        if ($quote === null || $path === null || !$this->archive->exists($path)) {
            return $this->json(['error' => 'not_found'], 404);
        }

        return new Response($this->archive->read($path), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => sprintf('attachment; filename="devis-signe-%s.pdf"', $quote->getId()->toRfc4122()),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function rateLimited(Request $request): ?JsonResponse
    {
        $limit = $this->quotePaymentLimiter->create($request->getClientIp() ?? 'anon')->consume();

        return $limit->isAccepted() ? null : $this->json(['error' => 'rate_limited'], 429);
    }

    private function linkInvalid(): JsonResponse
    {
        return $this->json(['error' => 'link_invalid'], 404);
    }

    private function findById(string $id): ?Quote
    {
        try {
            return $this->quotes->findById(Uuid::fromString($id));
        } catch (\Throwable) {
            return null;
        }
    }

    private function findByToken(string $id, string $rawToken): ?Quote
    {
        $quote = $this->findById($id);

        return $quote !== null && $this->tokens->matches($quote, $rawToken) ? $quote : null;
    }

    /** @return array<string, mixed> */
    private function jsonBody(Request $request): array
    {
        try {
            return $request->toArray();
        } catch (\Throwable) {
            return [];
        }
    }

    /** @param array<string, mixed> $data */
    private function str(array $data, string $key): string
    {
        $value = $data[$key] ?? '';

        return is_string($value) ? $value : '';
    }

    /** @return array<string, mixed> */
    private function paymentView(Quote $quote): array
    {
        $package = $quote->getPackage();
        $signature = $this->signatures->findCurrentFor($quote);

        return [
            'id' => (string) $quote->getId(),
            'status' => $quote->getStatus()->value,
            'expired' => $quote->isPaymentLinkExpired($this->tokens->now()),
            'locale' => $quote->getLocale(),
            'clientName' => $quote->getClientName(),
            'package' => ['slug' => $package->getSlug()->value, 'name' => $package->getName(), 'maxPages' => $package->getMaxPages()],
            'totalOneShot' => $quote->getTotalOneShotCents(),
            'totalMonthly' => $quote->getTotalMonthlyCents(),
            'deposit' => $quote->getDepositCents(),
            'dueNow' => $quote->getDepositCents() + $quote->getTotalMonthlyCents(),
            'adminMessage' => $quote->getAdminMessage(),
            'expiresAt' => $quote->getPaymentTokenExpiresAt()?->format(\DateTimeInterface::ATOM),
            'cgvVersion' => $this->cgv->forLocale($quote->getLocale())->version,
            'signature' => $signature === null ? null : [
                'signerName' => $signature->getSignerName(),
                'signedAt' => $signature->getSignedAt()->format(\DateTimeInterface::ATOM),
            ],
        ];
    }
}
