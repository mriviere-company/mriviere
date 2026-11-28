<?php

declare(strict_types=1);

namespace App\Service\Legal;

final class CgvProvider
{
    private const DEFAULT_LOCALE = 'fr';
    private const SUPPORTED_LOCALES = ['fr', 'en'];

    /** @var array<string, Cgv> */
    private array $cache = [];

    public function __construct(private readonly string $projectDir)
    {
    }

    public function forLocale(string $locale): Cgv
    {
        if (!in_array($locale, self::SUPPORTED_LOCALES, true)) {
            $locale = self::DEFAULT_LOCALE;
        }

        return $this->cache[$locale] ??= $this->load($locale);
    }

    public function currentVersion(): string
    {
        return $this->forLocale(self::DEFAULT_LOCALE)->version;
    }

    private function load(string $locale): Cgv
    {
        $path = sprintf('%s/config/legal/cgv.%s.json', $this->projectDir, $locale);
        $raw = file_get_contents($path);
        if (false === $raw) {
            throw new \RuntimeException(sprintf('Unable to read CGV file "%s".', $path));
        }

        /** @var array{version: string, intro: string, sections: list<array{title: string, body: string}>} $data */
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        return new Cgv($data['version'], $data['intro'], $data['sections']);
    }
}
