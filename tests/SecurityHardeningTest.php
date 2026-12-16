<?php

namespace App\Tests;

use App\Entity\Announcement;
use App\Entity\Article;
use App\Entity\Author;
use App\Entity\Category;
use App\Entity\Enum\AnnouncementCategory;
use App\Entity\Enum\AnnouncementStatus;
use App\Entity\Enum\ArticleStatus;
use App\Entity\User;
use App\Service\ImageUploader;
use App\Service\SvgSanitizer;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Correctifs de l'audit de sécurité : webhook de paiement, HTML des articles,
 * essais de connexion, modification des articles d'autrui, image géante,
 * e-mails des auteurs, en-têtes, plafonds des envois publics.
 * Base de test (suffixe « _test »), voir CouncilMeetingTest pour la préparer.
 */
final class SecurityHardeningTest extends WebTestCase
{
    private const PASSWORD = 'Mot-de-passe-de-test-1';
    private const WEBHOOK_SECRET = 'whsec_secret-de-test';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $connection = $this->em()->getConnection();
        self::assertMatchesRegularExpression('/_test(_[A-Za-z0-9]+)?$/', (string) $connection->getDatabase(), 'Les tests ne vident qu’une base de test.');

        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['ad_event', 'announcement', 'article_revision', 'article', 'author', 'category', 'user'] as $table) {
            $connection->executeStatement('DELETE FROM `'.$table.'`');
        }
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');
        static::getContainer()->get('cache.rate_limiter')->clear();
    }

    protected function tearDown(): void
    {
        unset($_SERVER['FEDAPAY_WEBHOOK_SECRET'], $_ENV['FEDAPAY_WEBHOOK_SECRET']);
        parent::tearDown();
    }

    // --- Webhook FedaPay -----------------------------------------------------

    public function testWebhookRefusesTheDefaultSecretFromTheRepository(): void
    {
        $announcement = $this->unpaidAnnouncement('424242');

        // Le secret de .env (« whsec_replace_me ») est public : la signature calculée avec lui est refusée.
        $this->postWebhook('424242', 'whsec_replace_me', time());

        self::assertResponseStatusCodeSame(401);
        $this->em()->clear();
        self::assertSame(AnnouncementStatus::PendingPayment, $this->em()->find(Announcement::class, $announcement->getId())->getStatus());
    }

    public function testWebhookAcceptsARealSecretWithAFreshTimestamp(): void
    {
        $announcement = $this->unpaidAnnouncement('515151');
        $_SERVER['FEDAPAY_WEBHOOK_SECRET'] = $_ENV['FEDAPAY_WEBHOOK_SECRET'] = self::WEBHOOK_SECRET;

        $this->postWebhook('515151', self::WEBHOOK_SECRET, time());

        self::assertResponseIsSuccessful();
        $this->em()->clear();
        self::assertSame(AnnouncementStatus::PendingReview, $this->em()->find(Announcement::class, $announcement->getId())->getStatus());
    }

    public function testWebhookAcceptsATimestampInMilliseconds(): void
    {
        $this->unpaidAnnouncement('616161');
        $_SERVER['FEDAPAY_WEBHOOK_SECRET'] = $_ENV['FEDAPAY_WEBHOOK_SECRET'] = self::WEBHOOK_SECRET;

        $this->postWebhook('616161', self::WEBHOOK_SECRET, time() * 1000);

        self::assertResponseIsSuccessful();
    }

    public function testWebhookRefusesAStaleTimestampAndABadSignature(): void
    {
        $announcement = $this->unpaidAnnouncement('717171');
        $_SERVER['FEDAPAY_WEBHOOK_SECRET'] = $_ENV['FEDAPAY_WEBHOOK_SECRET'] = self::WEBHOOK_SECRET;

        $this->postWebhook('717171', self::WEBHOOK_SECRET, time() - 7200);
        self::assertResponseStatusCodeSame(401, 'un webhook signé il y a 2 h est un rejeu');

        $this->postWebhook('717171', 'autre-secret', time());
        self::assertResponseStatusCodeSame(401);

        $this->em()->clear();
        self::assertSame(AnnouncementStatus::PendingPayment, $this->em()->find(Announcement::class, $announcement->getId())->getStatus());
    }

    // --- HTML des articles ---------------------------------------------------

    public function testArticleHtmlIsSanitizedOnThePublicPage(): void
    {
        $category = $this->category();
        $article = (new Article())->setTitle('Piégé')->setSlug('piege')->setCategory($category)->setAuthor($this->author('a@test.bj'))
            ->setContent('<h2 class="ql-align-center">Titre</h2><p>Texte <strong>fort</strong></p><img src=x onerror="alert(1)"><script>alert(2)</script>'
                .'<a href="javascript:alert(3)">piège</a><a href="https://exemple.bj">lien</a><iframe src="https://evil.tld"></iframe>'
                .'<ol><li data-list="bullet"><span class="ql-ui" contenteditable="false"></span>puce</li></ol>')
            ->setStatus(ArticleStatus::Published)->setPublishedAt(new \DateTimeImmutable('-1 hour'));
        $this->em()->persist($article);
        $this->em()->flush();

        $this->client->request('GET', '/article/piege');
        self::assertResponseIsSuccessful();
        $html = $this->client->getResponse()->getContent();

        foreach (['onerror', '<script>alert(2)', 'javascript:alert(3)', '<iframe'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $html, $forbidden);
        }
        self::assertStringContainsString('<p>Texte <strong>fort</strong></p>', $html, 'la mise en forme de l\'éditeur est conservée');
        self::assertStringContainsString('class="ql-align-center"', $html);
        self::assertStringContainsString('data-list="bullet"', $html);
        self::assertStringContainsString('href="https://exemple.bj"', $html);
    }

    // --- Connexion à l'admin -------------------------------------------------

    public function testAdminLoginIsThrottledAfterRepeatedFailures(): void
    {
        $this->user('admin@test.bj', ['ROLE_ADMIN']);
        $this->user('autre@test.bj', ['ROLE_ADMIN']);

        for ($i = 0; $i < 5; ++$i) {
            $this->basic('admin@test.bj', 'mauvais-'.$i);
            $this->client->request('GET', '/admin');
            self::assertResponseStatusCodeSame(401);
        }

        $this->basic('admin@test.bj', self::PASSWORD);
        $this->client->request('GET', '/admin');
        self::assertResponseStatusCodeSame(401, 'verrouillé : même le bon mot de passe est refusé');

        $this->basic('autre@test.bj', self::PASSWORD);
        $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful('un autre compte n\'est pas touché');

        static::getContainer()->get('cache.rate_limiter')->clear();
        $this->basic('admin@test.bj', self::PASSWORD);
        $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful('le verrou se lève à la fin de la fenêtre');
    }

    public function testSuccessfulLoginsAreNeverCounted(): void
    {
        $this->user('admin@test.bj', ['ROLE_ADMIN']);
        $this->basic('admin@test.bj', self::PASSWORD);
        for ($i = 0; $i < 12; ++$i) {
            $this->client->request('GET', '/admin');
            self::assertResponseIsSuccessful();
        }
    }

    public function testAdminRequiresAuthenticationEvenForAnExistingObject(): void
    {
        $author = $this->author('a@test.bj');
        $article = (new Article())->setTitle('T')->setSlug('t')->setContent('<p>x</p>')->setCategory($this->category())->setAuthor($author)->setStatus(ArticleStatus::Draft);
        $this->em()->persist($article);
        $this->em()->flush();

        foreach (['/admin/articles/'.$article->getId().'/edit', '/admin/articles/999999/edit', '/admin/users/1/edit'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseRedirects('/admin/connexion', null, $path);
        }
    }

    // --- Modifier l'article d'un confrère ------------------------------------

    public function testJournalistCannotEditAnotherJournalistsPublishedArticle(): void
    {
        $a = $this->user('a@test.bj', ['ROLE_EDITOR']);
        $this->user('b@test.bj', ['ROLE_EDITOR']);
        $article = $this->article('Article de A', $this->author('a@test.bj', $a), ArticleStatus::Published);

        $this->basic('b@test.bj');
        $this->client->request('GET', '/admin/articles/'.$article->getId().'/edit');
        self::assertResponseStatusCodeSame(403);

        $this->client->request('POST', '/admin/articles/'.$article->getId().'/history/1/restore');
        self::assertResponseStatusCodeSame(403);

        $this->em()->clear();
        self::assertSame(ArticleStatus::Published, $this->em()->find(Article::class, $article->getId())->getStatus(), 'l\'article reste en ligne');
    }

    public function testEditRemainsOpenToTheOwnerTheEditorInChiefAndOnDrafts(): void
    {
        $a = $this->user('a@test.bj', ['ROLE_EDITOR']);
        $this->user('b@test.bj', ['ROLE_EDITOR']);
        $this->user('chef@test.bj', ['ROLE_EDITOR_IN_CHIEF']);
        $authorA = $this->author('a@test.bj', $a);
        $published = $this->article('En ligne', $authorA, ArticleStatus::Published);
        $draft = $this->article('Brouillon', $authorA, ArticleStatus::Draft);

        foreach ([['a@test.bj', $published], ['chef@test.bj', $published], ['b@test.bj', $draft]] as [$email, $article]) {
            $this->basic($email);
            $this->client->request('GET', '/admin/articles/'.$article->getId().'/edit');
            self::assertResponseIsSuccessful($email.' / '.$article->getTitle());
        }
    }

    // --- Image géante --------------------------------------------------------

    public function testHugeDeclaredImageIsRejectedInsteadOfCrashingTheServer(): void
    {
        $path = $this->bombPng();
        $file = new UploadedFile($path, 'affiche.png', 'image/png', null, true);

        try {
            (new ImageUploader(sys_get_temp_dir().'/bb-bomb-out', new Filesystem(), new SvgSanitizer()))->upload($file);
            self::fail('Une image de 40 000 × 40 000 px aurait dû être refusée.');
        } catch (FileException $e) {
            self::assertStringContainsString('trop grande', $e->getMessage());
        }

        // Et le formulaire public la refuse avant tout décodage.
        $crawler = $this->client->request('GET', '/annonces/publier');
        $form = $crawler->selectButton(trim($crawler->filter('form button[type=submit]')->first()->text()))->form([
            'announcement_submission[category]' => 'emploi',
            'announcement_submission[title]' => 'Avec une image piégée',
            'announcement_submission[organization]' => 'Organisation test',
            'announcement_submission[description]' => 'Description de test suffisamment longue pour être valide.',
            'announcement_submission[contactName]' => 'Nom',
            'announcement_submission[contactEmail]' => 'a@b.cd',
            'announcement_submission[contactPhone]' => '+22900000000',
        ]);
        $form['announcement_submission[acceptTerms]']->tick();
        $form['announcement_submission[imageFile]']->upload($path);
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'trop grande');
        self::assertNull($this->em()->getRepository(Announcement::class)->findOneBy(['title' => 'Avec une image piégée']));
    }

    // --- API : e-mails des auteurs -------------------------------------------

    public function testAuthorEmailsAreHiddenFromTheAnonymousApi(): void
    {
        $this->author('alice-privee@test.bj');
        $this->user('admin@test.bj', ['ROLE_ADMIN']);

        $this->client->request('GET', '/api/authors', server: ['HTTP_ACCEPT' => 'application/ld+json']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('"firstName"', $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('alice-privee@test.bj', $this->client->getResponse()->getContent());

        $this->basic('admin@test.bj');
        $this->client->request('GET', '/api/authors', server: ['HTTP_ACCEPT' => 'application/ld+json']);
        self::assertStringContainsString('alice-privee@test.bj', $this->client->getResponse()->getContent(), 'la gestion des auteurs la voit toujours');
    }

    // --- En-têtes ------------------------------------------------------------

    public function testSecurityHeadersAreSent(): void
    {
        $this->client->request('GET', '/');
        $headers = $this->client->getResponse()->headers;

        self::assertSame('nosniff', $headers->get('X-Content-Type-Options'));
        self::assertSame('SAMEORIGIN', $headers->get('X-Frame-Options'));
        self::assertSame('strict-origin-when-cross-origin', $headers->get('Referrer-Policy'));
        self::assertStringContainsString("frame-ancestors 'self'", (string) $headers->get('Content-Security-Policy'));
        self::assertNotNull($headers->get('Permissions-Policy'));
        self::assertNull($headers->get('Strict-Transport-Security'), 'HSTS seulement en HTTPS');

        $this->client->request('GET', '/', server: ['HTTPS' => 'on']);
        self::assertSame('max-age=31536000', $this->client->getResponse()->headers->get('Strict-Transport-Security'));
    }

    // --- Plafonds des envois publics -----------------------------------------

    public function testPublicPostsAreCappedPerIp(): void
    {
        $statuses = [];
        for ($i = 0; $i < 12; ++$i) {
            $this->client->request('POST', '/contact');
            $statuses[] = $this->client->getResponse()->getStatusCode();
        }

        self::assertNotContains(429, \array_slice($statuses, 0, 10), 'les 10 premiers envois passent');
        self::assertSame(429, $statuses[10]);
        self::assertSame(429, $statuses[11]);
        self::assertNotNull($this->client->getResponse()->headers->get('Retry-After'));
    }

    public function testPublicRegistrationIsCappedAndStillIgnoresRoles(): void
    {
        $statuses = [];
        for ($i = 0; $i < 11; ++$i) {
            $this->client->request('POST', '/api/users', server: ['HTTP_ACCEPT' => 'application/ld+json', 'CONTENT_TYPE' => 'application/ld+json'], content: json_encode([
                'email' => "inscrit$i@test.bj", 'displayName' => 'Inscrit', 'plainPassword' => 'Abcdefg1!xyz', 'roles' => ['ROLE_ADMIN'],
            ]));
            $statuses[] = $this->client->getResponse()->getStatusCode();
        }

        self::assertSame(array_fill(0, 10, 201), \array_slice($statuses, 0, 10));
        self::assertSame(429, $statuses[10]);
        $created = $this->em()->getRepository(User::class)->findOneBy(['email' => 'inscrit0@test.bj']);
        self::assertSame(['ROLE_READER'], $created->getRoles());
    }

    // --- Outils --------------------------------------------------------------

    private function postWebhook(string $transactionId, string $secret, int $timestamp): void
    {
        $body = json_encode(['entity' => ['id' => (int) $transactionId, 'status' => 'approved']]);
        $signature = 't='.$timestamp.',s='.hash_hmac('sha256', $timestamp.'.'.$body, $secret);
        $this->client->request('POST', '/api/donations/webhook', server: ['HTTP_X_FEDAPAY_SIGNATURE' => $signature], content: $body);
    }

    private function unpaidAnnouncement(string $transactionId): Announcement
    {
        $announcement = (new Announcement())->setCategory(AnnouncementCategory::Job)->setTitle('Annonce impayée')->setOrganization('Org')
            ->setDescription('Description de test suffisamment longue.')->setDurationDays(7)->setAmount(5000);
        $announcement->setTransactionReference($transactionId);
        $this->em()->persist($announcement);
        $this->em()->flush();

        return $announcement;
    }

    private function bombPng(): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', \strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $png = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', 40000, 40000, 8, 2, 0, 0, 0)).$chunk('IDAT', gzcompress(str_repeat("\0", 1000))).$chunk('IEND', '');
        $path = sys_get_temp_dir().'/bb-bomb-'.bin2hex(random_bytes(3)).'.png';
        file_put_contents($path, $png);

        return $path;
    }

    private function user(string $email, array $roles): User
    {
        $user = (new User())->setEmail($email)->setDisplayName(ucfirst((string) strtok($email, '@')))->setRoles($roles);
        $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD));
        $this->em()->persist($user);
        $this->em()->flush();

        return $user;
    }

    private function basic(string $email, string $password = self::PASSWORD): void
    {
        $this->client->setServerParameters(['PHP_AUTH_USER' => $email, 'PHP_AUTH_PW' => $password]);
    }

    private function category(): Category
    {
        $category = $this->em()->getRepository(Category::class)->findOneBy(['slug' => 'politique']);
        if (!$category) {
            $category = (new Category())->setName('Politique')->setSlug('politique')->setColor('#e8453c');
            $this->em()->persist($category);
            $this->em()->flush();
        }

        return $category;
    }

    private function author(string $email, ?User $user = null): Author
    {
        $author = (new Author())->setFirstName('Alice')->setLastName('Test')->setEmail($email)->setUser($user);
        $this->em()->persist($author);
        $this->em()->flush();

        return $author;
    }

    private function article(string $title, Author $author, ArticleStatus $status): Article
    {
        $article = (new Article())->setTitle($title)->setSlug(strtolower(preg_replace('/\W+/', '-', $title)))->setContent('<p>Contenu</p>')
            ->setCategory($this->category())->setAuthor($author)->setStatus($status);
        if (ArticleStatus::Published === $status) {
            $article->setPublishedAt(new \DateTimeImmutable('-1 day'));
        }
        $this->em()->persist($article);
        $this->em()->flush();

        return $article;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
