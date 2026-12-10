<?php

namespace App\Tests;

use App\Entity\RedirectLink;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Liens redirigés /liens/{slug}, sur la base de test (suffixe « _test »).
 */
final class RedirectLinkTest extends WebTestCase
{
    private const BROWSER = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120 Safari/537.36';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $connection = $this->em()->getConnection();
        self::assertMatchesRegularExpression('/_test(_[A-Za-z0-9]+)?$/', (string) $connection->getDatabase(), 'Les tests ne vident qu’une base de test.');

        $connection->executeStatement('DELETE FROM `redirect_link`');
    }

    public function testRedirectsAndCountsRealClicksOnly(): void
    {
        $link = (new RedirectLink())->setName('Inscription')->setSlug('inscription')->setTargetUrl('https://example.org/inscription');
        $this->em()->persist($link);
        $this->em()->flush();

        $this->client->request('GET', '/liens/inscription', server: ['HTTP_USER_AGENT' => self::BROWSER]);
        self::assertResponseRedirects('https://example.org/inscription', 302);

        $this->client->request('GET', '/liens/inscription', server: ['HTTP_USER_AGENT' => 'WhatsApp/2.23.20 A']);
        self::assertResponseRedirects('https://example.org/inscription', 302);

        $this->em()->clear();
        self::assertSame(1, $this->em()->getRepository(RedirectLink::class)->findOneBy(['slug' => 'inscription'])->getClickCount());
    }

    public function testSitePathTargetAndUnknownSlug(): void
    {
        $link = (new RedirectLink())->setName('Conseil')->setSlug('conseil')->setTargetUrl('/conseil-des-ministres');
        $this->em()->persist($link);
        $this->em()->flush();

        $this->client->request('GET', '/liens/conseil', server: ['HTTP_USER_AGENT' => self::BROWSER]);
        self::assertResponseRedirects('/conseil-des-ministres', 302);

        $this->client->request('GET', '/liens/inconnu', server: ['HTTP_USER_AGENT' => self::BROWSER]);
        self::assertResponseStatusCodeSame(404);
    }

    public function testTargetMustBeHttpOrSitePath(): void
    {
        $validator = static::getContainer()->get('validator');

        foreach (['https://example.org/a?b=1', 'http://example.org', '/page'] as $valid) {
            $link = (new RedirectLink())->setName('x')->setTargetUrl($valid);
            self::assertCount(0, $validator->validate($link), $valid);
        }
        foreach (['javascript:alert(1)', '//evil.example', 'example.org', 'ftp://example.org', 'https://'] as $invalid) {
            $link = (new RedirectLink())->setName('x')->setTargetUrl($invalid);
            self::assertGreaterThan(0, \count($validator->validate($link)), $invalid);
        }
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
