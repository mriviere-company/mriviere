<?php

declare(strict_types=1);

namespace App\Service\Pdf;

use App\Entity\Quote;

/**
 * Write-once storage of signed quote PDFs, outside public/. Files are never overwritten:
 * every signature gets a new, unguessable file name. Only bare file names are accepted on read.
 */
final readonly class SignedQuoteArchive
{
    /**
     * @throws \InvalidArgumentException when the directory is not an absolute path: a relative one
     *                                   resolves against PHP's working directory, i.e. public/ under
     *                                   the web server, and would publish the signed PDFs
     */
    public function __construct(private string $signedQuotesDir)
    {
        if (!str_starts_with($signedQuotesDir, '/')) {
            throw new \InvalidArgumentException(sprintf('The signed quotes directory must be an absolute path (SIGNED_QUOTES_DIR), "%s" given.', $signedQuotesDir));
        }
    }

    /** @return string the file name, relative to the archive directory */
    public function store(Quote $quote, string $bytes): string
    {
        $this->ensureDirectory();

        $name = sprintf(
            '%s-%s-%s.pdf',
            $quote->getId()->toRfc4122(),
            (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('YmdHis'),
            bin2hex(random_bytes(4)),
        );
        $path = $this->path($name);

        // 'x' fails if the file already exists: an archived PDF is never replaced.
        $handle = @fopen($path, 'xb');
        if ($handle === false) {
            throw new \RuntimeException(sprintf('Unable to create the signed quote file "%s".', $name));
        }
        $written = fwrite($handle, $bytes);
        fclose($handle);
        if ($written !== strlen($bytes)) {
            @unlink($path);
            throw new \RuntimeException(sprintf('Unable to write the signed quote file "%s".', $name));
        }

        return $name;
    }

    public function read(string $relativePath): string
    {
        $this->assertBareName($relativePath);
        $bytes = @file_get_contents($this->path($relativePath));
        if ($bytes === false) {
            throw new \RuntimeException(sprintf('Unable to read the signed quote file "%s".', $relativePath));
        }

        return $bytes;
    }

    public function exists(string $relativePath): bool
    {
        try {
            $this->assertBareName($relativePath);
        } catch (\InvalidArgumentException) {
            return false;
        }

        return is_file($this->path($relativePath));
    }

    private function assertBareName(string $relativePath): void
    {
        if ($relativePath === ''
            || str_contains($relativePath, '/')
            || str_contains($relativePath, '\\')
            || str_contains($relativePath, '..')
            || str_contains($relativePath, "\0")) {
            throw new \InvalidArgumentException('Invalid signed quote file name.');
        }
    }

    private function ensureDirectory(): void
    {
        if (!is_dir($this->signedQuotesDir) && !@mkdir($this->signedQuotesDir, 0750, true) && !is_dir($this->signedQuotesDir)) {
            throw new \RuntimeException(sprintf('Unable to create the signed quotes directory "%s".', $this->signedQuotesDir));
        }
    }

    private function path(string $name): string
    {
        return rtrim($this->signedQuotesDir, '/') . '/' . $name;
    }
}
