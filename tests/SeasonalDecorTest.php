<?php

namespace App\Tests;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Décor de fête Init Seasonal (templates/base.html.twig, block seasonal) :
 * script chargé partout, décor permis seulement sur les pages publiques.
 */
final class SeasonalDecorTest extends WebTestCase
{
    public function testPublicPageAllowsTheDecor(): void
    {
        $client = static::createClient();
        $client->request('GET', '/documentheque');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('body[data-seasonal]');
        self::assertSelectorExists('script[src^="/assets/lib/init-seasonal"][defer]');
        self::assertStringContainsString("themes: ['christmas', 'newyear']", (string) $client->getResponse()->getContent());
    }

    public function testAdminLoginPageHasNoDecor(): void
    {
        $client = static::createClient();
        $client->request('GET', '/admin/connexion');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('body[data-seasonal]');
    }
}
