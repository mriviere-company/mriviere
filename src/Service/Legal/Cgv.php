<?php

declare(strict_types=1);

namespace App\Service\Legal;

final readonly class Cgv
{
    /**
     * @param list<array{title: string, body: string}> $sections
     */
    public function __construct(
        public string $version,
        public string $intro,
        public array $sections,
    ) {
    }

    /** Titres et corps séparés par des lignes vides — sert au hash de contenu. */
    public function plainText(): string
    {
        $parts = [$this->intro];
        foreach ($this->sections as $section) {
            $parts[] = $section['title'];
            $parts[] = $section['body'];
        }

        return implode("\n\n", $parts);
    }
}
