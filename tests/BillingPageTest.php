<?php

namespace App\Tests;

use App\Entity\BillingRequest;
use App\Entity\Enum\ContactStatus;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Page « Facturation » : parcours de choix des prestations, tarif pratiqué ou
 * prix proposé, puis demande lue dans l'admin. Sur la base de test (suffixe
 * « _test »), à préparer une fois :
 *   php bin/console doctrine:migrations:migrate --env=test -n
 */
final class BillingPageTest extends WebTestCase
{
    private const PASSWORD = 'Mot-de-passe-de-test-1';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $connection = $this->em()->getConnection();
        self::assertMatchesRegularExpression('/_test(_[A-Za-z0-9]+)?$/', (string) $connection->getDatabase(), 'Les tests ne vident qu’une base de test.');

        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['billing_request', 'user'] as $table) {
            $connection->executeStatement('DELETE FROM `'.$table.'`');
        }
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');
        static::getContainer()->get('cache.app')->clear();
    }

    public function testShowsSelectableTariffsWithBothVatBases(): void
    {
        $crawler = $this->client->request('GET', '/facturation');

        self::assertResponseIsSuccessful();
        // 8 prestations + 3 diffusions, chacune cochable.
        self::assertCount(11, $crawler->filter('input[type="checkbox"][name="services[]"]'));
        $text = $crawler->filter('.bb-bill')->text();
        self::assertStringContainsString('165 200 FCFA TTC', $text);
        self::assertStringContainsString('soit 140 000 FCFA HT', $text);
        self::assertStringContainsString('177 000 FCFA HT', $text);
        self::assertStringContainsString('soit 208 860 FCFA TTC', $text);
        self::assertStringContainsString('Rediffusion possible', $text);
        self::assertStringContainsString('Sur devis', $text);
        // Chaque prestation à tarif propose d'accepter ou de proposer son prix.
        self::assertCount(10, $crawler->filter('input[type="radio"][value="offer"]'));
        // Première question : création et couverture, ou simple diffusion.
        self::assertSame(['service', 'broadcast'], $crawler->filter('input[name="path"]')->each(static fn (Crawler $c) => $c->attr('value')));
        // Un « En savoir plus » par écran : parcours, 2 groupes de cartes, 11 prestations, nom, téléphone, précisions, récapitulatif.
        self::assertCount(18, $crawler->filter('details.bb-wz-more'));
    }

    public function testPageIsNotIndexedNorInSitemap(): void
    {
        $crawler = $this->client->request('GET', '/facturation');

        self::assertSame('noindex, nofollow', $crawler->filter('meta[name="robots"]')->attr('content'));

        $this->client->request('GET', '/sitemap.xml');
        self::assertStringNotContainsString('/facturation', (string) $this->client->getResponse()->getContent());
    }

    public function testClientAcceptsOneTariffAndProposesAnotherPrice(): void
    {
        $this->send([
            'services' => ['photos-mobiles', 'visuel'],
            'mode' => ['photos-mobiles' => 'list', 'visuel' => 'offer'],
            // « visuel » est tarifé 177 000 HT : sa proposition se lit en HT aussi.
            'offer' => ['photos-mobiles' => '', 'visuel' => '150 000'],
            'fullName' => 'Koffi Mensah',
            'phone' => '01 97 00 00 00',
            'organization' => 'Association Test',
            'message' => 'Un événement le 20 janvier à Cotonou.',
        ]);

        self::assertResponseRedirects('/facturation');
        $crawler = $this->client->followRedirect();
        self::assertStringContainsString('Votre proposition : 150 000 FCFA HT', $crawler->filter('.bb-bill-recap')->text());
        self::assertStringContainsString('Tarif pratiqué : 118 000 FCFA TTC', $crawler->filter('.bb-bill-recap')->text());

        $request = $this->only();
        self::assertSame('+2290197000000', $request->getPhone());
        self::assertSame('Association Test', $request->getOrganization());
        self::assertSame(ContactStatus::New, $request->getStatus());
        self::assertTrue($request->hasOffer());
        // MySQL range les clés d'un champ JSON à sa façon : on compare sans l'ordre des clés.
        self::assertEquals([
            ['key' => 'photos-mobiles', 'title' => 'Couverture photos mobiles', 'listPrice' => 118000, 'basis' => 'TTC', 'from' => true, 'offer' => null],
            ['key' => 'visuel', 'title' => 'Production et diffusion d\'un visuel', 'listPrice' => 177000, 'basis' => 'HT', 'from' => true, 'offer' => 150000],
        ], $request->getItems());
        // Totaux en TTC : 118 000 + 177 000 × 1,18 = 326 860, et 118 000 + 150 000 × 1,18 = 295 000.
        self::assertSame(326860, $request->getListTotalTtc());
        self::assertSame(295000, $request->getOfferTotalTtc());
        self::assertSame(-10, $request->getOfferGapPercent());
    }

    public function testAcceptingTheTariffsKeepsThePricedCatalogue(): void
    {
        $this->send([
            'services' => ['storytime', 'documentaire'],
            'mode' => ['storytime' => 'list'],
            // Prix de catalogue forgé : ignoré, seule la clé compte.
            'price' => ['storytime' => '1'],
            'fullName' => 'Awa Test',
            'phone' => '97000000',
        ]);

        self::assertResponseRedirects('/facturation');
        $request = $this->only();
        self::assertFalse($request->hasOffer());
        self::assertSame(165200, $request->getItems()[0]['listPrice']);
        self::assertNull($request->getItems()[1]['listPrice'], 'film documentaire : sur devis');
        self::assertSame(165200, $request->getListTotalTtc());
        self::assertSame(165200, $request->getOfferTotalTtc());
        self::assertNull($request->getOfferGapPercent());
    }

    public function testBudgetOnAQuoteItemIsKeptOutOfTheTotals(): void
    {
        $this->send(['services' => ['documentaire'], 'offer' => ['documentaire' => '2 500 000'], 'fullName' => 'Awa Test', 'phone' => '97000000']);

        self::assertResponseRedirects('/facturation');
        $request = $this->only();
        self::assertTrue($request->hasOffer());
        self::assertSame(2500000, $request->getItems()[0]['offer']);
        // Les deux totaux ne comptent que les prestations tarifées, pour rester comparables.
        self::assertSame(0, $request->getListTotalTtc());
        self::assertSame(0, $request->getOfferTotalTtc());
    }

    public function testProposingAPriceWithoutAmountIsRefused(): void
    {
        $crawler = $this->send([
            'path' => 'service',
            'services' => ['photos-pro', 'storytime'],
            'mode' => ['photos-pro' => 'offer', 'storytime' => 'list'],
            'offer' => ['photos-pro' => 'abc'],
            'fullName' => 'Awa Test',
            'phone' => '97000000',
        ]);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Indiquez un montant valide', $crawler->text());
        // La saisie est conservée.
        self::assertCount(2, $crawler->filter('input[name="services[]"][checked]'));
        self::assertSame('service', $crawler->filter('input[name="path"][checked]')->attr('value'));
        self::assertSame('Awa Test', $crawler->filter('input[name="fullName"]')->attr('value'));
        self::assertCount(0, $this->em()->getRepository(BillingRequest::class)->findAll());
    }

    public function testNeedsAtLeastOneServiceAndContactDetails(): void
    {
        $crawler = $this->send(['services' => ['inconnue'], 'fullName' => '', 'phone' => '12']);

        self::assertResponseStatusCodeSame(422);
        $text = $crawler->text();
        self::assertStringContainsString('Choisissez au moins une prestation', $text);
        self::assertStringContainsString('Le nom complet est requis', $text);
        self::assertStringContainsString('Le numéro de téléphone doit contenir', $text);
        self::assertCount(0, $this->em()->getRepository(BillingRequest::class)->findAll());
    }

    public function testHoneypotAndBadTokenStoreNothing(): void
    {
        $this->send(['services' => ['storytime'], 'fullName' => 'Bot Robot', 'phone' => '97000000', 'website' => 'http://spam.test']);
        self::assertResponseRedirects('/facturation');

        $this->send(['services' => ['storytime'], 'fullName' => 'Awa Test', 'phone' => '97000000'], token: 'faux');
        self::assertResponseRedirects('/facturation');

        self::assertCount(0, $this->em()->getRepository(BillingRequest::class)->findAll());
    }

    public function testSpamIsStoredApartAndInvisibleToTheVisitor(): void
    {
        $this->send([
            'services' => ['storytime'],
            'fullName' => 'Casino Bitcoin',
            'phone' => '97000000',
            'message' => 'Gagnez avec le casino https://spam.test et http://autre.test',
        ]);

        self::assertResponseRedirects('/facturation');
        self::assertSame(ContactStatus::Spam, $this->only()->getStatus());
    }

    public function testAdminReadsTheRequestWithListedAndProposedPrices(): void
    {
        $this->send([
            'services' => ['photos-pro'],
            'mode' => ['photos-pro' => 'offer'],
            'offer' => ['photos-pro' => '200000'],
            'fullName' => 'Koffi Mensah',
            'phone' => '97000000',
        ]);

        $this->client->request('GET', '/admin/devis');
        self::assertResponseRedirects(null, null, 'visiteur anonyme renvoyé à la connexion');

        $admin = (new User())->setEmail('admin@test.bj')->setDisplayName('Admin Test')->setRoles(['ROLE_ADMIN']);
        $admin->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($admin, self::PASSWORD));
        $this->em()->persist($admin);
        $this->em()->flush();
        $this->client->setServerParameters(['PHP_AUTH_USER' => 'admin@test.bj', 'PHP_AUTH_PW' => self::PASSWORD]);

        $crawler = $this->client->request('GET', '/admin/devis');
        self::assertResponseIsSuccessful();
        $text = $crawler->filter('.bo-table')->text();
        self::assertStringContainsString('Koffi Mensah', $text);
        self::assertStringContainsString('Tarif pratiqué : dès 236 000 FCFA TTC', $text);
        self::assertStringContainsString('Propose 200 000 FCFA TTC', $text);
        self::assertStringContainsString('-15 %', $text);
        self::assertStringContainsString('À négocier', $text);
        self::assertSame('https://wa.me/22997000000', $crawler->filter('.bo-table a[href^="https://wa.me/"]')->attr('href'));
    }

    /**
     * Charge la page, puis envoie le formulaire avec le jeton de la page (ou
     * un jeton donné) et les champs fournis. Renvoie la page obtenue.
     *
     * @param array<string, mixed> $fields
     */
    private function send(array $fields, ?string $token = null): Crawler
    {
        $page = $this->client->request('GET', '/facturation');
        $token ??= (string) $page->filter('form.bb-bill-form input[name="_token"]')->attr('value');

        return $this->client->request('POST', '/facturation', $fields + ['_token' => $token, 'countryCode' => '+229']);
    }

    private function only(): BillingRequest
    {
        $all = $this->em()->getRepository(BillingRequest::class)->findAll();
        self::assertCount(1, $all);

        return $all[0];
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
