<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Derrière Cloudflare, sans `no-transform`, le proxy injecte son script Web
 * Analytics dans la page : un traceur chargé sans le consentement du visiteur
 * (Loi 25), que la CSP du site bloque de toute façon.
 */
final class SpaControllerTest extends WebTestCase
{
    public function testShellForbidsProxiesToInjectScripts(): void
    {
        $client = self::createClient();
        $client->request('GET', '/');

        self::assertResponseIsSuccessful();
        $cacheControl = (string) $client->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('no-transform', $cacheControl);
        // La coquille porte un jeton CSRF et pointe vers le dernier build :
        // jamais servie depuis un cache.
        self::assertStringContainsString('no-cache', $cacheControl);
    }

    public function testDeepLinkShellAlsoForbidsProxiesToInjectScripts(): void
    {
        $client = self::createClient();
        $client->request('GET', '/mentions-legales');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-transform', (string) $client->getResponse()->headers->get('Cache-Control'));
    }

    public function testNemotronPageHasItsOwnPreviewAndIsInTheSitemap(): void
    {
        $client = self::createClient();
        $client->request('GET', '/nemotron-mcp');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('property="og:title" content="nemotron-mcp', (string) $client->getResponse()->getContent());

        $client->request('GET', '/sitemap.xml');
        self::assertStringContainsString('/nemotron-mcp</loc>', (string) $client->getResponse()->getContent());
    }
}
