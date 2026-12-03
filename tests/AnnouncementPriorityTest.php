<?php

namespace App\Tests;

use App\Entity\Announcement;
use App\Entity\Enum\AnnouncementCategory;
use App\Entity\Enum\AnnouncementPriority;
use App\Entity\User;
use App\Repository\AnnouncementRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Priorités des annonces : tri de la page publique, badge « À la une »,
 * tirage pondéré du pop-up et réglage depuis l'admin. Base de test
 * (suffixe « _test »), voir CouncilMeetingTest pour la préparer.
 */
final class AnnouncementPriorityTest extends WebTestCase
{
    private const PASSWORD = 'Mot-de-passe-de-test-1';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $connection = $this->em()->getConnection();
        self::assertMatchesRegularExpression('/_test(_[A-Za-z0-9]+)?$/', (string) $connection->getDatabase(), 'Les tests ne vident qu’une base de test.');

        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['ad_event', 'announcement', 'user'] as $table) {
            $connection->executeStatement('DELETE FROM `'.$table.'`');
        }
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');
        static::getContainer()->get('cache.app')->clear();

        $admin = (new User())->setEmail('admin@test.bj')->setDisplayName('Admin Test')->setRoles(['ROLE_ADMIN']);
        $admin->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($admin, self::PASSWORD));
        $this->em()->persist($admin);
        $this->em()->flush();
    }

    public function testNewAnnouncementIsNormalPriority(): void
    {
        self::assertSame(AnnouncementPriority::Normal, (new Announcement())->getPriority());
        self::assertSame(AnnouncementPriority::Normal, (new Announcement())->setPriority(null)->getPriority());
        self::assertTrue(AnnouncementPriority::Featured->weight() > AnnouncementPriority::High->weight());
        self::assertTrue(AnnouncementPriority::High->weight() > AnnouncementPriority::Normal->weight());
    }

    public function testListingShowsHighestPriorityFirstThenNewest(): void
    {
        $this->online('Ancienne normale', AnnouncementPriority::Normal, '-5 hours');
        $this->online('Récente normale', AnnouncementPriority::Normal, '-1 hour');
        $this->online('Ancienne haute', AnnouncementPriority::High, '-4 hours');
        $this->online('Ancienne une', AnnouncementPriority::Featured, '-6 hours');

        $this->client->request('GET', '/annonces');
        self::assertResponseIsSuccessful();
        $html = $this->client->getResponse()->getContent();

        $positions = array_map(static fn (string $title) => strpos($html, $title), ['Ancienne une', 'Ancienne haute', 'Récente normale', 'Ancienne normale']);
        self::assertNotContains(false, $positions, 'les quatre annonces sont listées');
        $sorted = $positions;
        sort($sorted);
        self::assertSame($sorted, $positions, 'À la une, puis haute, puis normales de la plus récente à la plus ancienne');
    }

    public function testOnlyFeaturedGetsTheBadge(): void
    {
        $this->online('Annonce banale', AnnouncementPriority::High, '-1 hour');
        $this->client->request('GET', '/annonces');
        self::assertSelectorNotExists('.bb-ann-card-flag');

        $this->online('Annonce vedette', AnnouncementPriority::Featured, '-2 hours');
        $this->client->request('GET', '/annonces');
        self::assertSelectorCount(1, '.bb-ann-card-flag');
        self::assertSelectorTextContains('.bb-ann-card--featured .bb-ann-card-flag', 'À la une');
    }

    public function testPopupDrawIsWeightedByPriority(): void
    {
        $normal = $this->online('Pop-up normal', AnnouncementPriority::Normal, '-1 hour');
        $featured = $this->online('Pop-up une', AnnouncementPriority::Featured, '-1 hour');

        // Même tirage uniforme pour les deux : le poids le plus fort donne la plus grande clé, donc passe devant.
        self::assertSame([$featured, $normal], AnnouncementRepository::weightedShuffle([$normal, $featured], static fn (): float => 0.5));

        // Statistiquement : « À la une » (poids 8) ouvre le slider environ 8 fois sur 9.
        $first = 0;
        for ($i = 0; $i < 2000; ++$i) {
            if (AnnouncementRepository::weightedShuffle([$normal, $featured])[0] === $featured) {
                ++$first;
            }
        }
        self::assertGreaterThan(1600, $first, 'attendu ~1778 sur 2000');
        self::assertLessThan(1950, $first, 'une annonce normale garde sa chance');

        // En base : les deux sont bien renvoyées, aucune n'est exclue.
        $popups = $this->em()->getRepository(Announcement::class)->findOnlinePopups();
        self::assertCount(2, $popups);
    }

    public function testStaffFormHasPriorityAndPublicFormDoesNot(): void
    {
        $this->client->request('GET', '/annonces/publier');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('select[name$="[priority]"]', 'un annonceur ne règle jamais sa priorité');

        $this->asAdmin();
        $crawler = $this->client->request('GET', '/admin/annonces/nouvelle');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('select[name$="[priority]"]'));
        self::assertCount(3, $crawler->filter('select[name$="[priority]"] option'));
    }

    public function testStaffChangesPriorityFromTheOnlineList(): void
    {
        $announcement = $this->online('À promouvoir', AnnouncementPriority::Normal, '-1 hour');
        $this->asAdmin();

        $crawler = $this->client->request('GET', '/admin/annonces?tab=online');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('form[action$="/priorite"] select[name="priority"]'));

        $this->client->submit($crawler->filter('form[action$="/priorite"]')->form(['priority' => '2']));
        self::assertResponseRedirects('/admin/annonces?tab=online');

        $this->em()->clear();
        self::assertSame(AnnouncementPriority::Featured, $this->em()->find(Announcement::class, $announcement->getId())->getPriority());

        // Jeton CSRF absent ou niveau inconnu : rien ne change.
        $this->client->request('POST', '/admin/annonces/'.$announcement->getId().'/priorite', ['priority' => '0']);
        $this->client->request('POST', '/admin/annonces/'.$announcement->getId().'/priorite', ['priority' => '9', '_token' => 'x']);
        $this->em()->clear();
        self::assertSame(AnnouncementPriority::Featured, $this->em()->find(Announcement::class, $announcement->getId())->getPriority());
    }

    private function online(string $title, AnnouncementPriority $priority, string $startedAgo): Announcement
    {
        $startsAt = new \DateTimeImmutable($startedAgo);
        $announcement = (new Announcement())
            ->setCategory(AnnouncementCategory::Job)
            ->setTitle($title)
            ->setOrganization('Organisation test')
            ->setDescription('Description de test suffisamment longue pour être valide.')
            ->setPriority($priority)
            ->setWithPopup(true)
            ->setWithHomeCard(true)
            ->setDurationDays(30);
        $announcement->publishByStaff($this->em()->getRepository(User::class)->findOneBy(['email' => 'admin@test.bj']), $startsAt);
        $this->em()->persist($announcement);
        $this->em()->flush();

        return $announcement;
    }

    private function asAdmin(): void
    {
        $this->client->setServerParameters(['PHP_AUTH_USER' => 'admin@test.bj', 'PHP_AUTH_PW' => self::PASSWORD]);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
