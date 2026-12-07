<?php

namespace App\Tests;

use App\Entity\AdEvent;
use App\Entity\Announcement;
use App\Entity\Enum\AdEventKind;
use App\Entity\Enum\AdPlacement;
use App\Entity\Enum\AnnouncementCategory;
use App\Entity\HomeBanner;
use App\Entity\Partner;
use App\Entity\User;
use App\Repository\AnnouncementRepository;
use App\Repository\HomeBannerRepository;
use App\Repository\SiteSettingsRepository;
use App\Service\AnnouncementPricing;
use App\Service\ImageUploader;
use App\Twig\RichTextExtension;
use Doctrine\ORM\EntityManagerInterface;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Régie (annonces et publicités) : mesure des affichages et des clics,
 * emplacements, capacités des options d'accueil, historique des transactions
 * de paiement, commandes de maintenance et données publiques de l'API.
 * Base de test (suffixe « _test »), voir CouncilMeetingTest pour la préparer.
 */
final class AdvertisingTest extends WebTestCase
{
    private const PASSWORD = 'Mot-de-passe-de-test-1';
    private const BROWSER = 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/126.0 Mobile Safari/537.36';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $connection = $this->em()->getConnection();
        self::assertMatchesRegularExpression('/_test(_[A-Za-z0-9]+)?$/', (string) $connection->getDatabase(), 'Les tests ne vident qu’une base de test.');

        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['ad_event', 'announcement', 'home_banner', 'partner', 'user'] as $table) {
            $connection->executeStatement('DELETE FROM `'.$table.'`');
        }
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');
        static::getContainer()->get('cache.app')->clear();

        $admin = (new User())->setEmail('admin@test.bj')->setDisplayName('Admin Test')->setRoles(['ROLE_ADMIN']);
        $admin->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($admin, self::PASSWORD));
        $this->em()->persist($admin);
        $this->em()->flush();
    }

    // ---- API publique ------------------------------------------------------

    public function testPartnerContactDetailsAreHiddenFromThePublic(): void
    {
        $partner = (new Partner())->setName('Sponsor Test')->setContactEmail('secret@sponsor.bj')->setContactPhone('+22912345678')->setWebsite('https://sponsor.bj');
        $this->em()->persist($partner);
        $this->em()->flush();

        $this->client->request('GET', '/api/partners', server: ['HTTP_ACCEPT' => 'application/ld+json']);
        self::assertResponseIsSuccessful();
        $public = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Sponsor Test', $public, 'le nom reste public : la page Audience et les données structurées en dépendent');
        self::assertStringNotContainsString('secret@sponsor.bj', $public);
        self::assertStringNotContainsString('+22912345678', $public);

        $this->client->request('GET', '/api/partners/'.$partner->getId(), server: ['HTTP_ACCEPT' => 'application/ld+json']);
        self::assertStringNotContainsString('secret@sponsor.bj', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/api/partners/'.$partner->getId(), server: ['HTTP_ACCEPT' => 'application/ld+json', 'PHP_AUTH_USER' => 'admin@test.bj', 'PHP_AUTH_PW' => self::PASSWORD]);
        self::assertStringContainsString('secret@sponsor.bj', (string) $this->client->getResponse()->getContent(), 'ceux qui gèrent la publicité voient les coordonnées');
    }

    // ---- Mesure ------------------------------------------------------------

    public function testAnImpressionIsCountedOncePerBrowserAndWindow(): void
    {
        $banner = $this->banner(AdPlacement::HomeSlider);
        $payload = ['kind' => 'impression', 'target' => 'banner', 'id' => $banner->getId(), 'placement' => 'home_slider', 'visitorId' => 'v1'];

        $this->track($payload);
        self::assertSame(1, $this->events());

        // Même navigateur, même événement, même avec un autre visitorId (falsifiable) : pas recompté.
        $this->track($payload);
        $this->track([...$payload, 'visitorId' => 'v2']);
        $this->track([...$payload, 'visitorId' => 'v3']);
        self::assertSame(1, $this->events(), 'le visitorId choisi par le client ne contourne pas le dédoublonnage');

        // Un clic est un autre événement ; un autre navigateur compte aussi.
        $this->track([...$payload, 'kind' => 'click']);
        $this->track($payload, ip: '203.0.113.9');
        $this->track($payload, userAgent: self::BROWSER.' autre');
        self::assertSame(4, $this->events());
    }

    public function testRobotsAndToolsAreIgnored(): void
    {
        $banner = $this->banner(AdPlacement::HomeSlider);
        $payload = ['kind' => 'impression', 'target' => 'banner', 'id' => $banner->getId(), 'placement' => 'home_slider'];

        foreach (['Googlebot/2.1', 'curl/8.4.0', 'python-requests/2.31', 'PostmanRuntime/7.36', ''] as $userAgent) {
            $this->track($payload, userAgent: $userAgent);
            self::assertResponseStatusCodeSame(204);
        }
        self::assertSame(0, $this->events());
    }

    public function testABannerIsOnlyCountedAtItsOwnPlacement(): void
    {
        $slider = $this->banner(AdPlacement::HomeSlider);
        $inline = $this->banner(AdPlacement::ArticleInline);

        $this->track(['kind' => 'impression', 'target' => 'banner', 'id' => $slider->getId(), 'placement' => 'article_inline']);
        $this->track(['kind' => 'impression', 'target' => 'banner', 'id' => $inline->getId(), 'placement' => 'home_slider']);
        self::assertSame(0, $this->events(), 'une publicité du slider ne se voit pas sous les articles, et inversement');

        $this->track(['kind' => 'impression', 'target' => 'banner', 'id' => $inline->getId(), 'placement' => 'article_inline']);
        self::assertSame(1, $this->events());

        $this->track(['kind' => 'impression', 'target' => 'banner', 'id' => $slider->getId(), 'placement' => 'inconnu']);
        self::assertResponseStatusCodeSame(400);
        $this->track(['kind' => 'impression', 'target' => 'banner', 'id' => $slider->getId(), 'placement' => 'popup']);
        self::assertResponseStatusCodeSame(400, 'un emplacement d\'annonce n\'est pas valable pour une publicité');
    }

    public function testAnAnnouncementCannotBeCountedAtAnOptionItDidNotBuy(): void
    {
        $plain = $this->online('Sans option');
        $card = $this->online('Avec carte', card: true);

        $this->track(['kind' => 'impression', 'target' => 'announcement', 'id' => $plain->getId(), 'placement' => 'popup']);
        $this->track(['kind' => 'impression', 'target' => 'announcement', 'id' => $plain->getId(), 'placement' => 'home_card']);
        $this->track(['kind' => 'impression', 'target' => 'announcement', 'id' => $card->getId(), 'placement' => 'popup']);
        self::assertSame(0, $this->events(), 'pas de pop-up ni de carte achetés : pas d\'affichage à facturer');

        $this->track(['kind' => 'impression', 'target' => 'announcement', 'id' => $card->getId(), 'placement' => 'home_card']);
        $this->track(['kind' => 'impression', 'target' => 'announcement', 'id' => $plain->getId(), 'placement' => 'list']);
        $this->track(['kind' => 'impression', 'target' => 'announcement', 'id' => $plain->getId(), 'placement' => 'detail']);
        self::assertSame(3, $this->events());
    }

    public function testTrackingIsRateLimitedPerIp(): void
    {
        $banner = $this->banner(AdPlacement::HomeSlider);
        $payload = ['kind' => 'impression', 'target' => 'banner', 'id' => $banner->getId(), 'placement' => 'home_slider'];

        // Adresse tirée au hasard : le compteur du limiteur dure 10 minutes et survit à un second passage du test.
        $ip = sprintf('10.%d.%d.%d', random_int(1, 254), random_int(1, 254), random_int(1, 254));

        $statuses = [];
        for ($i = 0; $i < 305; ++$i) {
            $this->track($payload, userAgent: self::BROWSER.' '.$i, ip: $ip);
            $statuses[] = $this->client->getResponse()->getStatusCode();
        }

        self::assertSame(204, $statuses[0]);
        self::assertSame(429, $statuses[304], 'au-delà du plafond par adresse IP, la mesure refuse');
    }

    // ---- Emplacements des publicités ---------------------------------------

    public function testBannersAreListedPerPlacement(): void
    {
        $slider = $this->banner(AdPlacement::HomeSlider);
        $inline = $this->banner(AdPlacement::ArticleInline);

        self::assertSame([$slider], $this->banners()->findLiveOrdered());
        self::assertSame([$inline], $this->banners()->findLiveOrdered(AdPlacement::ArticleInline));

        $inline->setPlacement('nimporte-quoi');
        self::assertSame(AdPlacement::HomeSlider->value, $inline->getPlacement(), 'une valeur inconnue retombe sur le slider plutôt que de rendre la publicité invisible');
    }

    public function testEveryBannerPlacementIsListedAndMeasuredOnItsOwn(): void
    {
        $banners = [];
        foreach (AdPlacement::bannerPlacements() as $placement) {
            $banners[$placement->value] = $this->banner($placement);
        }
        self::assertCount(5, $banners, 'slider, milieu d\'accueil, dans et sous les articles, pages rubriques');

        $expectedEvents = 0;
        foreach (AdPlacement::bannerPlacements() as $placement) {
            // Par identifiant : le kernel est réinitialisé entre deux requêtes, les objets rechargés sont d'autres instances.
            self::assertSame(
                [$banners[$placement->value]->getId()],
                array_map(static fn (HomeBanner $b): ?int => $b->getId(), $this->banners()->findLiveOrdered($placement)),
                $placement->value,
            );
            self::assertNotSame('', $placement->label());

            $this->track(['kind' => 'impression', 'target' => 'banner', 'id' => $banners[$placement->value]->getId(), 'placement' => $placement->value]);
            self::assertSame(++$expectedEvents, $this->events(), $placement->value.' est mesuré à son emplacement');
        }

        // Une publicité de la rubrique ne compte pas au milieu des articles.
        $this->track(['kind' => 'impression', 'target' => 'banner', 'id' => $banners['category_page']->getId(), 'placement' => 'article_mid']);
        self::assertSame($expectedEvents, $this->events());
    }

    public function testArticleIsSplitAfterTheThirdParagraphOnlyWhenLongEnough(): void
    {
        $extension = static::getContainer()->get('twig')->getExtension(RichTextExtension::class);
        $paragraph = static fn (int $n): string => sprintf('<p>Paragraphe %d du Bénin</p>', $n);

        $short = $paragraph(1).$paragraph(2).$paragraph(3).$paragraph(4);
        self::assertSame([$short, ''], $extension->articleHtmlSplit($short, 3), 'trop court : la publicité du milieu tomberait contre celle du bas');

        $long = $paragraph(1).'<p><br></p><h2>Titre</h2>'.$paragraph(2).$paragraph(3).'<ul><li>point</li></ul>'.$paragraph(4).$paragraph(5);
        [$head, $tail] = $extension->articleHtmlSplit($long, 3);
        self::assertStringEndsWith($paragraph(3), $head);
        self::assertStringStartsWith('<ul>', $tail, 'la coupure suit le 3e paragraphe, sans perdre ni déplacer le reste');
        self::assertStringContainsString($paragraph(5), $tail);
        self::assertStringContainsString('Titre', $head);

        self::assertSame(['', ''], $extension->articleHtmlSplit('', 3));
    }

    public function testBannerImageMustBeHttpsOrASitePath(): void
    {
        $validator = static::getContainer()->get(ValidatorInterface::class);
        $banner = (new HomeBanner())->setTitle('Test')->setAdvertiser('ACME');

        foreach (['https://cdn.exemple.bj/a.webp', '/uploads/images/a.webp', null] as $ok) {
            self::assertCount(0, $validator->validate($banner->setImageUrl($ok)), (string) $ok);
        }
        foreach (['http://cdn.exemple.bj/a.webp', 'javascript:alert(1)', '//cdn.exemple.bj/a.webp', 'data:image/png;base64,AAAA'] as $bad) {
            self::assertGreaterThan(0, \count($validator->validate($banner->setImageUrl($bad))), $bad);
        }
    }

    // ---- Paiement ----------------------------------------------------------

    public function testAnOlderTransactionStaysKnownAfterARetry(): void
    {
        $announcement = $this->unpaid('Annonce à relancer');
        $announcement->setTransactionReference('101');
        $announcement->setTransactionReference('102');
        $announcement->setTransactionReference('102');
        $this->em()->flush();

        self::assertTrue($announcement->hasTransaction('101'));
        self::assertTrue($announcement->hasTransaction('102'));
        self::assertFalse($announcement->hasTransaction('10'), 'comparaison exacte, pas par préfixe');
        self::assertSame(['101'], $announcement->getPreviousTransactions());

        // Le webhook retrouve l'annonce par l'ancienne transaction comme par la courante.
        $this->em()->clear();
        self::assertSame($announcement->getId(), $this->announcements()->findOneByTransaction('101')?->getId());
        self::assertSame($announcement->getId(), $this->announcements()->findOneByTransaction('102')?->getId());
        self::assertNull($this->announcements()->findOneByTransaction('10'));
        self::assertNull($this->announcements()->findOneByTransaction('103'));
    }

    // ---- Capacités des options d'accueil ------------------------------------

    public function testOptionsAreSoldOutOnceCapacityIsReached(): void
    {
        $settings = static::getContainer()->get(SiteSettingsRepository::class)->getSettings();
        $settings->setAnnouncementHomeCardCapacity(2)->setAnnouncementPopupCapacity(5);
        $this->em()->flush();

        $this->online('Carte 1', card: true);
        $pricing = static::getContainer()->get(AnnouncementPricing::class);
        self::assertSame(['homeCard' => false, 'popup' => false], $pricing->fullOptions());

        // Une annonce payée qui attend sa validation détient déjà une place.
        $review = $this->unpaid('En validation', card: true);
        $review->markPaid(new \DateTimeImmutable());
        $this->em()->flush();
        self::assertTrue($pricing->fullOptions()['homeCard']);
        self::assertFalse($pricing->fullOptions()['popup']);

        $this->client->request('GET', '/annonces/publier');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name$="[withHomeCard]"][disabled]');
        self::assertSelectorNotExists('input[name$="[withPopup]"][disabled]');
        self::assertSelectorTextContains('.bb-ann-options', 'complet');
    }

    public function testAnAbandonedCheckoutOnlyHoldsAPlaceForTwoHours(): void
    {
        $recent = $this->unpaid('Paiement en cours', card: true);
        self::assertSame(1, $this->announcements()->countHoldingOption('withHomeCard'));

        $this->backdate($recent, '-3 hours');
        self::assertSame(0, $this->announcements()->countHoldingOption('withHomeCard'), 'un paiement abandonné libère la place');
    }

    // ---- Commandes de maintenance --------------------------------------------

    public function testPurgeDeletesOnlyAbandonedUnpaidAnnouncementsAndTheirFiles(): void
    {
        $uploads = static::getContainer()->getParameter('kernel.project_dir').'/public/uploads/images';
        if (!is_dir($uploads)) {
            mkdir($uploads, 0777, true);
        }
        $file = $uploads.'/purge-test-'.bin2hex(random_bytes(4)).'.webp';
        file_put_contents($file, 'x');

        $abandoned = $this->unpaid('Abandonnée');
        $abandoned->setImage('/uploads/images/'.basename($file));
        $this->backdate($abandoned, '-10 days');
        $recent = $this->unpaid('Récente');
        $this->backdate($recent, '-1 day');
        $paid = $this->unpaid('Payée mais ancienne');
        $paid->markPaid(new \DateTimeImmutable('-9 days'));
        $this->backdate($paid, '-10 days');
        $staff = $this->online('De la rédaction');
        $this->backdate($staff, '-40 days');
        $this->em()->flush();

        $dryRun = $this->command('app:announcements:purge-unpaid', ['--dry-run' => true]);
        self::assertStringContainsString('simulation', $dryRun);
        self::assertSame(4, $this->announcements()->count([]), 'la simulation ne supprime rien');
        self::assertFileExists($file);

        $this->command('app:announcements:purge-unpaid');
        $this->em()->clear();
        self::assertSame(['Récente', 'Payée mais ancienne', 'De la rédaction'], array_map(
            static fn (Announcement $a): string => $a->getTitle(),
            $this->announcements()->findBy([], ['id' => 'ASC']),
        ));
        self::assertFileDoesNotExist($file, 'l\'image téléversée avant le paiement est supprimée avec l\'annonce');
    }

    public function testFileRemovalNeverLeavesTheUploadFolder(): void
    {
        $projectDir = static::getContainer()->getParameter('kernel.project_dir');
        $uploader = static::getContainer()->get(ImageUploader::class);

        foreach (['/uploads/images/../../composer.json', '/uploads/images/../../../composer.json', 'https://exemple.bj/uploads/images/a.webp', '/composer.json', '/uploads/images/', ''] as $url) {
            $uploader->remove($url);
        }
        $uploader->remove(null);

        self::assertFileExists($projectDir.'/composer.json');
    }

    public function testExpiryNoticeIsSentOnceAndOnlyWhenDue(): void
    {
        $soon = $this->online('Bientôt finie', email: 'annonceur@test.bj');
        $this->setEnd($soon, '+20 hours');
        $later = $this->online('Loin de la fin', email: 'autre@test.bj');
        $this->setEnd($later, '+10 days');
        $noEmail = $this->online('Sans e-mail');
        $this->setEnd($noEmail, '+5 hours');

        $this->command('app:announcements:notify-expiring');
        $this->em()->clear();
        self::assertNotNull($this->em()->find(Announcement::class, $soon->getId())->getExpiryNoticeSentAt());
        self::assertNull($this->em()->find(Announcement::class, $later->getId())->getExpiryNoticeSentAt());
        self::assertNull($this->em()->find(Announcement::class, $noEmail->getId())->getExpiryNoticeSentAt());

        $second = $this->command('app:announcements:notify-expiring');
        self::assertStringContainsString('Aucune annonce à signaler', $second, 'un seul rappel par annonce');

        // Une annonce prolongée mérite un nouveau rappel.
        $this->em()->find(Announcement::class, $soon->getId())->setDurationDays(100);
        $this->em()->flush();
        self::assertNull($this->em()->find(Announcement::class, $soon->getId())->getExpiryNoticeSentAt());
    }

    // ---- Suivi par l'annonceur -----------------------------------------------

    public function testTrackingPageShowsTheAdvertiserResults(): void
    {
        $announcement = $this->online('Annonce suivie', card: true);
        foreach ([['impression', 'detail'], ['impression', 'detail'], ['click', 'detail'], ['impression', 'home_card']] as $i => [$kind, $placement]) {
            $event = (new AdEvent(AdEventKind::from($kind), $placement, 'visiteur-'.$i))->setAnnouncement($announcement);
            $this->em()->persist($event);
        }
        $this->em()->flush();

        $this->client->request('GET', '/annonces/suivi/'.$announcement->getTrackingToken());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Vues de l\'annonce');
        self::assertSelectorTextContains('body', 'Clics sur vos liens');
        self::assertSelectorTextContains('body', 'Affichages sur l\'accueil');
    }

    // ---- Rapport téléchargeable ----------------------------------------------

    public function testTheRegieReportDownloadsAsPdfAndExcel(): void
    {
        $banner = $this->banner(AdPlacement::HomeSlider);
        $announcement = $this->online('=HYPERLINK("https://exemple.test";"cliquez")', card: true);
        foreach (['impression', 'impression', 'click'] as $i => $kind) {
            $this->em()->persist((new AdEvent(AdEventKind::from($kind), 'home_slider', 'v'.$i))->setBanner($banner));
        }
        $this->em()->persist((new AdEvent(AdEventKind::Impression, 'home_card', 'v9'))->setAnnouncement($announcement));
        $this->em()->flush();
        $auth = ['PHP_AUTH_USER' => 'admin@test.bj', 'PHP_AUTH_PW' => self::PASSWORD];

        $this->client->request('GET', '/admin/regie/statistiques?jours=7', server: $auth);
        self::assertSelectorExists('a[href="/admin/regie/statistiques/rapport.pdf?jours=7"]');
        self::assertSelectorExists('a[href="/admin/regie/statistiques/rapport.xlsx?jours=7"]');

        $this->client->request('GET', '/admin/regie/statistiques/rapport.pdf?jours=7', server: $auth);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/pdf');
        self::assertStringContainsString('performance-regie-7-jours-', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
        self::assertStringStartsWith('%PDF-', (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/admin/regie/statistiques/rapport.xlsx?jours=0', server: $auth);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('performance-regie-depuis-le-debut-', (string) $this->client->getResponse()->headers->get('Content-Disposition'));

        $file = tempnam(sys_get_temp_dir(), 'regie');
        file_put_contents($file, $this->client->getResponse()->getContent());
        try {
            $book = IOFactory::createReader('Xlsx')->load($file);
        } finally {
            unlink($file);
        }
        self::assertSame(['Synthèse', 'Publicités', 'Annonces'], $book->getSheetNames());

        $banners = $book->getSheetByName('Publicités');
        self::assertSame(2, $banners->getCell('F5')->getValue(), 'les chiffres restent des nombres');
        self::assertSame(0.5, $banners->getCell('I5')->getValue());

        $title = $book->getSheetByName('Annonces')->getCell('A5');
        self::assertSame(DataType::TYPE_STRING, $title->getDataType(), 'un titre d\'annonceur n\'est jamais une formule');
        self::assertStringStartsWith('=HYPERLINK', $title->getValue());
    }

    public function testTheRegieReportIsReservedToTheBackOffice(): void
    {
        $this->client->request('GET', '/admin/regie/statistiques/rapport.pdf');
        self::assertFalse($this->client->getResponse()->isSuccessful());
        self::assertStringNotContainsString('%PDF-', (string) $this->client->getResponse()->getContent());
    }

    // ---- Outils --------------------------------------------------------------

    /**
     * @param array<string, mixed> $payload
     */
    private function track(array $payload, string $userAgent = self::BROWSER, string $ip = '192.0.2.10'): void
    {
        $this->client->request('POST', '/regie/evenement', server: ['HTTP_USER_AGENT' => $userAgent, 'REMOTE_ADDR' => $ip, 'CONTENT_TYPE' => 'application/json'], content: json_encode($payload));
    }

    private function events(): int
    {
        return (int) $this->em()->getConnection()->fetchOne('SELECT COUNT(*) FROM ad_event');
    }

    private function banner(AdPlacement $placement): HomeBanner
    {
        $banner = (new HomeBanner())->setTitle('Pub '.$placement->value)->setAdvertiser('ACME')->setImageUrl('/uploads/images/test.webp')->setPlacement($placement->value);
        $banner->setPosition($this->banners()->nextPosition());
        $this->em()->persist($banner);
        $this->em()->flush();

        return $banner;
    }

    private function online(string $title, bool $card = false, bool $popup = false, ?string $email = null): Announcement
    {
        $announcement = $this->draft($title, $card, $popup)->setContactEmail($email)->setContactName($email ? 'Annonceur Test' : null);
        $announcement->publishByStaff($this->em()->getRepository(User::class)->findOneBy(['email' => 'admin@test.bj']), new \DateTimeImmutable('-1 hour'));
        $this->em()->persist($announcement);
        $this->em()->flush();

        return $announcement;
    }

    private function unpaid(string $title, bool $card = false, bool $popup = false): Announcement
    {
        $announcement = $this->draft($title, $card, $popup)->setContactEmail('annonceur@test.bj')->setContactName('Annonceur Test');
        $this->em()->persist($announcement);
        $this->em()->flush();

        return $announcement;
    }

    private function draft(string $title, bool $card, bool $popup): Announcement
    {
        return (new Announcement())
            ->setCategory(AnnouncementCategory::Job)
            ->setTitle($title)
            ->setOrganization('Organisation test')
            ->setDescription('Description de test suffisamment longue pour être valide.')
            ->setWithHomeCard($card)
            ->setWithPopup($popup)
            ->setDurationDays(60);
    }

    /** Date de dépôt reculée : le constructeur la fixe à « maintenant », sans setter public. */
    private function backdate(Announcement $announcement, string $modifier): void
    {
        $property = new \ReflectionProperty(Announcement::class, 'createdAt');
        $property->setValue($announcement, new \DateTimeImmutable($modifier));
        $this->em()->flush();
    }

    /** Fin de diffusion forcée, comme si la durée payée touchait à sa fin. */
    private function setEnd(Announcement $announcement, string $modifier): void
    {
        $property = new \ReflectionProperty(Announcement::class, 'endsAt');
        $property->setValue($announcement, new \DateTimeImmutable($modifier));
        $this->em()->flush();
    }

    /**
     * @param array<string, mixed> $input
     */
    private function command(string $name, array $input = []): string
    {
        $tester = new CommandTester((new Application(static::$kernel))->find($name));
        $tester->execute($input);
        $tester->assertCommandIsSuccessful();

        return $tester->getDisplay();
    }

    private function banners(): HomeBannerRepository
    {
        return $this->em()->getRepository(HomeBanner::class);
    }

    private function announcements(): AnnouncementRepository
    {
        return $this->em()->getRepository(Announcement::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
