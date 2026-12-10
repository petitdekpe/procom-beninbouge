<?php

namespace App\Tests;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Page « Facturation » : grille tarifaire partagée aux clients WhatsApp.
 */
final class BillingPageTest extends WebTestCase
{
    public function testShowsTariffsWithBothVatBases(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/facturation');

        self::assertResponseIsSuccessful();
        $text = $crawler->filter('.bb-bill')->text();

        // Tarif communiqué en TTC : le HT est calculé (165 200 / 1,18 = 140 000).
        self::assertStringContainsString('165 200 FCFA TTC', $text);
        self::assertStringContainsString('soit 140 000 FCFA HT', $text);
        // Tarif communiqué en HT : le TTC est calculé (177 000 × 1,18 = 208 860).
        self::assertStringContainsString('177 000 FCFA HT', $text);
        self::assertStringContainsString('soit 208 860 FCFA TTC', $text);
        // Rediffusion SRTB et film documentaire.
        self::assertStringContainsString('Rediffusion possible', $text);
        self::assertStringContainsString('Sur devis', $text);
        self::assertCount(8, $crawler->filter('.bb-bill-grid')->eq(0)->filter('.bb-bill-card'));
        self::assertCount(3, $crawler->filter('.bb-bill-grid')->eq(1)->filter('.bb-bill-card'));
    }

    public function testPageIsNotIndexedNorInSitemap(): void
    {
        $client = static::createClient();
        $crawler = $client->request('GET', '/facturation');

        self::assertSame('noindex, nofollow', $crawler->filter('meta[name="robots"]')->attr('content'));

        $client->request('GET', '/sitemap.xml');
        self::assertStringNotContainsString('/facturation', (string) $client->getResponse()->getContent());
    }
}
