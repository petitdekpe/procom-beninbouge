<?php

namespace App\Tests;

use App\Entity\Announcement;
use App\Entity\Enum\AnnouncementCategory;
use App\Entity\User;
use App\Repository\AnnouncementRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Priorité d'affichage des annonces, en carte d'accueil et en pop-up : la
 * rédaction la règle (formulaire ou bouton de la liste), les requêtes
 * publiques la respectent. Base de test (suffixe « _test »), voir
 * CouncilMeetingTest pour la préparer.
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

    public function testPriorityCardComesFirstEvenWhenOlder(): void
    {
        $this->online('Carte récente 1', '-1 hour', card: true);
        $this->online('Carte récente 2', '-2 hours', card: true);
        $this->online('Carte récente 3', '-3 hours', card: true);
        $old = $this->online('Carte ancienne prioritaire', '-20 days', card: true, priorityCard: true);

        $cards = $this->repository()->findOnlineForHomeCard(3);

        self::assertCount(3, $cards);
        self::assertSame($old, $cards[0], 'la carte prioritaire est première, même si elle est la plus ancienne');
        self::assertNotContains($old, \array_slice($cards, 1), 'et elle n\'apparaît qu\'une fois');
        // Plus de cartes que de places : les autres tirent leur tour (voir testCardsRotateWhenThereAreMoreThanSlots).
    }

    public function testCardsRotateWhenThereAreMoreThanSlots(): void
    {
        $all = [];
        for ($i = 1; $i <= 5; ++$i) {
            $all[$this->online('Carte '.$i, '-'.$i.' hours', card: true)->getId()] = true;
        }

        $seen = [];
        for ($draw = 0; $draw < 80; ++$draw) {
            $cards = $this->repository()->findOnlineForHomeCard(3);
            self::assertCount(3, $cards);
            foreach ($cards as $card) {
                $seen[$card->getId()] = true;
            }
        }
        self::assertCount(5, $seen, 'aucune carte payante ne reste invisible : toutes finissent par être affichées');
    }

    public function testCardsKeepRecencyOrderWhenThereIsRoomForAll(): void
    {
        $this->online('Ancienne', '-5 hours', card: true);
        $this->online('Récente', '-1 hour', card: true);

        for ($draw = 0; $draw < 10; ++$draw) {
            $titles = array_map(static fn (Announcement $a): string => $a->getTitle(), $this->repository()->findOnlineForHomeCard(3));
            self::assertSame(['Récente', 'Ancienne'], $titles);
        }
    }

    public function testPriorityPopupIsAlwaysInTheSliderAndFirst(): void
    {
        for ($i = 1; $i <= 7; ++$i) {
            $this->online('Pop-up '.$i, '-'.$i.' hours', popup: true);
        }
        $priority = $this->online('Pop-up prioritaire', '-30 days', popup: true, priorityPopup: true);

        for ($draw = 0; $draw < 30; ++$draw) {
            $popups = $this->repository()->findOnlinePopups();
            self::assertCount(5, $popups, 'le slider reste limité à 5');
            self::assertSame($priority, $popups[0], 'le pop-up prioritaire ouvre toujours le slider');
        }
    }

    public function testSeveralPriorityPopupsShareTheFirstSlides(): void
    {
        $a = $this->online('Prioritaire A', '-1 hour', popup: true, priorityPopup: true);
        $b = $this->online('Prioritaire B', '-2 hours', popup: true, priorityPopup: true);
        for ($i = 1; $i <= 6; ++$i) {
            $this->online('Pop-up '.$i, '-'.$i.' hours', popup: true);
        }

        $firsts = [];
        for ($draw = 0; $draw < 40; ++$draw) {
            $popups = $this->repository()->findOnlinePopups();
            self::assertEqualsCanonicalizing([$a, $b], \array_slice($popups, 0, 2), 'les deux prioritaires passent avant les autres');
            $firsts[$popups[0]->getId()] = true;
        }
        self::assertCount(2, $firsts, 'chacun ouvre le slider à tour de rôle');
    }

    public function testPopupAndCardPrioritiesAreIndependent(): void
    {
        $this->online('Prioritaire en carte seulement', '-20 days', card: true, popup: true, priorityCard: true);
        $other = $this->online('Autre', '-1 hour', card: true, popup: true);

        self::assertSame('Prioritaire en carte seulement', $this->repository()->findOnlineForHomeCard(1)[0]->getTitle());
        self::assertCount(2, $this->repository()->findOnlinePopups());
        self::assertNotNull($other->getId());
    }

    public function testStaffFormHasBothPrioritiesAndPublicFormDoesNot(): void
    {
        $this->client->request('GET', '/annonces/publier');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('input[name$="[priorityCard]"]');
        self::assertSelectorNotExists('input[name$="[priorityPopup]"]', 'un annonceur ne règle jamais sa priorité');

        $this->asAdmin();
        $crawler = $this->client->request('GET', '/admin/annonces/nouvelle');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('input[type="checkbox"][name$="[priorityCard]"]'));
        self::assertCount(1, $crawler->filter('input[type="checkbox"][name$="[priorityPopup]"]'));
    }

    public function testStaffCreatesAnnouncementWithPriorities(): void
    {
        $this->asAdmin();
        $crawler = $this->client->request('GET', '/admin/annonces/nouvelle');
        $form = $crawler->filter('form.bo-wizard')->form([
            'announcement_submission[category]' => 'emploi',
            'announcement_submission[title]' => 'Recrutement prioritaire',
            'announcement_submission[organization]' => 'Organisation test',
            'announcement_submission[description]' => 'Description de test suffisamment longue pour être valide.',
        ]);
        $form['announcement_submission[withHomeCard]']->tick();
        $form['announcement_submission[priorityCard]']->tick();
        $form['announcement_submission[withPopup]']->tick();
        $form['announcement_submission[priorityPopup]']->tick();
        $this->client->submit($form);

        // Offre d'emploi : retour à la liste « Focus emploi ».
        self::assertResponseRedirects('/admin/annonces/focus-emploi?tab=online');
        $announcement = $this->repository()->findOneBy(['title' => 'Recrutement prioritaire']);
        self::assertTrue($announcement->isPriorityCard());
        self::assertTrue($announcement->isPriorityPopup());
    }

    public function testPriorityNeedsTheMatchingPlacement(): void
    {
        $this->asAdmin();
        $crawler = $this->client->request('GET', '/admin/annonces/nouvelle');
        $form = $crawler->filter('form.bo-wizard')->form([
            'announcement_submission[category]' => 'emploi',
            'announcement_submission[title]' => 'Priorité sans carte',
            'announcement_submission[organization]' => 'Organisation test',
            'announcement_submission[description]' => 'Description de test suffisamment longue pour être valide.',
        ]);
        $form['announcement_submission[priorityCard]']->tick();
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Cochez d\'abord « Carte sur la page d\'accueil »');
        self::assertNull($this->repository()->findOneBy(['title' => 'Priorité sans carte']));
    }

    public function testStaffTogglesPriorityFromTheOnlineList(): void
    {
        $announcement = $this->online('À promouvoir', '-1 hour', card: true);
        $this->asAdmin();

        // Les offres d'emploi (catégorie des annonces de ce test) sont dans la liste « Focus emploi ».
        $crawler = $this->client->request('GET', '/admin/annonces/focus-emploi?tab=online');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('form[action$="/priorite/card"]'), 'bouton pour la carte');
        self::assertCount(0, $crawler->filter('form[action$="/priorite/popup"]'), 'pas de bouton pop-up : l\'annonce n\'y est pas affichée');

        $this->client->submit($crawler->filter('form[action$="/priorite/card"]')->form());
        self::assertResponseRedirects('/admin/annonces/focus-emploi?tab=online');
        $this->em()->clear();
        self::assertTrue($this->em()->find(Announcement::class, $announcement->getId())->isPriorityCard());

        // Un second clic retire la priorité.
        $crawler = $this->client->request('GET', '/admin/annonces/focus-emploi?tab=online');
        $this->client->submit($crawler->filter('form[action$="/priorite/card"]')->form());
        $this->em()->clear();
        self::assertFalse($this->em()->find(Announcement::class, $announcement->getId())->isPriorityCard());

        // Sans jeton CSRF valide, ou pour un pop-up non acheté : rien ne change.
        $this->client->request('POST', '/admin/annonces/'.$announcement->getId().'/priorite/card', ['_token' => 'x']);
        $this->client->request('POST', '/admin/annonces/'.$announcement->getId().'/priorite/popup');
        $this->em()->clear();
        $reloaded = $this->em()->find(Announcement::class, $announcement->getId());
        self::assertFalse($reloaded->isPriorityCard());
        self::assertFalse($reloaded->isPriorityPopup());
    }

    private function online(string $title, string $startedAgo, bool $card = false, bool $popup = false, bool $priorityCard = false, bool $priorityPopup = false): Announcement
    {
        $announcement = (new Announcement())
            ->setCategory(AnnouncementCategory::Job)
            ->setTitle($title)
            ->setOrganization('Organisation test')
            ->setDescription('Description de test suffisamment longue pour être valide.')
            ->setWithHomeCard($card)
            ->setWithPopup($popup)
            ->setPriorityCard($priorityCard)
            ->setPriorityPopup($priorityPopup)
            ->setDurationDays(60);
        $announcement->publishByStaff($this->em()->getRepository(User::class)->findOneBy(['email' => 'admin@test.bj']), new \DateTimeImmutable($startedAgo));
        $this->em()->persist($announcement);
        $this->em()->flush();

        return $announcement;
    }

    private function repository(): AnnouncementRepository
    {
        return $this->em()->getRepository(Announcement::class);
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
