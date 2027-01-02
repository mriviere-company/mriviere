<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The site lives at https://rivierematthieu.com only; www is redirected there by the root .htaccess. */
final class PublicAddressTest extends TestCase
{
    private static function read(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/' . $path);
    }

    public function testRobotsPointsToTheSitemapWithoutWww(): void
    {
        self::assertMatchesRegularExpression('~^Sitemap: https://rivierematthieu\.com/sitemap\.xml\r?$~m', self::read('public/robots.txt'));
    }

    public function testNoDisplayedTextMentionsWww(): void
    {
        foreach (['assets/locales/fr.json', 'assets/locales/en.json', 'config/legal/cgv.fr.json', 'config/legal/cgv.en.json'] as $file) {
            self::assertStringNotContainsString('www.rivierematthieu', self::read($file), $file);
        }
    }

    /** exemple. and periples. live in subfolders of the same public_html and may inherit this file. */
    #[DataProvider('hosts')]
    public function testOnlyTheWwwHostIsRedirected(string $host, bool $redirected): void
    {
        $found = preg_match('~RewriteCond %\{HTTP_HOST\} (\S+) \[NC\]\s+RewriteRule \^ https://rivierematthieu\.com%\{REQUEST_URI\} \[R=301,L\]~', self::read('.htaccess'), $rule);

        self::assertSame(1, $found, 'The root .htaccess must redirect www to the bare domain.');
        self::assertSame($redirected, preg_match('~' . $rule[1] . '~i', $host) === 1);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function hosts(): iterable
    {
        yield 'www' => ['www.rivierematthieu.com', true];
        yield 'upper case' => ['WWW.RiviereMatthieu.com', true];
        yield 'bare domain' => ['rivierematthieu.com', false];
        yield 'exemple' => ['exemple.rivierematthieu.com', false];
        yield 'periples' => ['periples.rivierematthieu.com', false];
        yield 'www of a subdomain' => ['www.exemple.rivierematthieu.com', false];
        yield 'look-alike' => ['www.rivierematthieu.com.example.net', false];
    }
}
