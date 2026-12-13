<?php

namespace App\Tests;

use App\Entity\Announcement;
use App\Entity\Enum\AnnouncementCategory;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Rubrique « Focus emploi » : les offres d'emploi sont listées à part des
 * autres annonces, sur le site comme dans l'admin, avec le même
 * fonctionnement (même page d'annonce, même formulaire). Base de test
 * (suffixe « _test »), voir CouncilMeetingTest pour la préparer.
 */
final class FocusEmploiTest extends WebTestCase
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

    public function testJobOffersAreListedInFocusEmploiOnly(): void
    {
        $this->online('Chargé de communication', AnnouncementCategory::Job);
        $this->online('Appel d\'offres voirie', AnnouncementCategory::Tender);

        $crawler = $this->client->request('GET', '/focus-emploi');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.bb-ann-card'));
        self::assertSelectorTextContains('.bb-ann-card', 'Chargé de communication');
        self::assertSelectorTextContains('.bb-ann-card-badge', 'Focus emploi');
        self::assertCount(1, $crawler->filter('a[href="/annonces/publier?categorie=emploi"]'), 'appel à publier, catégorie présélectionnée');

        $crawler = $this->client->request('GET', '/annonces');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.bb-ann-card'));
        self::assertSelectorTextContains('.bb-ann-card', 'Appel d\'offres voirie');
        self::assertSelectorTextContains('.bb-fe-promo', '1 offre en ligne');
        self::assertCount(0, $crawler->filter('.bb-filters a[href*="categorie=emploi"]'), 'plus de filtre « Emploi » sur la page Annonces');
    }

    public function testOldJobFilterRedirectsToFocusEmploi(): void
    {
        $this->client->request('GET', '/annonces?categorie=emploi');
        self::assertResponseRedirects('/focus-emploi', 301);
    }

    public function testJobOfferPageBelongsToFocusEmploi(): void
    {
        $job = $this->online('Stage en comptabilité', AnnouncementCategory::Job);

        $this->client->request('GET', '/annonces/'.$job->getPublicKey());
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.bb-breadcrumb', 'Focus emploi');
        self::assertSelectorNotExists('.bb-breadcrumb a[href="/annonces"]');
    }

    public function testSubmitFormPreselectsTheJobCategory(): void
    {
        $crawler = $this->client->request('GET', '/annonces/publier?categorie=emploi');
        self::assertResponseIsSuccessful();
        self::assertSame('emploi', $crawler->filter('select[name="announcement_submission[category]"] option[selected]')->attr('value'));
    }

    public function testAdminListsAreSplit(): void
    {
        $this->online('Chargé de communication', AnnouncementCategory::Job);
        $this->online('Appel d\'offres voirie', AnnouncementCategory::Tender);
        $this->client->setServerParameters(['PHP_AUTH_USER' => 'admin@test.bj', 'PHP_AUTH_PW' => self::PASSWORD]);

        $this->client->request('GET', '/admin/annonces?tab=online');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.bo-table', 'Appel d\'offres voirie');
        self::assertSelectorTextNotContains('.bo-table', 'Chargé de communication');

        $this->client->request('GET', '/admin/annonces/focus-emploi?tab=online');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.bo-table', 'Chargé de communication');
        self::assertSelectorTextNotContains('.bo-table', 'Appel d\'offres voirie');
        self::assertSelectorExists('.bo-nav-link.active[href="/admin/annonces/focus-emploi"]');
    }

    private function online(string $title, AnnouncementCategory $category): Announcement
    {
        $announcement = (new Announcement())
            ->setCategory($category)
            ->setTitle($title)
            ->setOrganization('Organisation test')
            ->setDescription('Description de test suffisamment longue pour être valide.')
            ->setDurationDays(60);
        $announcement->publishByStaff($this->em()->getRepository(User::class)->findOneBy(['email' => 'admin@test.bj']), new \DateTimeImmutable('-1 hour'));
        $this->em()->persist($announcement);
        $this->em()->flush();

        return $announcement;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
