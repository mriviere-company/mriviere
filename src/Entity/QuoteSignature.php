<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\QuoteSignatureRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: QuoteSignatureRepository::class)]
#[ORM\Table(name: 'quote_signatures')]
class QuoteSignature
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Quote::class)]
    #[ORM\JoinColumn(name: 'quote_id', nullable: false, onDelete: 'CASCADE')]
    private Quote $quote;

    #[ORM\Column(type: 'string', length: 128, name: 'signer_name')]
    private string $signerName;

    #[ORM\Column(type: 'text', length: 4294967295, name: 'signature_png_base64')]
    private string $signatureBase64;

    #[ORM\Column(type: 'string', length: 180, name: 'signer_email')]
    private string $signerEmail;

    #[ORM\Column(type: 'string', length: 45)]
    private string $ip;

    #[ORM\Column(type: 'string', length: 255, name: 'user_agent')]
    private string $userAgent;

    #[ORM\Column(type: 'string', length: 32, name: 'cgv_version')]
    private string $cgvVersion;

    #[ORM\Column(type: 'string', length: 5)]
    private string $locale;

    #[ORM\Column(type: 'string', length: 64, name: 'content_hash', options: ['fixed' => true])]
    private string $contentHash;

    #[ORM\Column(type: 'string', length: 255, name: 'pdf_path', nullable: true)]
    private ?string $pdfPath = null;

    #[ORM\Column(type: 'string', length: 64, name: 'pdf_sha256', nullable: true, options: ['fixed' => true])]
    private ?string $pdfSha256 = null;

    #[ORM\Column(type: 'datetime_immutable', name: 'signed_at')]
    private \DateTimeImmutable $signedAt;

    #[ORM\Column(type: 'datetime_immutable', name: 'invalidated_at', nullable: true)]
    private ?\DateTimeImmutable $invalidatedAt = null;

    public function __construct(
        Quote $quote,
        string $signerName,
        string $signatureBase64,
        string $signerEmail,
        string $ip,
        string $userAgent,
        string $cgvVersion,
        string $locale,
        string $contentHash,
        \DateTimeImmutable $signedAt,
    ) {
        $this->quote = $quote;
        $this->signerName = $signerName;
        $this->signatureBase64 = $signatureBase64;
        $this->signerEmail = $signerEmail;
        $this->ip = $ip;
        $this->userAgent = mb_substr($userAgent, 0, 255);
        $this->cgvVersion = $cgvVersion;
        $this->locale = $locale;
        $this->contentHash = $contentHash;
        $this->signedAt = $signedAt;
    }

    public function attachPdf(string $relativePath, string $sha256): void
    {
        $this->pdfPath = $relativePath;
        $this->pdfSha256 = $sha256;
    }

    public function invalidate(\DateTimeImmutable $at): void
    {
        $this->invalidatedAt = $at;
    }

    public function isCurrent(): bool
    {
        return $this->invalidatedAt === null;
    }

    public function getId(): ?int { return $this->id; }
    public function getQuote(): Quote { return $this->quote; }
    public function getSignerName(): string { return $this->signerName; }
    public function getSignatureBase64(): string { return $this->signatureBase64; }
    public function getSignerEmail(): string { return $this->signerEmail; }
    public function getIp(): string { return $this->ip; }
    public function getUserAgent(): string { return $this->userAgent; }
    public function getCgvVersion(): string { return $this->cgvVersion; }
    public function getLocale(): string { return $this->locale; }
    public function getContentHash(): string { return $this->contentHash; }
    public function getPdfPath(): ?string { return $this->pdfPath; }
    public function getPdfSha256(): ?string { return $this->pdfSha256; }
    public function getSignedAt(): \DateTimeImmutable { return $this->signedAt; }
    public function getInvalidatedAt(): ?\DateTimeImmutable { return $this->invalidatedAt; }
}
