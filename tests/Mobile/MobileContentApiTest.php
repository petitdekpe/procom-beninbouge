<?php

namespace App\Tests\Mobile;

use App\Entity\Article;
use App\Entity\ArticleView;
use App\Entity\Carousel;
use App\Entity\Category;
use App\Entity\Document;
use App\Entity\Enum\ArticleStatus;
use App\Entity\Recap;
use App\Entity\Role;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Accueil, récaps et documents de l'application mobile, sur la base de test
 * (même préparation que MobileApiTest).
 */
final class MobileContentApiTest extends WebTestCase
{
    private const PASSWORD = 'Mot-de-passe-de-test-1';

    private KernelBrowser $client;
    private int $categoryId;

    /** @var list<string> fichiers créés pendant le test, à supprimer */
    private array $files = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $connection = $this->em()->getConnection();
        self::assertMatchesRegularExpression('/_test(_[A-Za-z0-9]+)?$/', (string) $connection->getDatabase(), 'Les tests ne vident qu’une base de test.');

        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['mobile_token', 'mobile_request_key', 'article_revision', 'article_tag', 'article_document', 'article_view', 'article_share', 'comment', 'document', 'carousel_slide', 'carousel', 'recap', 'media', 'article', 'author', 'user', 'category', 'activity_log'] as $table) {
            $connection->executeStatement('DELETE FROM `'.$table.'`');
        }
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');
        static::getContainer()->get('cache.app')->clear();

        $category = (new Category())->setName('Société')->setSlug('societe')->setColor('#0B6E4F');
        $this->em()->persist($category);
        $this->em()->flush();
        $this->categoryId = (int) $category->getId();

        // Un pigiste n'a que le droit d'écrire : ni « stats.view » ni « recaps.manage ».
        if (null === $this->em()->getRepository(Role::class)->findOneBy(['code' => 'ROLE_PIGISTE'])) {
            $this->em()->persist((new Role())->setCode('ROLE_PIGISTE')->setLabel('Pigiste')->setPermissions(['articles.write']));
        }

        foreach (['journaliste' => ['ROLE_PIGISTE'], 'collegue' => ['ROLE_PIGISTE'], 'admin' => ['ROLE_ADMIN']] as $name => $roles) {
            $user = (new User())->setEmail($name.'@test.bj')->setDisplayName(ucfirst($name).' Test')->setRoles($roles);
            $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD));
            $this->em()->persist($user);
        }
        $this->em()->flush();
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $path) {
            @unlink(\dirname(__DIR__, 2).'/public'.$path);
        }
        parent::tearDown();
    }

    public function testHomeCountsReadsOnlyForThoseAllowed(): void
    {
        $journalist = $this->login('journaliste');
        $admin = $this->login('admin');

        $article = $this->call('POST', '/articles', $admin, [
            'clientId' => 'accueil-0001', 'title' => 'Une route neuve', 'content' => '<p>Texte de l’article.</p>', 'categoryId' => $this->categoryId,
        ])['article'];
        self::assertResponseStatusCodeSame(201);
        $published = $this->call('POST', '/articles/'.$article['id'].'/actions/publish', $admin, ['version' => $article['version']])['article'];
        self::assertSame('published', $published['status']);

        $entity = $this->em()->getRepository(Article::class)->find($article['id']);
        foreach (['a', 'b'] as $visitor) {
            $this->em()->persist((new ArticleView())->setArticle($entity)->setVisitorId($visitor));
        }
        $this->em()->flush();

        $home = $this->call('GET', '/home', $admin);
        self::assertResponseIsSuccessful();
        self::assertSame(2, $home['stats']['views']);
        self::assertFalse($home['stats']['ownViewsOnly']);
        self::assertSame(1, $home['stats']['articles']);
        self::assertSame(2, $home['items'][0]['views']);
        self::assertSame('Texte de l’article.', $home['items'][0]['excerpt']);

        $other = $this->call('GET', '/home', $journalist);
        self::assertSame(0, $other['stats']['views'], 'Sans stats.view, on ne voit que ses propres lectures.');
        self::assertNull($other['items'][0]['views']);

        $detail = $this->call('GET', '/articles/'.$article['id'], $admin)['article'];
        self::assertSame(2, $detail['stats']['views']);
        self::assertNull($this->call('GET', '/articles/'.$article['id'], $journalist)['article']['stats']);
    }

    public function testDraftsOfOthersStayOutOfTheFeed(): void
    {
        $journalist = $this->login('journaliste');
        $colleague = $this->login('collegue');
        $this->call('POST', '/articles', $journalist, [
            'clientId' => 'brouillon-001', 'title' => 'En cours', 'content' => '<p>x</p>', 'categoryId' => $this->categoryId,
        ]);
        self::assertResponseStatusCodeSame(201);

        self::assertCount(1, $this->call('GET', '/home?filter=drafts', $journalist)['items']);
        self::assertSame(1, $this->call('GET', '/home', $journalist)['stats']['drafts']);
        self::assertSame([], $this->call('GET', '/home', $colleague)['items']);
    }

    public function testRecapUploadAndPublication(): void
    {
        $journalist = $this->login('journaliste');
        $admin = $this->login('admin');
        $data = ['clientId' => 'recap-000001', 'title' => 'Le week-end', 'text' => "Première ligne <b>\nSeconde", 'publish' => false];

        $this->send('/recaps', $journalist, $data, ['video' => $this->video()]);
        self::assertResponseStatusCodeSame(403);

        $this->send('/recaps', $admin, $data, []);
        self::assertResponseStatusCodeSame(400);

        $recap = $this->send('/recaps', $admin, $data, ['video' => $this->video()])['recap'];
        self::assertResponseStatusCodeSame(201);
        $this->files[] = $recap['videoUrl'];
        self::assertSame('draft', $recap['status']);
        self::assertNull($recap['path']);
        self::assertSame("Première ligne <b>\nSeconde", $recap['text'], 'La légende reste du texte, jamais du HTML.');

        $again = $this->send('/recaps', $admin, $data, ['video' => $this->video()])['recap'];
        self::assertSame($recap['id'], $again['id']);
        self::assertSame(1, $this->em()->getRepository(Recap::class)->count([]));

        self::assertSame([], $this->call('GET', '/recaps', $journalist)['items'], 'Un brouillon ne se montre pas sans recaps.manage.');

        $published = $this->call('POST', '/recaps/'.$recap['id'].'/published', $admin, ['published' => true])['recap'];
        self::assertStringStartsWith('/recap/', $published['path']);
        self::assertCount(1, $this->call('GET', '/recaps', $journalist)['items']);
        self::assertSame('recap', $this->call('GET', '/home?filter=recaps', $journalist)['items'][0]['type']);
    }

    public function testCarouselUploadAndPublication(): void
    {
        $journalist = $this->login('journaliste');
        $admin = $this->login('admin');
        $data = ['clientId' => 'carrousel-0001', 'title' => 'Les chiffres', 'text' => "Première ligne <b>\nSeconde", 'format' => 'square', 'publish' => false];

        $this->send('/carousels', $journalist, $data, ['images' => [$this->png(), $this->png()]]);
        self::assertResponseStatusCodeSame(403);

        $this->send('/carousels', $admin, $data, ['images' => [$this->png()]]);
        self::assertResponseStatusCodeSame(400);

        $this->send('/carousels', $admin, $data, ['images' => array_map(fn () => $this->png(), range(1, 21))]);
        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->em()->getRepository(Carousel::class)->count([]));

        $carousel = $this->send('/carousels', $admin, $data, ['images' => [$this->png(), $this->png(), $this->png()]])['carousel'];
        self::assertResponseStatusCodeSame(201);
        array_push($this->files, ...$carousel['images']);
        self::assertSame('draft', $carousel['status']);
        self::assertNull($carousel['path']);
        self::assertSame('square', $carousel['format']);
        self::assertCount(3, $carousel['images']);
        self::assertSame($carousel['images'][0], $carousel['coverImage']);
        self::assertSame("Première ligne <b>\nSeconde", $carousel['text'], 'La légende reste du texte, jamais du HTML.');

        $again = $this->send('/carousels', $admin, $data, ['images' => [$this->png(), $this->png()]])['carousel'];
        self::assertSame($carousel['id'], $again['id'], 'Renvoyer la demande ne crée pas de doublon.');
        self::assertSame(1, $this->em()->getRepository(Carousel::class)->count([]));

        self::assertSame([], $this->call('GET', '/carousels', $journalist)['items'], 'Un brouillon ne se montre pas sans recaps.manage.');
        $this->call('GET', '/carousels/'.$carousel['id'], $journalist);
        self::assertResponseStatusCodeSame(404);
        self::assertSame('draft', $this->call('GET', '/home?filter=carousels', $admin)['items'][0]['status'], 'Un éditeur retrouve ses brouillons dans le fil.');

        $published = $this->call('POST', '/carousels/'.$carousel['id'].'/published', $admin, ['published' => true])['carousel'];
        self::assertStringStartsWith('/carrousel/', $published['path']);
        self::assertCount(1, $this->call('GET', '/carousels', $journalist)['items']);
        self::assertSame($carousel['id'], $this->call('GET', '/carousels/'.$carousel['id'], $journalist)['carousel']['id']);

        // Un article publié existe : il ne doit apparaître que dans « Tous » et « Articles », jamais dans « Carrousels ».
        $article = $this->call('POST', '/articles', $admin, ['clientId' => 'filtre-0001', 'title' => 'Un article', 'content' => '<p>x</p>', 'categoryId' => $this->categoryId])['article'];
        $this->call('POST', '/articles/'.$article['id'].'/actions/publish', $admin, ['version' => $article['version']]);
        $types = static fn (array $items): array => array_values(array_unique(array_column($items, 'type')));
        self::assertSame(['carousel'], $types($this->call('GET', '/home?filter=carousels', $admin)['items']));
        self::assertSame(['article'], $types($this->call('GET', '/home?filter=articles', $admin)['items']));
        self::assertEqualsCanonicalizing(['article', 'carousel'], $types($this->call('GET', '/home?filter=all', $admin)['items']));

        $item = $this->call('GET', '/home?filter=carousels', $journalist)['items'][0];
        self::assertSame('carousel', $item['type']);
        self::assertSame(3, $item['imageCount']);
        self::assertSame(1, $this->call('GET', '/home', $journalist)['stats']['carousels']);
    }

    public function testDocumentImportListAndAttachment(): void
    {
        $journalist = $this->login('journaliste');

        $this->send('/documents', $journalist, ['clientId' => 'document-0001'], ['file' => $this->file('x.php', '<?php echo 1;')]);
        self::assertResponseStatusCodeSame(422);

        $document = $this->send('/documents', $journalist, ['clientId' => 'document-0002', 'name' => 'Budget 2027'], [
            'file' => $this->file('budget.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF"),
        ])['document'];
        self::assertResponseStatusCodeSame(201);
        $this->files[] = $this->em()->getRepository(Document::class)->find($document['id'])->getFilePath();
        self::assertSame('/documents/budget-2027', $document['path']);
        self::assertSame('PDF', $document['extension']);

        self::assertCount(1, $this->call('GET', '/documents?type=pdf&q=budget', $journalist)['items']);
        self::assertSame([], $this->call('GET', '/documents?type=word', $journalist)['items']);

        $article = $this->call('POST', '/articles', $journalist, [
            'clientId' => 'avec-piece-001', 'title' => 'Le budget', 'content' => '<p>x</p>', 'categoryId' => $this->categoryId,
            'documentIds' => [$document['id']],
        ])['article'];
        self::assertSame([$document['id']], $article['documentIds']);
        self::assertSame('Budget 2027', $article['documents'][0]['name']);

        $updated = $this->call('PUT', '/articles/'.$article['id'], $journalist, ['version' => $article['version'], 'documentIds' => []])['article'];
        self::assertSame([], $updated['documents']);
        self::assertNotSame($article['version'], $updated['version']);
        self::assertSame(ArticleStatus::Draft->value, $updated['status']);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function login(string $name): string
    {
        return $this->call('POST', '/login', null, ['email' => $name.'@test.bj', 'password' => self::PASSWORD, 'device' => 'Test'])['token'];
    }

    /** @return array<string, mixed> */
    private function call(string $method, string $path, ?string $token, ?array $body = null): array
    {
        $this->client->request(
            $method,
            '/api/mobile/v1'.$path,
            server: ['CONTENT_TYPE' => 'application/json'] + (null === $token ? [] : ['HTTP_AUTHORIZATION' => 'Bearer '.$token]),
            content: null === $body ? '' : json_encode($body),
        );

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    /**
     * @param array<string, mixed>        $data
     * @param array<string, UploadedFile> $files
     *
     * @return array<string, mixed>
     */
    private function send(string $path, string $token, array $data, array $files): array
    {
        $this->client->request('POST', '/api/mobile/v1'.$path, ['data' => json_encode($data)], $files, ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function file(string $name, string $content): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'bb');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function png(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'bb');
        imagepng(imagecreatetruecolor(30, 40), $path);

        return new UploadedFile($path, 'image.png', null, null, true);
    }

    /** En-tête MP4 minimal : suffisant pour que le type soit reconnu. */
    private function video(): UploadedFile
    {
        return $this->file('recap.mp4', "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom\x00\x00\x00\x08free".str_repeat("\x00", 64));
    }
}
