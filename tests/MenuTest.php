<?php

namespace App\Tests;

use App\Entity\Category;
use App\Entity\Enum\MenuIcon;
use App\Entity\MenuItem;
use App\Entity\OnePage;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Menu principal géré dans l'admin : affichage, sous-menus, logos. Base de
 * test (suffixe « _test »), voir CouncilMeetingTest pour la préparer. Le menu
 * de départ, posé par la migration, est rétabli après chaque test : d'autres
 * tests s'appuient dessus.
 */
final class MenuTest extends WebTestCase
{
    private const PASSWORD = 'Mot-de-passe-de-test-1';
    private const SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10"/></svg>';

    private KernelBrowser $client;

    /** @var list<array<string, mixed>> */
    private array $savedMenu = [];

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $connection = $this->em()->getConnection();
        self::assertMatchesRegularExpression('/_test(_[A-Za-z0-9]+)?$/', (string) $connection->getDatabase(), 'Les tests ne vident qu’une base de test.');

        $this->savedMenu = $connection->fetchAllAssociative('SELECT * FROM menu_item ORDER BY parent_id IS NOT NULL, id');
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['menu_item', 'one_page', 'user'] as $table) {
            $connection->executeStatement('DELETE FROM `'.$table.'`');
        }
        $connection->executeStatement("DELETE FROM category WHERE slug LIKE 'menu-%'");
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');

        $admin = (new User())->setEmail('admin@test.bj')->setDisplayName('Admin Test')->setRoles(['ROLE_ADMIN']);
        $admin->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($admin, self::PASSWORD));
        $this->em()->persist($admin);
        $this->em()->flush();
    }

    protected function tearDown(): void
    {
        $connection = $this->em()->getConnection();
        $connection->executeStatement('DELETE FROM menu_item');
        $connection->executeStatement("DELETE FROM category WHERE slug LIKE 'menu-%'");
        foreach ($this->savedMenu as $row) {
            $connection->insert('menu_item', $row);
        }
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        parent::tearDown();
    }

    public function testMenuFollowsTheAdminWithSubmenus(): void
    {
        $this->item('Documents', 'app_document_library', position: 1);
        $videos = $this->item('Vidéos', 'app_videos', position: 0);
        $this->item('Récap', 'app_recap_index', parent: $videos);
        $this->item('Masquée', 'app_contact')->setEnabled(false);
        $this->em()->flush();

        $crawler = $this->client->request('GET', '/recaps');
        self::assertResponseIsSuccessful();
        self::assertSame(['/videos', '/documentheque'], $crawler->filter('.bb-nav > a, .bb-nav > div > a')->extract(['href']));
        self::assertSame('/recaps', $crawler->filter('.bb-nav-sub-link[aria-current="page"]')->attr('href'));
        self::assertCount(1, $crawler->filter('.bb-nav-item.is-active > a[href="/videos"]:not([aria-current])'), 'le parent est allumé, sans être la page en cours');
        self::assertCount(1, $crawler->filter('.bb-drawer-sub:not([hidden]) a[href="/recaps"]'));
    }

    /** Une destination supprimée ou dépubliée ne laisse pas de lien mort. */
    public function testMissingOrUnpublishedTargetsAreHidden(): void
    {
        $draft = (new OnePage())->setTitle('Brouillon')->setSlug('brouillon')->setHtml('<p>x</p>');
        $this->em()->persist($draft);
        $this->em()->flush();
        $this->item('Brouillon', 'onepage:'.$draft->getId());
        $this->item('Rubrique supprimée', 'category:999999');
        $this->item('Titre seul', null);
        $title = $this->item('Plus', null);
        $this->item('Contact', 'app_contact', parent: $title);

        $crawler = $this->client->request('GET', '/videos');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('.bb-nav > a'));
        self::assertCount(1, $crawler->filter('.bb-nav-item'));
        self::assertStringContainsString('Plus', $crawler->filter('.bb-nav-item > button')->text());
    }

    public function testCategoryEntryIsActiveOnItsSubcategories(): void
    {
        $parent = (new Category())->setName('Menu')->setSlug('menu-parent')->setColor('#0B6E4F');
        $child = (new Category())->setName('Menu enfant')->setSlug('menu-enfant')->setColor('#0B6E4F')->setParent($parent);
        $this->em()->persist($parent);
        $this->em()->persist($child);
        $this->em()->flush();
        $this->item('Ma rubrique', 'category:'.$parent->getId());

        $crawler = $this->client->request('GET', '/rubrique/menu-enfant');
        self::assertResponseIsSuccessful();
        self::assertSame('/rubrique/menu-parent', $crawler->filter('.bb-nav .is-active')->attr('href'));
        self::assertCount(0, $crawler->filter('.bb-drawer-label ~ a[href="/rubrique/menu-parent"]'), 'pas répétée dans les rubriques');
    }

    public function testLogoReplacesTheText(): void
    {
        $this->asAdmin();
        $parent = $this->item('Annonces', 'app_announcement_index');

        $form = $this->client->request('GET', '/admin/menu/new?parent='.$parent->getId())->filter('form.bo-wizard')->form([
            'menu_item_admin[label]' => 'Focus emploi',
            'menu_item_admin[target]' => 'app_focus_emploi',
        ]);
        $form['menu_item_admin[showLabel]']->untick();
        $form['menu_item_admin[imageFile]']->upload($this->svg());
        $form['menu_item_admin[imageDarkFile]']->upload($this->svg());
        $this->client->submit($form);
        self::assertResponseRedirects('/admin/menu');

        $this->em()->clear();
        $item = $this->em()->getRepository(MenuItem::class)->findOneBy(['target' => 'app_focus_emploi']);
        self::assertSame($parent->getId(), $item?->getParent()?->getId());
        $public = static::getContainer()->getParameter('kernel.project_dir').'/public';
        array_push($this->tempFiles, $public.$item->getImage(), $public.$item->getImageDark());

        $crawler = $this->client->request('GET', '/videos');
        $link = $crawler->filter('.bb-nav-sub-link');
        self::assertSame('', trim($link->text()));
        self::assertSame(['Focus emploi', 'Focus emploi'], $link->filter('img')->extract(['alt']));
        self::assertSame($item->getImage(), $link->filter('.bb-menu-img--light')->attr('src'));

        // Suppression du parent : le sous-menu et ses fichiers partent avec lui.
        $crawler = $this->client->request('GET', '/admin/menu');
        $this->client->submit($crawler->filter('form[action="/admin/menu/'.$parent->getId().'/delete"]')->form());
        self::assertSame(0, $this->em()->getRepository(MenuItem::class)->count());
        self::assertFileDoesNotExist($public.$item->getImage());
    }

    public function testIconKeepsAnAccessibleName(): void
    {
        $this->item('Accueil', 'app_home')->setIcon(MenuIcon::Home)->setShowLabel(false);
        $this->em()->flush();

        $link = $this->client->request('GET', '/videos')->filter('.bb-nav-link');
        self::assertCount(1, $link->filter('svg.bb-menu-icon'));
        self::assertSame('Accueil', $link->filter('.bb-sr-only')->text());
    }

    public function testAdminOrdersAndValidates(): void
    {
        $this->asAdmin();
        $first = $this->item('Un', 'app_videos', position: 0);
        $second = $this->item('Deux', 'app_contact', position: 0);
        $this->item('Enfant', 'app_about', parent: $first);

        $crawler = $this->client->request('GET', '/admin/menu');
        $this->client->submit($crawler->filter('form[action="/admin/menu/'.$second->getId().'/move/up"]')->form());
        $crawler = $this->client->request('GET', '/videos');
        self::assertSame(['/contact', '/videos'], $crawler->filter('.bb-nav > a, .bb-nav > div > a')->extract(['href']));

        // Deux niveaux au plus : une entrée qui a un sous-menu ne peut pas en rejoindre un autre.
        $crawler = $this->client->request('GET', '/admin/menu/'.$first->getId().'/edit');
        self::assertCount(0, $crawler->filter('[name="menu_item_admin[parent]"]'));

        foreach (['javascript:alert(1)', '//ailleurs.test', ''] as $url) {
            $crawler = $this->client->request('GET', '/admin/menu/new');
            $this->client->submit($crawler->filter('form.bo-wizard')->form([
                'menu_item_admin[label]' => 'Lien',
                'menu_item_admin[target]' => 'url',
                'menu_item_admin[url]' => $url,
            ]));
            self::assertResponseStatusCodeSame(422, $url);
        }
    }

    private function item(string $label, ?string $target, int $position = 5, ?MenuItem $parent = null): MenuItem
    {
        $item = (new MenuItem())->setLabel($label)->setTarget($target)->setPosition($position)
            ->setParent(null === $parent ? null : $this->em()->getReference(MenuItem::class, $parent->getId()));
        $this->em()->persist($item);
        $this->em()->flush();

        return $item;
    }

    private function svg(): string
    {
        $path = sys_get_temp_dir().\DIRECTORY_SEPARATOR.'menu-'.bin2hex(random_bytes(4)).'.svg';
        file_put_contents($path, self::SVG);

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
