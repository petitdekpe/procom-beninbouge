<?php

namespace App\Tests\Ai;

use App\Entity\ActivityLog;
use App\Entity\Article;
use App\Entity\Category;
use App\Entity\Comment;
use App\Entity\ContactMessage;
use App\Entity\Enum\CommentStatus;
use App\Entity\Enum\ContactStatus;
use App\Entity\Enum\ContactSubject;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Accès des applications d'IA : serveur OAuth (découverte, inscription,
 * accord dans l'admin, PKCE, renouvellement, révocation) et serveur MCP
 * (outils d'articles et de modération, toujours avec les droits du compte).
 * Base de test (suffixe « _test ») : voir tests/Mobile/MobileApiTest.php.
 */
final class McpServerTest extends WebTestCase
{
    private const PASSWORD = 'Mot-de-passe-de-test-1';
    private const CALLBACK = 'https://claude.ai/api/mcp/auth_callback';

    private KernelBrowser $client;
    private int $categoryId;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // Les jetons CSRF « sans état » (csrf.yaml) sont validés par l'origine de la requête.
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');

        $connection = $this->em()->getConnection();
        self::assertMatchesRegularExpression('/_test(_[A-Za-z0-9]+)?$/', (string) $connection->getDatabase(), 'Les tests ne vident qu’une base de test.');

        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['ai_grant', 'ai_client', 'comment', 'contact_message', 'mobile_token', 'mobile_request_key', 'article_revision', 'article_tag', 'article_document', 'media', 'article', 'author', 'user', 'category', 'activity_log'] as $table) {
            $connection->executeStatement('DELETE FROM `'.$table.'`');
        }
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');
        static::getContainer()->get('cache.app')->clear();
        static::getContainer()->get('cache.rate_limiter')->clear();

        $category = (new Category())->setName('Société')->setSlug('societe')->setColor('#0B6E4F');
        $this->em()->persist($category);
        $this->em()->flush();
        $this->categoryId = (int) $category->getId();

        foreach (['journaliste' => ['ROLE_EDITOR'], 'admin' => ['ROLE_ADMIN'], 'lecteur' => []] as $name => $roles) {
            $user = (new User())->setEmail($name.'@test.bj')->setDisplayName(ucfirst($name).' Test')->setRoles($roles);
            $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD));
            if ('journaliste' === $name) {
                // Rédige, mais ne modère pas : les refus de modération se vérifient sur ce compte.
                $user->setDeniedPermissions(['comments.moderate']);
            }
            $this->em()->persist($user);
        }
        $this->em()->flush();
    }

    protected function tearDown(): void
    {
        static::getContainer()->get('cache.rate_limiter')->clear();
        parent::tearDown();
    }

    // ---- Découverte et inscription -----------------------------------------

    public function testDiscoveryAndUnauthorizedCalls(): void
    {
        $this->client->request('POST', '/mcp', server: ['CONTENT_TYPE' => 'application/json'], content: '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}');
        self::assertResponseStatusCodeSame(401);
        self::assertStringContainsString('resource_metadata="http://localhost/.well-known/oauth-protected-resource/mcp"', (string) $this->client->getResponse()->headers->get('WWW-Authenticate'));

        $resource = $this->getJson('/.well-known/oauth-protected-resource/mcp');
        self::assertSame('http://localhost/mcp', $resource['resource']);
        self::assertSame(['http://localhost'], $resource['authorization_servers']);

        $server = $this->getJson('/.well-known/oauth-authorization-server');
        self::assertSame('http://localhost', $server['issuer']);
        self::assertSame('http://localhost/admin/acces-ia/autoriser', $server['authorization_endpoint']);
        self::assertSame('http://localhost/oauth/register', $server['registration_endpoint']);
        self::assertSame(['S256'], $server['code_challenge_methods_supported']);

        $this->mcp('bba_inconnu', 'tools/list');
        self::assertResponseStatusCodeSame(401);
        self::assertStringContainsString('error="invalid_token"', (string) $this->client->getResponse()->headers->get('WWW-Authenticate'));
    }

    public function testRegistrationOnlyAcceptsClaudeAndLocalCallbacks(): void
    {
        foreach (['https://evil.example/callback', 'https://claude.ai.evil.example/cb', 'http://claude.ai/api/mcp/auth_callback', 'javascript:alert(1)'] as $uri) {
            $this->register([$uri]);
            self::assertResponseStatusCodeSame(400, $uri);
        }

        $client = $this->register([self::CALLBACK, 'http://localhost:33418/callback']);
        self::assertResponseStatusCodeSame(201);
        self::assertStringStartsWith('bbk_', $client['client_id']);
        self::assertSame('none', $client['token_endpoint_auth_method']);
        self::assertArrayNotHasKey('client_secret', $client);

        $confidential = $this->register([self::CALLBACK], 'client_secret_post');
        self::assertStringStartsWith('bbs_', $confidential['client_secret']);
    }

    // ---- Accord dans l'administration --------------------------------------

    public function testConsentScreenPkceRefreshAndRevocation(): void
    {
        $clientId = $this->register([self::CALLBACK])['client_id'];
        $verifier = str_repeat('v', 50);
        $query = $this->authorizeQuery($clientId, $verifier);

        // Pas connecté : connexion à l'admin, puis retour à la demande d'accord.
        $this->client->request('GET', '/admin/acces-ia/autoriser?'.$query);
        $this->assertRedirectsTo('/admin/connexion');
        $this->loginForm('journaliste');
        self::assertSame('/admin/acces-ia/autoriser', $this->location());
        parse_str((string) parse_url($this->location(withQuery: true), \PHP_URL_QUERY), $back);
        parse_str($query, $sent);
        self::assertEquals($sent, $back);

        $crawler = $this->client->request('GET', '/admin/acces-ia/autoriser?'.$query);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Autoriser');
        self::assertStringContainsString('rédiger', $crawler->filter('ul')->text());
        self::assertStringNotContainsString('commentaires', $crawler->filter('.bb-auth-card')->text(), 'Un journaliste ne modère pas : ce n\'est pas proposé.');

        // Adresse de retour non déclarée : aucune redirection, l'erreur s'affiche ici.
        $this->client->request('GET', '/admin/acces-ia/autoriser?'.$this->authorizeQuery($clientId, $verifier, ['redirect_uri' => 'https://claude.ai/autre']));
        self::assertResponseStatusCodeSame(400);

        // Sans PKCE : renvoi à l'application avec une erreur.
        $this->client->request('GET', '/admin/acces-ia/autoriser?'.$this->authorizeQuery($clientId, $verifier, ['code_challenge' => '']));
        self::assertStringStartsWith(self::CALLBACK.'?error=invalid_request', $this->location(withQuery: true, absolute: true));

        // Refus.
        $this->consent($clientId, $verifier, 'deny');
        $result = $this->callbackParams();
        self::assertSame('access_denied', $result['error']);
        self::assertSame('etat-123', $result['state']);

        // Mauvais vérificateur PKCE : refusé, et le code ne resservira pas.
        $code = $this->consent($clientId, $verifier, 'allow');
        $this->tokenRequest(['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $clientId, 'redirect_uri' => self::CALLBACK, 'code_verifier' => str_repeat('x', 50)]);
        self::assertResponseStatusCodeSame(400);
        $this->tokenRequest(['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $clientId, 'redirect_uri' => self::CALLBACK, 'code_verifier' => $verifier]);
        self::assertResponseStatusCodeSame(400);

        $tokens = $this->exchange($clientId, $this->consent($clientId, $verifier, 'allow'), $verifier);
        $this->mcp($tokens['access_token'], 'tools/list');
        self::assertResponseIsSuccessful();

        // Renouvellement : nouvelle paire, l'ancienne ne sert plus.
        $renewed = $this->tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $clientId]);
        self::assertResponseIsSuccessful();
        $this->mcp($tokens['access_token'], 'tools/list');
        self::assertResponseStatusCodeSame(401);
        $this->tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $clientId]);
        self::assertResponseStatusCodeSame(400);
        $this->mcp($renewed['access_token'], 'tools/list');
        self::assertResponseIsSuccessful();

        // « Accès IA » : la personne voit l'accès et le retire.
        $crawler = $this->client->request('GET', '/admin/acces-ia');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.bo-table', 'Claude');
        self::assertStringContainsString('http://localhost/mcp', $crawler->filter('code')->text());
        $this->client->submit($crawler->selectButton('Retirer l\'accès')->form());
        $this->mcp($renewed['access_token'], 'tools/list');
        self::assertResponseStatusCodeSame(401);
    }

    public function testPasswordChangeCutsTheAccess(): void
    {
        $token = $this->connect('journaliste');
        $this->mcp($token, 'tools/list');
        self::assertResponseIsSuccessful();

        $this->user('journaliste')->setPassword('autre-empreinte');
        $this->em()->flush();
        $this->mcp($token, 'tools/list');
        self::assertResponseStatusCodeSame(401);
    }

    public function testAccountWithoutPermissionCannotAuthorize(): void
    {
        $clientId = $this->register([self::CALLBACK])['client_id'];
        $query = $this->authorizeQuery($clientId, str_repeat('v', 50));
        $this->client->request('GET', '/admin/acces-ia/autoriser?'.$query);
        $this->loginForm('lecteur');
        $this->client->request('GET', '/admin/acces-ia/autoriser?'.$query);
        self::assertFalse($this->client->getResponse()->isRedirect(), 'Aucun code ne doit être remis.');
        self::assertContains($this->client->getResponse()->getStatusCode(), [400, 403]);
        self::assertStringNotContainsString('bbc_', (string) $this->client->getResponse()->getContent());
    }

    // ---- Outils MCP --------------------------------------------------------

    public function testProtocolAndEditorialToolsForAJournalist(): void
    {
        $token = $this->connect('journaliste');

        $init = $this->mcp($token, 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1']]);
        self::assertSame('2025-06-18', $init['result']['protocolVersion']);
        self::assertSame('benin-bouge', $init['result']['serverInfo']['name']);
        self::assertStringContainsString('Journaliste Test', $init['result']['instructions']);

        $this->client->request('POST', '/mcp', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$token], content: '{"jsonrpc":"2.0","method":"notifications/initialized"}');
        self::assertResponseStatusCodeSame(202);

        $this->mcp($token, 'ping');
        self::assertStringContainsString('"result":{}', (string) $this->client->getResponse()->getContent());
        $names = array_column($this->mcp($token, 'tools/list')['result']['tools'], 'name');
        self::assertContains('create_article', $names);
        self::assertContains('moderate_comment', $names);

        $profile = $this->tool($token, 'get_profile');
        self::assertContains('articles.write', $profile['user']['permissions']);

        $created = $this->tool($token, 'create_article', ['title' => 'Un marché rénové à Cotonou', 'content' => '<p>Texte rédigé par l\'IA.</p><h2>Intertitre</h2><p>Suite.</p>', 'categoryId' => $this->categoryId, 'status' => 'published']);
        $article = $created['article'];
        self::assertSame('draft', $article['status'], 'Toujours un brouillon, quoi que l\'IA envoie.');
        self::assertSame('Journaliste Test', $article['author']);
        self::assertNotContains('publish', $article['actions']);

        // HTML hors de ce que l'éditeur du site accepte : refusé.
        $refused = $this->tool($token, 'update_article', ['id' => $article['id'], 'version' => $article['version'], 'content' => '<p onclick="x()">Piège</p>'], expectError: true);
        self::assertStringContainsString('mise en forme', $refused['error']);

        // Version périmée : conflit, rien n'est écrasé.
        $this->tool($token, 'update_article', ['id' => $article['id'], 'version' => 'perimee', 'title' => 'Autre titre'], expectError: true);

        $this->tool($token, 'article_action', ['id' => $article['id'], 'version' => $article['version'], 'action' => 'publish'], expectError: true);
        $submitted = $this->tool($token, 'article_action', ['id' => $article['id'], 'version' => $article['version'], 'action' => 'submit']);
        self::assertSame('in_review', $submitted['article']['status']);

        $list = $this->tool($token, 'list_articles', ['scope' => 'mine']);
        self::assertSame([$article['id']], array_column($list['items'], 'id'));

        // Modération : pas avec les droits d'un journaliste.
        self::assertStringContainsString('comments.moderate', $this->tool($token, 'list_comments', [], expectError: true)['error']);
        self::assertStringContainsString('contact.manage', $this->tool($token, 'list_contact_messages', [], expectError: true)['error']);

        // Jamais de téléchargement depuis le réseau interne du serveur.
        $this->tool($token, 'upload_image_from_url', ['url' => 'http://127.0.0.1/image.png'], expectError: true);

        $unknown = $this->mcp($token, 'tools/call', ['name' => 'drop_database', 'arguments' => []]);
        self::assertSame(-32602, $unknown['error']['code']);
        self::assertSame(-32601, $this->mcp($token, 'sampling/createMessage')['error']['code']);
    }

    public function testModerationToolsForAnAdmin(): void
    {
        $token = $this->connect('admin');

        $article = $this->tool($token, 'create_article', ['title' => 'Fête de l\'igname', 'content' => '<p>Texte.</p>', 'categoryId' => $this->categoryId])['article'];
        self::assertSame('draft', $article['status']);
        self::assertContains('publish', $article['actions'], 'Un administrateur publie son brouillon sans passer par la relecture.');
        $published = $this->tool($token, 'article_action', ['id' => $article['id'], 'version' => $article['version'], 'action' => 'publish']);
        self::assertSame('published', $published['article']['status']);
        self::assertSame('Admin Test', $published['article']['author'], 'Publié sous la signature du compte connecté.');
        self::assertNotNull($published['article']['publishedAt']);
        $stored = $this->em()->getRepository(Article::class)->find($article['id']);
        self::assertSame('admin@test.bj', $stored->getAuthor()?->getUser()?->getEmail());

        $comment = (new Comment())->setContent('Bravo pour cet article.')->setAuthorName('Kossi')->setAuthorEmail('kossi@exemple.bj')
            ->setArticle($this->em()->getRepository(Article::class)->find($article['id']));
        $message = (new ContactMessage())->setFullName('Afi Mensah')->setEmail('afi@exemple.bj')->setPhone('+22901000000')->setSubject(ContactSubject::Partnership)->setMessage('Bonjour, nous souhaitons un partenariat.');
        $this->em()->persist($comment);
        $this->em()->persist($message);
        $this->em()->flush();

        $comments = $this->tool($token, 'list_comments');
        self::assertSame(1, $comments['total']);
        self::assertSame('Kossi', $comments['items'][0]['author']);
        self::assertArrayNotHasKey('email', $comments['items'][0], 'L\'e-mail du lecteur ne sert pas à modérer.');

        $this->tool($token, 'moderate_comment', ['id' => $comment->getId(), 'decision' => 'approve']);
        $this->em()->clear();
        self::assertSame(CommentStatus::Approved, $this->em()->getRepository(Comment::class)->find($comment->getId())->getStatus());
        self::assertNotNull($this->em()->getRepository(ActivityLog::class)->findOneBy(['entityType' => 'Comment', 'entityId' => $comment->getId()]));

        $messages = $this->tool($token, 'list_contact_messages');
        self::assertSame('Afi Mensah', $messages['items'][0]['fullName']);
        $updated = $this->tool($token, 'update_contact_message', ['id' => $message->getId(), 'status' => 'done']);
        self::assertTrue($updated['message']['read']);
        $this->em()->clear();
        self::assertSame(ContactStatus::Done, $this->em()->getRepository(ContactMessage::class)->find($message->getId())->getStatus());
        self::assertSame(0, $this->tool($token, 'list_contact_messages')['total']);
    }

    public function testImageUploadFromUrlLandsInTheMediaLibrary(): void
    {
        $image = imagecreatetruecolor(40, 20);
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();

        // Aucun accès au réseau : le site distant est simulé (adresse IP publique, sans DNS).
        self::ensureKernelShutdown();
        $this->client = static::createClient();
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');
        $this->client->disableReboot();
        static::getContainer()->set('http_client', new MockHttpClient([
            new MockResponse($png, ['http_code' => 200, 'response_headers' => ['Content-Type: image/png']]),
            new MockResponse('<html>pas une image</html>', ['http_code' => 200, 'response_headers' => ['Content-Type: text/html']]),
        ]));

        $token = $this->connect('journaliste');
        $uploaded = $this->tool($token, 'upload_image_from_url', ['url' => 'https://93.184.215.14/photos/marche.png']);
        self::assertMatchesRegularExpression('#^/uploads/images/.+#', $uploaded['url']);
        $file = \dirname(__DIR__, 2).'/public'.$uploaded['url'];
        self::assertFileExists($file);
        @unlink($file);

        self::assertStringContainsString('pas une image', $this->tool($token, 'upload_image_from_url', ['url' => 'https://93.184.215.14/page.html'], expectError: true)['error']);
    }

    // ---- Outils de test ----------------------------------------------------

    /** Inscription, connexion, accord et échange du code : rend un jeton d'accès. */
    private function connect(string $name): string
    {
        $clientId = $this->register([self::CALLBACK])['client_id'];
        $verifier = bin2hex(random_bytes(32));
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', '/admin/acces-ia/autoriser?'.$this->authorizeQuery($clientId, $verifier));
        $this->loginForm($name);

        return $this->exchange($clientId, $this->consent($clientId, $verifier, 'allow'), $verifier)['access_token'];
    }

    /**
     * @param list<string> $redirectUris
     *
     * @return array<string, mixed>
     */
    private function register(array $redirectUris, string $method = 'none'): array
    {
        $this->client->request('POST', '/oauth/register', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
            'client_name' => 'Claude',
            'redirect_uris' => $redirectUris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => $method,
        ]));

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    /** @param array<string, string> $override */
    private function authorizeQuery(string $clientId, string $verifier, array $override = []): string
    {
        return http_build_query($override + [
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::CALLBACK,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'state' => 'etat-123',
            'scope' => 'redaction',
        ]);
    }

    /** Clique « Autoriser » ou « Refuser » ; rend le code reçu par l'application, s'il y en a un. */
    private function consent(string $clientId, string $verifier, string $decision): ?string
    {
        $crawler = $this->client->request('GET', '/admin/acces-ia/autoriser?'.$this->authorizeQuery($clientId, $verifier));
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->selectButton('allow' === $decision ? 'Autoriser' : 'Refuser')->form());
        self::assertStringStartsWith(self::CALLBACK.'?', $this->location(withQuery: true, absolute: true));

        return $this->callbackParams()['code'] ?? null;
    }

    /** @return array<string, string> */
    private function callbackParams(): array
    {
        parse_str((string) parse_url((string) $this->client->getResponse()->headers->get('Location'), \PHP_URL_QUERY), $params);
        self::assertSame('http://localhost', $params['iss'] ?? null);

        return $params;
    }

    /** @return array<string, mixed> */
    private function exchange(string $clientId, ?string $code, string $verifier): array
    {
        self::assertNotNull($code);
        $tokens = $this->tokenRequest(['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $clientId, 'redirect_uri' => self::CALLBACK, 'code_verifier' => $verifier]);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());
        self::assertStringStartsWith('bba_', $tokens['access_token']);
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));

        return $tokens;
    }

    /**
     * @param array<string, string> $params
     *
     * @return array<string, mixed>
     */
    private function tokenRequest(array $params): array
    {
        $this->client->request('POST', '/oauth/token', $params);

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    private function loginForm(string $name): void
    {
        $this->client->request('POST', '/admin/connexion', ['_username' => $name.'@test.bj', '_password' => self::PASSWORD, '_csrf_token' => 'csrf-token']);
        self::assertTrue($this->client->getResponse()->isRedirect());
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function mcp(string $token, string $method, array $params = []): array
    {
        $this->client->request('POST', '/mcp', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$token], content: (string) json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => $method] + ([] === $params ? [] : ['params' => $params])));

        return json_decode((string) $this->client->getResponse()->getContent(), true) ?? [];
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed> le résultat de l'outil, décodé
     */
    private function tool(string $token, string $name, array $arguments = [], bool $expectError = false): array
    {
        $response = $this->mcp($token, 'tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('result', $response, (string) json_encode($response));
        $result = json_decode($response['result']['content'][0]['text'], true);
        self::assertSame($expectError, $response['result']['isError'], $name.' : '.$response['result']['content'][0]['text']);

        return $result;
    }

    /** @return array<string, mixed> */
    private function getJson(string $path): array
    {
        $this->client->request('GET', $path);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }

    private function location(bool $withQuery = false, bool $absolute = false): string
    {
        $location = (string) $this->client->getResponse()->headers->get('Location');
        if ($absolute) {
            return $location;
        }
        $parts = parse_url($location);

        return ($parts['path'] ?? '').($withQuery && isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    private function assertRedirectsTo(string $path): void
    {
        self::assertTrue($this->client->getResponse()->isRedirect(), 'une redirection vers '.$path.' est attendue');
        self::assertSame($path, $this->location());
    }

    private function user(string $name): User
    {
        return $this->em()->getRepository(User::class)->findOneBy(['email' => $name.'@test.bj']);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
