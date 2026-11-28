<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Legal;

use App\Service\Legal\CgvProvider;
use PHPUnit\Framework\TestCase;

final class CgvProviderTest extends TestCase
{
    private CgvProvider $provider;

    protected function setUp(): void
    {
        $this->provider = new CgvProvider(dirname(__DIR__, 4));
    }

    public function testBothLocalesLoad(): void
    {
        foreach (['fr', 'en'] as $locale) {
            $cgv = $this->provider->forLocale($locale);
            self::assertNotSame('', $cgv->intro);
            self::assertCount(9, $cgv->sections);
        }
    }

    public function testLocalesShareVersionAndStructure(): void
    {
        $fr = $this->provider->forLocale('fr');
        $en = $this->provider->forLocale('en');
        self::assertSame($fr->version, $en->version);
        self::assertCount(count($fr->sections), $en->sections);
        self::assertSame($fr->version, $this->provider->currentVersion());
    }

    public function testUnknownLocaleFallsBackToFrench(): void
    {
        self::assertEquals($this->provider->forLocale('fr'), $this->provider->forLocale('de'));
    }

    public function testPlainTextContainsEveryTitle(): void
    {
        $cgv = $this->provider->forLocale('en');
        $text = $cgv->plainText();
        foreach ($cgv->sections as $section) {
            self::assertStringContainsString($section['title'], $text);
            self::assertStringContainsString($section['body'], $text);
        }
    }
}
