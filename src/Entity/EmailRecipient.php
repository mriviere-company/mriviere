<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\EmailRecipientRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Uid\Uuid;

/**
 * One row per email address that received a quote email: carries the target of the
 * signed unsubscribe link and, once confirmed, the permanent opt-out (CASL).
 * Independent from quotes, so links keep working after `app:quotes:delete`.
 */
#[ORM\Entity(repositoryClass: EmailRecipientRepository::class)]
#[ORM\Table(name: 'email_recipients')]
#[ORM\UniqueConstraint(name: 'uniq_email_recipients_email', columns: ['email'])]
class EmailRecipient
{
    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    private Uuid $id;

    #[ORM\Column(type: 'string', length: 180)]
    private string $email;

    #[ORM\Column(type: 'datetime_immutable', name: 'created_at')]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetime_immutable', name: 'unsubscribed_at', nullable: true)]
    private ?\DateTimeImmutable $unsubscribedAt = null;

    public function __construct(string $email)
    {
        $this->id = Uuid::v7();
        $this->email = self::normalize($email);
        $this->createdAt = new \DateTimeImmutable();
    }

    public static function normalize(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public function getId(): Uuid { return $this->id; }
    public function getEmail(): string { return $this->email; }
    public function getCreatedAt(): \DateTimeImmutable { return $this->createdAt; }
    public function getUnsubscribedAt(): ?\DateTimeImmutable { return $this->unsubscribedAt; }
    public function isUnsubscribed(): bool { return $this->unsubscribedAt !== null; }

    /**
     * The person asked for a quote again through the public form after opting out: the new
     * email carries a working link again, and a new confirmation records a new date.
     */
    public function resubscribe(): void
    {
        $this->unsubscribedAt = null;
    }

    /** True only the first time: a second confirmation keeps the original date. */
    public function unsubscribe(\DateTimeImmutable $now): bool
    {
        if ($this->unsubscribedAt !== null) {
            return false;
        }
        $this->unsubscribedAt = $now;

        return true;
    }
}
