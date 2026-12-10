<?php

namespace App\Tests;

use App\Entity\Author;
use App\Entity\Carousel;
use App\Entity\CarouselSlide;
use App\Entity\Category;
use App\Entity\Enum\ArticleStatus;
use App\Entity\Enum\HomeSectionType;
use App\Entity\HomeSection;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Carrousels (séries d'images façon Instagram), de bout en bout, sur la base
 * de test (suffixe « _test »). Préparer une fois :
 *   php bin/console doctrine:database:create --env=test --if-not-exists
 *   php bin/console doctrine:migrations:migrate --env=test -n
 */
final class CarouselTest extends WebTestCase
{
    private const PASSWORD = 'Mot-de-passe-de-test-1';
    private const UPLOADS = __DIR__.'/../public';

    private KernelBrowser $client;

    /** @var list<string> fichiers créés pendant le test, à supprimer */
    private array $files = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $connection = $this->em()->getConnection();
        self::assertMatchesRegularExpression('/_test(_[A-Za-z0-9]+)?$/', (string) $connection->getDatabase(), 'Les tests ne vident qu’une base de test.');

        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['carousel_slide', 'carousel', 'council_appointment', 'council_meeting', 'article_document', 'document', 'article', 'recap', 'home_section', 'author', 'user', 'category'] as $table) {
            $connection->executeStatement('DELETE FROM `'.$table.'`');
        }
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');
        static::getContainer()->get('cache.app')->clear();

        $this->em()->persist((new Category())->setName('Société')->setSlug('societe')->setColor('#0B6E4F'));
        $this->em()->persist((new Author())->setFirstName('Awa')->setLastName('Test')->setEmail('awa@test.bj'));
        $admin = (new User())->setEmail('admin@test.bj')->setDisplayName('Admin Test')->setRoles(['ROLE_ADMIN']);
        $admin->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($admin, self::PASSWORD));
        $this->em()->persist($admin);

        foreach ([HomeSectionType::LatestNews, HomeSectionType::Carousel] as $position => $type) {
            $this->em()->persist((new HomeSection())->setType($type)->setPosition($position)->setEnabled(true));
        }
        $this->em()->flush();
    }

    protected function tearDown(): void
    {
        foreach ($this->em()->getRepository(CarouselSlide::class)->findAll() as $slide) {
            $this->files[] = $this->pathOf((string) $slide->getImage());
        }
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public function testAdminCreatesCarouselAndItShowsEverywhere(): void
    {
        $this->asAdmin();

        $crawler = $this->client->request('GET', '/admin/carrousels/new');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('input[type="file"][multiple][name="carousel_admin[newImages][]"]'), 'envoi de plusieurs images à la fois');

        $this->submit($crawler, [
            'carousel_admin[title]' => 'Les chiffres de la semaine',
            'carousel_admin[format]' => 'square',
            'carousel_admin[content]' => '<p>Trois chiffres à retenir.</p>',
            'carousel_admin[status]' => 'published',
        ], [$this->png('un'), $this->png('deux'), $this->png('trois')]);

        self::assertResponseRedirects('/admin/carrousels');
        $carousel = $this->carousel();
        self::assertSame('les-chiffres-de-la-semaine', $carousel->getSlug());
        self::assertTrue($carousel->isPublished());
        self::assertNotNull($carousel->getPublishedAt());
        self::assertSame('square', $carousel->getFormat()->value);
        self::assertCount(3, $carousel->getSlides());
        self::assertSame([0, 1, 2], array_map(static fn (CarouselSlide $s) => $s->getSortOrder(), $carousel->getSlides()->toArray()), 'rangs 0, 1, 2 dans l’ordre du choix');
        foreach ($carousel->getImageUrls() as $url) {
            self::assertStringEndsWith('.webp', $url);
            self::assertFileExists($this->pathOf($url));
        }
        self::assertSame('Trois chiffres à retenir.', $carousel->getMetaDescription(), 'meta générée depuis la légende');

        // Liste d'administration.
        $this->client->request('GET', '/admin/carrousels');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.bo-table', 'Les chiffres de la semaine');

        // Visiteur : accueil, liste, page et plan du site.
        $this->client->setServerParameters([]);
        $html = $this->get('/');
        self::assertStringContainsString('id="carrousels"', $html);
        self::assertStringContainsString('/carrousel/les-chiffres-de-la-semaine', $html);

        $html = $this->get('/carrousels');
        self::assertStringContainsString('/carrousel/les-chiffres-de-la-semaine', $html);

        $html = $this->get('/carrousel/les-chiffres-de-la-semaine');
        self::assertSame(3, substr_count($html, 'class="bb-carousel-slide"'));
        self::assertSame(3, substr_count($html, 'data-carousel-viewer-target="dot"'));
        self::assertStringContainsString('--bb-carousel-ratio:1 / 1', $html);
        self::assertStringContainsString('Trois chiffres à retenir.', $html);
        self::assertStringNotContainsString('noindex', $html);
        self::assertStringContainsString('"@type":"ImageGallery"', str_replace(['\\/', ' '], ['/', ''], $html));

        $sitemap = $this->get('/sitemap.xml');
        self::assertStringContainsString('/carrousel/les-chiffres-de-la-semaine', $sitemap);
        self::assertStringContainsString('/carrousels', $sitemap);
    }

    public function testCarouselNeedsAtLeastTwoImages(): void
    {
        $this->asAdmin();
        $crawler = $this->client->request('GET', '/admin/carrousels/new');

        $this->submit($crawler, ['carousel_admin[title]' => 'Trop court'], [$this->png('seule')]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'au moins 2 images');
        self::assertSame(0, $this->em()->getRepository(Carousel::class)->count([]), 'rien n’est enregistré');
        self::assertSame(0, $this->em()->getRepository(CarouselSlide::class)->count([]));
    }

    public function testCarouselCannotExceedTwentyImages(): void
    {
        $this->asAdmin();
        $crawler = $this->client->request('GET', '/admin/carrousels/new');

        $this->submit($crawler, ['carousel_admin[title]' => 'Trop long'], array_map(fn (int $i) => $this->png('n'.$i), range(1, 21)));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'ne peut pas dépasser 20 images');
        self::assertSame(0, $this->em()->getRepository(Carousel::class)->count([]));
    }

    public function testDraftIsOnlyVisibleToEditorsAndNeverListed(): void
    {
        $carousel = $this->persistCarousel('Brouillon secret', ArticleStatus::Draft);

        $this->client->request('GET', '/carrousel/'.$carousel->getSlug());
        self::assertResponseStatusCodeSame(404);
        self::assertStringNotContainsString('brouillon-secret', $this->get('/carrousels'));
        self::assertStringNotContainsString('brouillon-secret', $this->get('/sitemap.xml'));
        self::assertStringNotContainsString('id="carrousels"', $this->get('/'));

        $this->asAdmin();
        $html = $this->get('/carrousel/'.$carousel->getSlug());
        self::assertStringContainsString('noindex', $html);
        self::assertStringContainsString('n\'est pas encore public', $html);
    }

    public function testCarouselWithoutImagesStaysHidden(): void
    {
        $carousel = (new Carousel())->setTitle('Vide')->setSlug('vide')->setStatus(ArticleStatus::Published)->setPublishedAt(new \DateTimeImmutable('-1 hour'));
        $this->em()->persist($carousel);
        $this->em()->flush();

        $this->client->request('GET', '/carrousel/vide');
        self::assertResponseStatusCodeSame(404);
        self::assertStringNotContainsString('/carrousel/vide', $this->get('/carrousels'));
    }

    public function testEditReordersRemovesAndAddsImages(): void
    {
        $carousel = $this->persistCarousel('À modifier', ArticleStatus::Published, 3);
        $slides = $carousel->getSlides()->toArray();
        [$first, $second, $third] = $slides;
        $removedPath = $this->pathOf((string) $second->getImage());
        self::assertFileExists($removedPath);

        $this->asAdmin();
        $crawler = $this->client->request('GET', '/admin/carrousels/'.$carousel->getId().'/edit');
        self::assertResponseIsSuccessful();
        self::assertCount(3, $crawler->filter('[data-collection-row]'));
        self::assertCount(3, $crawler->filter('input[data-collection-position]'));

        $form = $crawler->selectButton('Enregistrer')->form();
        $values = $form->getPhpValues();
        // Le 2e retiré ; le 3e passe devant le 1er ; une description ajoutée au 1er.
        unset($values['carousel_admin']['slides'][1]);
        $values['carousel_admin']['slides'][0]['sortOrder'] = 1;
        $values['carousel_admin']['slides'][0]['alt'] = 'Première image';
        $values['carousel_admin']['slides'][2]['sortOrder'] = 0;
        $this->client->request($form->getMethod(), $form->getUri(), $values, ['carousel_admin' => ['newImages' => [$this->png('ajout')]]]);

        self::assertResponseRedirects('/admin/carrousels');
        $this->em()->clear();
        $carousel = $this->em()->find(Carousel::class, $carousel->getId());
        $slides = $carousel->getSlides()->toArray();
        self::assertCount(3, $slides, '3 images : 2 gardées + 1 ajoutée');
        self::assertSame($third->getId(), $slides[0]->getId(), 'la 3e image est maintenant la première');
        self::assertSame($first->getId(), $slides[1]->getId());
        self::assertSame('Première image', $slides[1]->getAlt());
        self::assertNotContains($second->getId(), array_map(static fn (CarouselSlide $s) => $s->getId(), $slides));
        self::assertSame([0, 1, 2], array_map(static fn (CarouselSlide $s) => $s->getSortOrder(), $slides));
        self::assertFileDoesNotExist($removedPath, 'le fichier de l’image retirée est supprimé');
        self::assertFileExists($this->pathOf((string) $slides[2]->getImage()), 'la nouvelle image arrive en dernier');
    }

    public function testDeleteRemovesCarouselAndItsFiles(): void
    {
        $carousel = $this->persistCarousel('À supprimer', ArticleStatus::Published, 2);
        $paths = array_map($this->pathOf(...), $carousel->getImageUrls());
        self::assertCount(2, $paths);

        $this->asAdmin();
        $crawler = $this->client->request('GET', '/admin/carrousels');
        $this->client->submit($crawler->filter('form[action$="/delete"]')->selectButton('Supprimer')->form());

        self::assertResponseRedirects('/admin/carrousels');
        self::assertSame(0, $this->em()->getRepository(Carousel::class)->count([]));
        self::assertSame(0, $this->em()->getRepository(CarouselSlide::class)->count([]), 'les images partent avec le carrousel');
        foreach ($paths as $path) {
            self::assertFileDoesNotExist($path);
        }
    }

    public function testAdminIsClosedToVisitors(): void
    {
        $this->client->request('GET', '/admin/carrousels');
        self::assertResponseRedirects();
        self::assertStringContainsString('connexion', (string) $this->client->getResponse()->headers->get('Location'));
    }

    /**
     * @param array<string, string> $values
     * @param list<UploadedFile>    $images
     */
    private function submit(Crawler $crawler, array $values, array $images): void
    {
        $form = $crawler->selectButton('Enregistrer')->form($values);
        $this->client->request($form->getMethod(), $form->getUri(), $form->getPhpValues(), ['carousel_admin' => ['newImages' => $images]]);
    }

    private function get(string $url): string
    {
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        return (string) $this->client->getResponse()->getContent();
    }

    private function carousel(): Carousel
    {
        $this->em()->clear();
        $carousel = $this->em()->getRepository(Carousel::class)->findOneBy([]);
        self::assertNotNull($carousel);

        return $carousel;
    }

    /** Un carrousel avec de vraies images sur le disque (supprimées au tearDown). */
    private function persistCarousel(string $title, ArticleStatus $status, int $images = 2): Carousel
    {
        $carousel = (new Carousel())
            ->setTitle($title)->setSlug(strtolower(str_replace(' ', '-', $title)))->setStatus($status)
            ->setPublishedAt(ArticleStatus::Published === $status ? new \DateTimeImmutable('-1 hour') : null);
        foreach (range(0, $images - 1) as $rank) {
            $name = 'carousel-test-'.bin2hex(random_bytes(6)).'.webp';
            $image = imagecreatetruecolor(20, 25);
            imagewebp($image, self::UPLOADS.'/uploads/images/'.$name);
            $carousel->addSlide((new CarouselSlide())->setImage('/uploads/images/'.$name)->setSortOrder($rank));
        }
        $this->em()->persist($carousel);
        $this->em()->flush();

        return $carousel;
    }

    private function pathOf(string $url): string
    {
        return self::UPLOADS.$url;
    }

    private function asAdmin(): void
    {
        $this->client->setServerParameters(['PHP_AUTH_USER' => 'admin@test.bj', 'PHP_AUTH_PW' => self::PASSWORD]);
    }

    private function png(string $name): UploadedFile
    {
        $path = sys_get_temp_dir().'/carrousel-'.$name.'-'.bin2hex(random_bytes(4)).'.png';
        $image = imagecreatetruecolor(40, 50);
        imagepng($image, $path);
        $this->files[] = $path;

        return new UploadedFile($path, $name.'.png', 'image/png', null, true);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
