<?php

namespace App\Tests;

use App\Entity\OnePage;
use App\Entity\Role;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * One-pages en HTML, CSS et JavaScript : gestion dans l'admin, affichage public,
 * logos à côté du menu. Base de test (suffixe « _test »), voir
 * CouncilMeetingTest pour la préparer.
 */
final class OnePageTest extends WebTestCase
{
    private const PASSWORD = 'Mot-de-passe-de-test-1';

    /** GIF animé : deux images de 1 × 1 px. */
    private const ANIMATED_GIF = 'R0lGODlhAQABAIAAAAAAAP///yH/C05FVFNDQVBFMi4wAwEAAAAh+QQACgAAACwAAAAAAQABAAACAkQBACH5BAAKAAAALAAAAAABAAEAAAICTAEAOw==';

    private KernelBrowser $client;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $connection = $this->em()->getConnection();
        self::assertMatchesRegularExpression('/_test(_[A-Za-z0-9]+)?$/', (string) $connection->getDatabase(), 'Les tests ne vident qu’une base de test.');

        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['one_page', 'user'] as $table) {
            $connection->executeStatement('DELETE FROM `'.$table.'`');
        }
        $connection->executeStatement("DELETE FROM app_role WHERE code = 'ROLE_PAGES_TEST'");
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');
        static::getContainer()->get('cache.app')->clear();

        $admin = (new User())->setEmail('admin@test.bj')->setDisplayName('Admin Test')->setRoles(['ROLE_ADMIN']);
        $admin->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($admin, self::PASSWORD));
        $this->em()->persist($admin);
        $this->em()->flush();
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        parent::tearDown();
    }

    public function testPublishedPageIsServedWithItsCode(): void
    {
        $this->page('Festival', html: '<h1>Le festival</h1><script>document.title = "ok";</script>', css: 'h1 { color: red; }');

        $this->client->request('GET', '/festival');
        self::assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        self::assertStringContainsString('<h1>Le festival</h1><script>document.title = "ok";</script>', (string) $response->getContent());
        self::assertStringContainsString('h1 { color: red; }', (string) $response->getContent());
        self::assertStringNotContainsString('script-src', (string) $response->headers->get('Content-Security-Policy'));
        self::assertSelectorNotExists('.bb-header');
    }

    public function testFullDocumentKeepsItsOwnHead(): void
    {
        $this->page('Complet', html: '<!DOCTYPE html><html lang="fr"><head><title>Mon titre</title></head><body><p>Contenu</p></body></html>', css: 'p { color: blue; }');

        $crawler = $this->client->request('GET', '/complet');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('title'));
        self::assertSame('Mon titre', $crawler->filter('title')->text());
        self::assertStringContainsString('p { color: blue; }', $crawler->filter('head style')->text());
        self::assertCount(1, $crawler->filter('head meta[name="turbo-visit-control"][content="reload"]'));
    }

    /** Turbo ne doit jamais recevoir le contenu : il l'insérerait dans la page courante, avec les styles du site. */
    public function testTurboIsToldToReloadInstead(): void
    {
        $this->page('Festival', html: '<h1>Le festival</h1>');

        $this->client->request('GET', '/festival', server: ['HTTP_SEC_FETCH_DEST' => 'empty']);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('meta[name="turbo-visit-control"][content="reload"]');
        self::assertStringNotContainsString('Le festival', (string) $this->client->getResponse()->getContent());
    }

    public function testDraftIsVisibleToStaffOnly(): void
    {
        $this->page('Brouillon', published: false);

        $this->client->request('GET', '/brouillon');
        self::assertResponseStatusCodeSame(404);

        $this->asAdmin();
        $this->client->request('GET', '/admin/onepages');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/brouillon');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');
    }

    public function testHeaderShowsPublishedLogosInOrder(): void
    {
        $this->page('Deuxième', slot: 2, logo: '/uploads/images/b.gif');
        $this->page('Première', slot: 1, logo: '/uploads/images/a.webp');
        $this->page('Cachée', slot: 1, logo: '/uploads/images/c.webp', published: false);
        $this->page('Hors menu', logo: '/uploads/images/d.webp');

        $crawler = $this->client->request('GET', '/videos');
        self::assertResponseIsSuccessful();
        self::assertSame(['Première', 'Deuxième'], $crawler->filter('.bb-header-logo')->extract(['title']));
        self::assertSame('/uploads/images/b.webp', $crawler->filter('.bb-header-logo source')->attr('srcset'), 'image fixe du GIF');
        self::assertCount(2, $crawler->filter('.bb-drawer-link[data-turbo="false"]'));
    }

    public function testAdminCreatesAPageWithAnAnimatedLogo(): void
    {
        $this->asAdmin();
        $this->page('Ancienne', slot: 1, logo: '/uploads/images/ancien.webp');

        $crawler = $this->client->request('GET', '/admin/onepages/new');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form.bo-wizard')->form([
            'one_page_admin[title]' => 'Été à Cotonou',
            'one_page_admin[html]' => '<h1>Été</h1>',
            'one_page_admin[logoEffect]' => 'none',
            'one_page_admin[headerSlot]' => '1',
        ]);
        $form['one_page_admin[published]']->tick();
        $form['one_page_admin[logoFile]']->upload($this->gif());
        $this->client->submit($form);
        self::assertResponseRedirects();

        $this->em()->clear();
        $repository = $this->em()->getRepository(OnePage::class);
        $page = $repository->findOneBy(['slug' => 'ete-a-cotonou']);
        self::assertNotNull($page);
        self::assertNull($repository->findOneBy(['slug' => 'ancienne'])->getHeaderSlot(), 'la place n’a qu’un logo');

        $public = static::getContainer()->getParameter('kernel.project_dir').'/public';
        $files = [$public.$page->getLogo(), $public.$page->getLogoStill()];
        array_push($this->tempFiles, ...$files);
        self::assertStringEndsWith('.gif', (string) $page->getLogo());
        self::assertSame(base64_decode(self::ANIMATED_GIF), file_get_contents($files[0]), 'GIF gardé tel quel, donc animé');
        self::assertSame('image/webp', mime_content_type($files[1]));

        // Suppression : la page et les deux fichiers du logo.
        $crawler = $this->client->request('GET', '/admin/onepages');
        $this->client->submit($crawler->filter('form[action="/admin/onepages/'.$page->getId().'/delete"]')->form());
        self::assertResponseRedirects('/admin/onepages');
        self::assertFileDoesNotExist($files[0]);
        self::assertFileDoesNotExist($files[1]);
    }

    /** Le JavaScript d'une one-page agit avec la session de qui l'ouvre : gérer les pages ne suffit pas. */
    public function testManagingPagesDoesNotGiveAccessToOnePages(): void
    {
        $role = (new Role())->setCode('ROLE_PAGES_TEST')->setLabel('Pages')->setPermissions(['pages.manage']);
        $editor = (new User())->setEmail('pages@test.bj')->setDisplayName('Pages')->setRoles(['ROLE_PAGES_TEST']);
        $editor->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($editor, self::PASSWORD));
        $this->em()->persist($role);
        $this->em()->persist($editor);
        $this->em()->flush();
        $this->page('Brouillon', published: false);

        $this->client->setServerParameters(['PHP_AUTH_USER' => 'pages@test.bj', 'PHP_AUTH_PW' => self::PASSWORD]);
        $this->client->request('GET', '/admin/pages');
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/admin/onepages');
        self::assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/brouillon');
        self::assertResponseStatusCodeSame(404);
    }

    public function testSvgLogoIsStoredWithoutItsScripts(): void
    {
        $this->asAdmin();
        $page = $this->page('Logo SVG');
        $url = '/admin/onepages/'.$page->getId().'/edit';
        $svg = <<<'SVG'
            <!-- export --><svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="40" height="40" onload="alert(1)">
              <style>@keyframes t { to { transform: rotate(1turn) } } circle { animation: t 2s infinite }</style>
              <script>alert(2)</script>
              <x:script xmlns:x="http://www.w3.org/1999/xhtml">alert(3)</x:script>
              <foreignObject><p>alert(4)</p></foreignObject>
              <a xlink:href="javascript:alert(5)"><set attributeName="xlink:href" to="javascript:alert(6)"/><circle cx="20" cy="20" r="9"/></a>
              <use xlink:href="#rond"/>
            </svg>
            SVG;

        $this->submitLogo($url, $svg);
        self::assertResponseRedirects();
        $this->em()->clear();
        $logo = (string) $this->em()->find(OnePage::class, $page->getId())->getLogo();
        self::assertStringEndsWith('.svg', $logo);
        $this->tempFiles[] = $path = static::getContainer()->getParameter('kernel.project_dir').'/public'.$logo;
        $stored = (string) file_get_contents($path);
        self::assertStringNotContainsString('alert', $stored);
        self::assertStringNotContainsString('javascript', $stored);
        self::assertStringContainsString('@keyframes', $stored, 'animation gardée');
        self::assertStringContainsString('xlink:href="#rond"', $stored);
        self::assertStringContainsString('viewBox="0 0 40 40"', $stored);

        $this->submitLogo($url, '<p>Pas un SVG</p>');
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form.bo-wizard', 'SVG est illisible');
        self::assertFileExists($path, 'le logo en place est gardé');
    }

    public function testDraftDoesNotTakeThePlaceOfALiveLogo(): void
    {
        $this->asAdmin();
        $this->page('En ligne', slot: 1, logo: '/uploads/images/a.webp');
        $draft = $this->page('Suivante', logo: '/uploads/images/b.webp', published: false);

        $crawler = $this->client->request('GET', '/admin/onepages/'.$draft->getId().'/edit');
        $this->client->submit($crawler->filter('form.bo-wizard')->form(['one_page_admin[headerSlot]' => '1']));
        self::assertResponseRedirects();

        $crawler = $this->client->request('GET', '/videos');
        self::assertSame(['En ligne'], $crawler->filter('.bb-header-logo')->extract(['title']));
    }

    public function testLogoIsRequiredNextToTheMenuAndSlugMustBeFree(): void
    {
        $this->asAdmin();
        $this->page('Prise');
        $page = $this->page('Sans logo');
        $url = '/admin/onepages/'.$page->getId().'/edit';

        $crawler = $this->client->request('GET', $url);
        $this->client->submit($crawler->filter('form.bo-wizard')->form(['one_page_admin[headerSlot]' => '2']));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form.bo-wizard', 'Ajoutez un logo');

        $crawler = $this->client->request('GET', $url);
        $this->client->submit($crawler->filter('form.bo-wizard')->form(['one_page_admin[slug]' => 'prise']));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form.bo-wizard', 'déjà utilisée');
    }

    /** Une one-page est à la racine : elle ne masque ni une page du site, ni l'admin, ni un dossier. */
    public function testAddressesOfTheSiteAreRefused(): void
    {
        $this->asAdmin();
        $url = '/admin/onepages/'.$this->page('Libre')->getId().'/edit';
        foreach (['videos', 'contact', 'api', 'uploads', 'administration'] as $slug) {
            $form = $this->client->request('GET', $url)->filter('form.bo-wizard')->form(['one_page_admin[slug]' => $slug]);
            $this->client->submit($form);
            self::assertResponseStatusCodeSame(422, $slug);
        }
        $form = $this->client->request('GET', $url)->filter('form.bo-wizard')->form(['one_page_admin[slug]' => 'vodundays-test']);
        $this->client->submit($form);
        self::assertResponseRedirects();
        $this->client->request('GET', '/vodundays-test');
        self::assertResponseIsSuccessful();
    }

    public function testOldAddressesRedirect(): void
    {
        $this->client->request('GET', '/i/partenaires-vodun-days-2027?utm_source=whatsapp');
        self::assertResponseRedirects('/vodundays?utm_source=whatsapp', 301);
        $this->client->request('GET', '/i/festival');
        self::assertResponseRedirects('/festival', 301);
        $this->client->request('POST', '/i/partenaires-vodun-days-2027/formulaire');
        self::assertResponseRedirects('/vodundays/formulaire', 308);
        $this->client->request('GET', '/partenariat-vodundays');
        self::assertResponseRedirects('/vodundays', 301);
        $this->client->request('POST', '/partenariat-vodundays/formulaire');
        self::assertResponseRedirects('/vodundays/formulaire', 308);
        $this->client->request('GET', '/page-inconnue');
        self::assertResponseStatusCodeSame(404);
    }

    private function page(string $title, string $html = '<p>Contenu</p>', ?string $css = null, ?int $slot = null, ?string $logo = null, bool $published = true): OnePage
    {
        $slug = strtr(mb_strtolower($title), ['é' => 'e', 'è' => 'e', ' ' => '-']);
        $page = (new OnePage())
            ->setTitle($title)
            ->setSlug($slug)
            ->setHtml($html)
            ->setCss($css)
            ->setHeaderSlot($slot)
            ->setLogo($logo)
            ->setPublished($published);
        $this->em()->persist($page);
        $this->em()->flush();

        return $page;
    }

    private function submitLogo(string $url, string $svg): void
    {
        $this->tempFiles[] = $path = sys_get_temp_dir().\DIRECTORY_SEPARATOR.'onepage-'.bin2hex(random_bytes(4)).'.svg';
        file_put_contents($path, $svg);
        $form = $this->client->request('GET', $url)->filter('form.bo-wizard')->form();
        $form['one_page_admin[logoFile]']->upload($path);
        $this->client->submit($form);
    }

    private function gif(): string
    {
        $path = sys_get_temp_dir().\DIRECTORY_SEPARATOR.'onepage-'.bin2hex(random_bytes(4)).'.gif';
        file_put_contents($path, base64_decode(self::ANIMATED_GIF));

        return $this->tempFiles[] = $path;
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
