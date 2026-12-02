<?php

namespace App\Tests;

use App\Entity\Article;
use App\Entity\Author;
use App\Entity\Category;
use App\Entity\CouncilMeeting;
use App\Entity\Enum\ArticleStatus;
use App\Entity\Enum\HomeSectionType;
use App\Entity\HomeSection;
use App\Entity\Recap;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Conseil des ministres, de bout en bout, sur la base de test (suffixe
 * « _test »). Préparer une fois :
 *   php bin/console doctrine:database:create --env=test --if-not-exists
 *   php bin/console doctrine:migrations:migrate --env=test -n
 */
final class CouncilMeetingTest extends WebTestCase
{
    private const PASSWORD = 'Mot-de-passe-de-test-1';

    private KernelBrowser $client;

    /** @var list<string> fichiers téléversés pendant le test, à supprimer */
    private array $files = [];

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $connection = $this->em()->getConnection();
        self::assertMatchesRegularExpression('/_test(_[A-Za-z0-9]+)?$/', (string) $connection->getDatabase(), 'Les tests ne vident qu’une base de test.');

        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        foreach (['council_appointment', 'council_meeting', 'article_document', 'document', 'article', 'recap', 'home_section', 'author', 'user', 'category'] as $table) {
            $connection->executeStatement('DELETE FROM `'.$table.'`');
        }
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');
        static::getContainer()->get('cache.app')->clear();

        $category = (new Category())->setName('Société')->setSlug('societe')->setColor('#0B6E4F');
        $this->em()->persist($category);
        $author = (new Author())->setFirstName('Awa')->setLastName('Test')->setEmail('awa@test.bj');
        $this->em()->persist($author);
        $admin = (new User())->setEmail('admin@test.bj')->setDisplayName('Admin Test')->setRoles(['ROLE_ADMIN']);
        $admin->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($admin, self::PASSWORD));
        $this->em()->persist($admin);

        foreach ([HomeSectionType::LatestNews, HomeSectionType::Recap] as $position => $type) {
            $this->em()->persist((new HomeSection())->setType($type)->setPosition($position)->setEnabled(true));
        }

        $recap = (new Recap())->setTitle('Récap du jour')->setContent('Texte')->setVideoUrl('https://www.youtube.com/watch?v=dQw4w9WgXcQ')->setSlug('recap-du-jour')->setStatus(ArticleStatus::Published)->setPublishedAt(new \DateTimeImmutable('-1 hour'));
        $this->em()->persist($recap);
        $this->em()->flush();

        // Un article publié alimente le bandeau « En continu ».
        $this->persistArticle('Article du bandeau', ArticleStatus::Published, null);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    public function testAdminCreatesCouncilWithBothDocumentsAndItShowsOnHome(): void
    {
        $this->asAdmin();

        $crawler = $this->client->request('GET', '/admin/conseils-des-ministres/new');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-controller="council-date"] input[type="date"]'), 'aperçu de la date en toutes lettres');
        self::assertCount(1, $crawler->filter('input[name="council_meeting_admin[showSummary]"]'));
        self::assertCount(1, $crawler->filter('textarea[data-rich-text-collapsible-value="true"]'), 'présentation rétractée dans l’éditeur');

        $form = $crawler->selectButton('Enregistrer')->form([
            'council_meeting_admin[meetingDate]' => '2026-12-02',
            'council_meeting_admin[summary]' => 'Les ministres ont adopté trois décrets.',
            'council_meeting_admin[status]' => 'published',
        ]);
        $form['council_meeting_admin[decisionsFile]']->upload($this->pdf());
        $form['council_meeting_admin[reportFile]']->upload($this->pdf());
        $this->client->submit($form);

        self::assertResponseRedirects('/admin/conseils-des-ministres', null, 'après enregistrement : retour à la liste');
        $council = $this->council();
        self::assertSame('Conseil des ministres du mercredi 2 décembre 2026', $council->getTitle(), 'titre généré depuis la date');
        self::assertSame('conseil-des-ministres-du-mercredi-2-decembre-2026', $council->getSlug());
        self::assertTrue($council->isPublished());
        self::assertNotNull($council->getPublishedAt());
        self::assertNotNull($council->getDecisions(), 'les grandes décisions sont enregistrées dans la documenthèque');
        self::assertNotNull($council->getReport(), 'le compte rendu est enregistré dans la documenthèque');
        self::assertNotSame($council->getDecisions()->getSlug(), $council->getReport()->getSlug());
        $this->files[] = \dirname(__DIR__).'/public'.$council->getDecisions()->getFilePath();
        $this->files[] = \dirname(__DIR__).'/public'.$council->getReport()->getFilePath();

        // Publié à l'instant : juste après le bandeau, avant « Récap », et pas deux fois.
        $html = $this->home();
        self::assertSame(1, substr_count($html, 'id="conseil-des-ministres"'));
        self::assertStringContainsString('bb-council--fresh', $html);
        self::assertStringContainsString('/documents/'.$council->getReport()->getSlug(), $html);
        self::assertStringContainsString('/documents/'.$council->getDecisions()->getSlug(), $html);
        self::assertStringContainsString('Les grandes décisions', $html);
        self::assertStringContainsString('Le compte rendu', $html);
        self::assertStringContainsString('Voir plus', $html);
        self::assertSame('', trim(strip_tags($this->between($html, '</section>', 'id="conseil-des-ministres"', strpos($html, 'bb-ticker')))), 'juste après le bandeau « En continu »');
    }

    public function testCouncilMovesAboveRecapAfterOneWeek(): void
    {
        $id = $this->persistCouncil('-8 days')->getId();

        $html = $this->home();
        self::assertSame(1, substr_count($html, 'id="conseil-des-ministres"'));
        self::assertStringNotContainsString('bb-council--fresh', $html);
        $councilPos = strpos($html, 'id="conseil-des-ministres"');
        $recapPos = strpos($html, 'id="recap"');
        self::assertNotFalse($recapPos);
        self::assertLessThan($recapPos, $councilPos, 'au-dessus de la section Récap');
        self::assertGreaterThan(strpos($html, 'bb-ticker'), $councilPos);

        // Frais : juste après le bandeau « En continu » (avant « Le fil » comme avant « Récap »).
        $this->em()->find(CouncilMeeting::class, $id)->setPublishedAt(new \DateTimeImmutable('-6 days'));
        $this->em()->flush();
        $html = $this->home();
        self::assertStringContainsString('bb-council--fresh', $html);
    }

    public function testDraftOrReportlessCouncilIsHidden(): void
    {
        $council = $this->persistCouncil('-1 day');
        $council->setStatus(ArticleStatus::Draft);
        $this->em()->flush();

        self::assertStringNotContainsString('conseil-des-ministres', $this->home());
        $this->client->request('GET', '/conseil-des-ministres/'.$council->getSlug());
        self::assertResponseStatusCodeSame(404);
    }

    public function testPublicPageListsAssociatedPublishedArticlesAndDownload(): void
    {
        $council = $this->persistCouncil('-1 day');
        $published = $this->persistArticle('Article rattaché publié', ArticleStatus::Published, $council);
        $this->persistArticle('Article rattaché brouillon', ArticleStatus::Draft, $council);
        $this->persistArticle('Article sans conseil', ArticleStatus::Published, null);

        $this->em()->clear();
        $this->client->request('GET', '/conseil-des-ministres/'.$council->getSlug());
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString($published->getTitle(), $html);
        // Titre sur deux lignes : le libellé, puis la date.
        self::assertMatchesRegularExpression('#<h1[^>]*>\s*<span>Conseil des ministres</span>\s*<span[^>]*>du mercredi 25 novembre 2026</span>\s*</h1>#', $html);
        self::assertStringNotContainsString('Article rattaché brouillon', $html);
        self::assertStringNotContainsString('Article sans conseil', $html);
        self::assertStringContainsString('/documents/'.$council->getReport()->getSlug(), $html);
        self::assertStringContainsString('/documents/'.$council->getDecisions()->getSlug(), $html);
        self::assertStringContainsString('<strong>conseil</strong>', $html, 'présentation en texte enrichi');
        self::assertStringContainsString('bb-article-body', $html, 'structure de la page article');
        // Ordre de la page : documents, puis articles associés, puis présentation.
        self::assertLessThan(strpos($html, 'id="council-articles-title"'), strpos($html, 'id="council-docs-title"'));
        self::assertLessThan(strpos($html, 'bb-article-body bb-prose'), strpos($html, 'id="council-articles-title"'));

        $this->client->request('GET', '/conseil-des-ministres');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($council->getTitle(), (string) $this->client->getResponse()->getContent());

        $this->client->request('GET', '/sitemap.xml');
        self::assertStringContainsString('/conseil-des-ministres/'.$council->getSlug(), (string) $this->client->getResponse()->getContent());
    }

    public function testCouncilWithoutDocumentShowsOnlySeeMore(): void
    {
        $council = $this->persistCouncil('-1 day', false);

        $html = $this->home();
        self::assertSame(1, substr_count($html, 'id="conseil-des-ministres"'));
        self::assertStringContainsString('Voir plus', $html);
        self::assertStringNotContainsString('/documents/', $html);
        self::assertStringNotContainsString('bb-council-file', $html);

        // Sans document, aucune case « Retirer » ne traîne dans le formulaire.
        $this->asAdmin();
        $this->em()->clear();
        $this->client->request('GET', '/admin/conseils-des-ministres/'.$council->getId().'/edit');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('removeReport', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('removeDecisions', (string) $this->client->getResponse()->getContent());

        $this->em()->clear();
        $this->client->request('GET', '/conseil-des-ministres/'.$council->getSlug());
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Documents à télécharger', (string) $this->client->getResponse()->getContent());
    }

    public function testHiddenSummaryIsNotShownAnywhere(): void
    {
        $council = $this->persistCouncil('-1 day');
        $council->setShowSummary(false);
        $this->em()->flush();

        $html = $this->home();
        self::assertSame(1, substr_count($html, 'id="conseil-des-ministres"'));
        self::assertStringNotContainsString('Résumé du conseil', $html);

        $this->em()->clear();
        $this->client->request('GET', '/conseil-des-ministres/'.$council->getSlug());
        self::assertResponseIsSuccessful();
        $page = (string) $this->client->getResponse()->getContent();
        self::assertStringNotContainsString('Résumé du', $page);
        self::assertStringNotContainsString('bb-article-body bb-prose', $page);

        // Recochée : la présentation réapparaît.
        $this->em()->find(CouncilMeeting::class, $council->getId())->setShowSummary(true);
        $this->em()->flush();
        self::assertStringContainsString('Résumé du', $this->home());
    }

    public function testAdminCanRemoveADocument(): void
    {
        $council = $this->persistCouncil('-1 day');
        $id = $council->getId();
        $keptSlug = $council->getDecisions()->getSlug();
        $this->asAdmin();

        $crawler = $this->client->request('GET', '/admin/conseils-des-ministres/'.$id.'/edit');
        // Chaque case « Retirer » est affichée une seule fois, dans le bloc de son document.
        $html = (string) $this->client->getResponse()->getContent();
        self::assertSame(1, substr_count($html, 'name="council_meeting_admin[removeReport]"'));
        self::assertSame(1, substr_count($html, 'name="council_meeting_admin[removeDecisions]"'));
        $form = $crawler->selectButton('Enregistrer')->form();
        $form['council_meeting_admin[removeReport]']->tick();
        $this->client->submit($form);
        self::assertResponseRedirects();

        $this->em()->clear();
        $council = $this->em()->find(CouncilMeeting::class, $id);
        self::assertNull($council->getReport());
        self::assertSame($keptSlug, $council->getDecisions()->getSlug());
        self::assertNull($this->em()->getRepository(\App\Entity\Document::class)->findOneBy(['slug' => 'compte-rendu-test']), 'le document retiré quitte la documenthèque');
    }

    public function testAdminCanCreateArticleLinkedToCouncil(): void
    {
        $council = $this->persistCouncil('-1 day');
        $this->asAdmin();

        $crawler = $this->client->request('GET', '/admin/articles/new?conseil='.$council->getId());
        self::assertResponseIsSuccessful();
        self::assertSame((string) $council->getId(), $crawler->filter('select[name="article_admin[councilMeeting]"] option[selected]')->attr('value'));

        $this->client->request('GET', '/admin/conseils-des-ministres/'.$council->getId().'/edit');
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('conseil='.$council->getId(), $html);
        // Même ordre que la page publique : documents, articles associés, puis présentation.
        self::assertLessThan(strpos($html, 'Articles associés'), strpos($html, 'Les grandes décisions'));
        self::assertLessThan(strpos($html, 'id="council_meeting_admin_summary"'), strpos($html, 'Articles associés'));
    }

    public function testAdminManagesAppointmentsAndTheyShowOnPublicPage(): void
    {
        $council = $this->persistCouncil('-1 day', false);
        $this->asAdmin();

        $crawler = $this->client->request('GET', '/admin/conseils-des-ministres/'.$council->getId().'/edit');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('data-collection-prototype-value', (string) $this->client->getResponse()->getContent(), 'étape Nominations avec prototype de ligne');

        $form = $crawler->selectButton('Enregistrer')->form();
        $values = $form->getPhpValues();
        $values['council_meeting_admin']['appointments'] = [
            0 => ['name' => 'Awa Koffi', 'position' => 'Directrice générale de l’ANAC', 'bio' => "Ingénieure.
Ex-conseillère technique."],
            1 => ['name' => 'Jean Dossou', 'position' => 'Préfet du Zou', 'bio' => ''],
            2 => ['name' => '', 'position' => ''],
        ];
        $files = $form->getPhpFiles();
        $files['council_meeting_admin']['appointments'][0]['photoFile'] = $this->png();
        $this->client->request('POST', $form->getUri(), $values, $files);
        self::assertResponseRedirects();

        $this->em()->clear();
        $saved = $this->em()->getRepository(CouncilMeeting::class)->find($council->getId());
        self::assertCount(2, $saved->getAppointments(), 'la ligne vide est ignorée');
        $photo = $saved->getAppointments()[0]->getPhoto();
        self::assertNotNull($photo, 'photo téléversée');
        self::assertNull($saved->getAppointments()[1]->getPhoto(), 'photo facultative');
        $this->files[] = \dirname(__DIR__).'/public'.$photo;
        self::assertSame([40, 60], array_slice(getimagesize(\dirname(__DIR__).'/public'.$photo), 0, 2), 'image entière : ni recadrée ni déformée');
        self::assertSame('Awa Koffi', $saved->getAppointments()[0]->getName());
        self::assertNull($saved->getAppointments()[1]->getBio(), 'biographie facultative');

        $this->client->request('GET', '/conseil-des-ministres/'.$saved->getSlug());
        self::assertResponseIsSuccessful();
        $html = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Directrice générale de l’ANAC', $html);
        self::assertStringContainsString('Préfet du Zou', $html);
        self::assertStringContainsString('src="'.$photo.'"', $html, 'photo affichée');
        self::assertStringContainsString('>JD<', $html, 'initiales à défaut de photo');
        self::assertLessThan(strpos($html, 'Jean Dossou'), strpos($html, 'Awa Koffi'), 'ordre de saisie');
        self::assertLessThan(strpos($html, 'Nominations'), strpos($html, 'Articles associés'), 'nominations après les articles');

        // Une biographie crée un bouton « À propos » vers la page de la nomination ; sans biographie, pas de bouton.
        $awa = $saved->getAppointments()[0];
        $jean = $saved->getAppointments()[1];
        $awaUrl = '/conseil-des-ministres/'.$saved->getSlug().'/nominations/'.$awa->getId().'-awa-koffi';
        self::assertSame($awa->getId().'-awa-koffi', $awa->getRef(), 'le nom est dans l’adresse');
        self::assertSame(1, substr_count($html, 'bb-appointment-more'));
        self::assertSame(4, substr_count($html, 'bb-share-link'), 'partage de la page du conseil toujours présent');
        self::assertStringContainsString('href="'.$awaUrl.'"', $html);
        self::assertStringNotContainsString('Ex-conseillère technique', $html, 'la biographie complète est sur la page de détail');

        $this->client->request('GET', $awaUrl);
        self::assertResponseIsSuccessful();
        $detail = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('Awa Koffi', $detail);
        self::assertStringContainsString('Directrice générale de l’ANAC', $detail);
        self::assertStringContainsString('Ex-conseillère technique', $detail);
        // Vignette d'aperçu du lien : la photo de la nomination (JPEG 1200 × 630 généré), pas l'image du conseil.
        self::assertMatchesRegularExpression('#<meta property="og:image" content="http://localhost(/uploads/social/[0-9a-f]{40}\.jpg)">#', $detail);
        preg_match('#og:image" content="http://localhost(/uploads/social/[0-9a-f]{40}\.jpg)"#', $detail, $og);
        $this->files[] = \dirname(__DIR__).'/public'.$og[1];
        self::assertSame(static::getContainer()->get(\App\Service\SocialImageGenerator::class)->forPath($photo), $og[1], 'l’aperçu est tiré de la photo de la nomination');
        self::assertFileExists(\dirname(__DIR__).'/public'.$og[1]);
        self::assertSame([1200, 630], array_slice(getimagesize(\dirname(__DIR__).'/public'.$og[1]), 0, 2));
        self::assertStringContainsString('og:image:alt" content="Awa Koffi, Directrice', $detail);
        // Boutons de partage de la nomination : son adresse et son nom, comme sur la page du conseil.
        self::assertSame(4, substr_count($detail, 'bb-share-link'));
        self::assertStringContainsString('facebook.com/sharer/sharer.php?u='.rawurlencode('http://localhost'.$awaUrl), $detail);
        self::assertStringContainsString('wa.me/?text='.rawurlencode('Awa Koffi, Directrice générale de l’ANAC http://localhost'.$awaUrl), $detail);
        self::assertStringContainsString('src="'.$photo.'"', $detail, 'photo entière sur la page de détail');
        self::assertStringContainsString('href="/conseil-des-ministres/'.$saved->getSlug().'#council-appointments-title"', $detail, 'retour au conseil');

        // Ancienne adresse (identifiant seul) ou nom périmé : redirection permanente vers l'adresse canonique.
        foreach (['/nominations/'.$awa->getId(), '/nominations/'.$awa->getId().'-ancien-nom'] as $old) {
            $this->client->request('GET', '/conseil-des-ministres/'.$saved->getSlug().$old);
            self::assertResponseRedirects($awaUrl, 301);
        }

        $this->client->request('GET', '/conseil-des-ministres/'.$saved->getSlug().'/nominations/'.$jean->getId());
        self::assertResponseStatusCodeSame(404, 'pas de biographie, pas de page');
        $this->client->request('GET', '/conseil-des-ministres/autre-conseil/nominations/'.$awa->getId().'-awa-koffi');
        self::assertResponseStatusCodeSame(404);

        // Retrait d'une nomination depuis le formulaire : supprimée en base.
        $crawler = $this->client->request('GET', '/admin/conseils-des-ministres/'.$council->getId().'/edit');
        $form = $crawler->selectButton('Enregistrer')->form();
        $values = $form->getPhpValues();
        $values['council_meeting_admin']['appointments'][0]['removePhoto'] = '1';
        $this->client->request('POST', $form->getUri(), $values, $form->getPhpFiles());
        $this->em()->clear();
        $saved = $this->em()->getRepository(CouncilMeeting::class)->find($council->getId());
        self::assertNull($saved->getAppointments()[0]->getPhoto(), 'photo retirée par la case');

        $crawler = $this->client->request('GET', '/admin/conseils-des-ministres/'.$council->getId().'/edit');
        $form = $crawler->selectButton('Enregistrer')->form();
        $values = $form->getPhpValues();
        unset($values['council_meeting_admin']['appointments'][0]);
        $this->client->request('POST', $form->getUri(), $values, $form->getPhpFiles());
        $this->em()->clear();
        $saved = $this->em()->getRepository(CouncilMeeting::class)->find($council->getId());
        self::assertCount(1, $saved->getAppointments());
        self::assertSame('Jean Dossou', $saved->getAppointments()[0]->getName());
    }

    public function testWizardHasOneTabPerStep(): void
    {
        $council = $this->persistCouncil('-1 day', false);
        $this->asAdmin();

        foreach (['/admin/conseils-des-ministres/new' => 5, '/admin/conseils-des-ministres/'.$council->getId().'/edit' => 6] as $url => $expected) {
            $crawler = $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertCount($expected, $crawler->filter('.bo-stepper-tab'), $url);
            self::assertCount($expected, $crawler->filter('.bo-step'), $url);
            $tabs = $crawler->filter('.bo-stepper-tab')->each(static fn ($tab) => trim($tab->text()));
            self::assertSame($tabs, array_values(array_unique($tabs)), 'aucun onglet en double');
        }
    }

    public function testSavingCouncilArticleReturnsToCouncilArticlesList(): void
    {
        $council = $this->persistCouncil('-1 day', false);
        $article = $this->persistArticle('Article du conseil', ArticleStatus::Draft, $council);
        $this->asAdmin();

        // Même avec une « page précédente » mémorisée (liste des articles), on revient au conseil.
        $this->client->request('GET', '/admin/articles');
        $crawler = $this->client->request('GET', '/admin/articles/'.$article->getId().'/edit');
        $this->client->submit($crawler->selectButton('Enregistrer')->form());
        self::assertResponseRedirects('/admin/conseils-des-ministres/'.$council->getId().'/edit#articles');

        // Un article sans conseil garde le comportement habituel.
        $other = $this->persistArticle('Autre article', ArticleStatus::Draft, null);
        $crawler = $this->client->request('GET', '/admin/articles/'.$other->getId().'/edit');
        $this->client->submit($crawler->selectButton('Enregistrer')->form());
        self::assertResponseRedirects('/admin/articles');
    }

    /** Le HTML entre le premier $from après $offset et le premier $to après lui. */
    private function between(string $html, string $from, string $to, int|false $offset): string
    {
        $start = strpos($html, $from, (int) $offset) + \strlen($from);

        return substr($html, $start, strpos($html, $to, $start) - $start);
    }

    private function home(): string
    {
        // Repart d'un état neuf, comme une vraie requête (collections non chargées).
        $this->em()->clear();
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();

        return (string) $this->client->getResponse()->getContent();
    }

    private function persistCouncil(string $publishedAgo, bool $withDocuments = true): CouncilMeeting
    {
        $council = (new CouncilMeeting())
            ->setSlug('conseil-25-novembre')
            ->setMeetingDate(new \DateTimeImmutable('2026-11-25'))
            ->setSummary('<p>Résumé du <strong>conseil</strong>.</p>')
            ->setStatus(ArticleStatus::Published)
            ->setPublishedAt(new \DateTimeImmutable($publishedAgo));
        if ($withDocuments) {
            foreach (['decisions' => 'Grandes decisions test', 'report' => 'Compte rendu test'] as $kind => $name) {
                $document = (new \App\Entity\Document())->setName($name)->setSlug(strtolower(str_replace(' ', '-', $name)))->setFilePath('/uploads/documents/absent.pdf')->setMimeType('application/pdf')->setSize(2048);
                $this->em()->persist($document);
                'decisions' === $kind ? $council->setDecisions($document) : $council->setReport($document);
            }
        }
        $this->em()->persist($council);
        $this->em()->flush();

        return $council;
    }

    private function persistArticle(string $title, ArticleStatus $status, ?CouncilMeeting $council): Article
    {
        $article = (new Article())
            ->setTitle($title)->setSlug(strtolower(str_replace(' ', '-', $title)))->setContent('Contenu')
            ->setCategory($this->em()->getRepository(Category::class)->findOneBy([]))
            ->setAuthor($this->em()->getRepository(Author::class)->findOneBy([]))
            ->setStatus($status)->setPublishedAt(new \DateTimeImmutable('-2 hours'))
            ->setCouncilMeeting($council);
        $this->em()->persist($article);
        $this->em()->flush();

        return $article;
    }

    private function council(): CouncilMeeting
    {
        $this->em()->clear();

        return $this->em()->getRepository(CouncilMeeting::class)->findOneBy([]);
    }

    /** L'administration passe par l'authentification HTTP Basic (pare-feu sans état). */
    private function asAdmin(): void
    {
        $this->client->setServerParameters(['PHP_AUTH_USER' => 'admin@test.bj', 'PHP_AUTH_PW' => self::PASSWORD]);
    }

    private function pdf(): UploadedFile
    {
        $path = sys_get_temp_dir().'/compte-rendu-'.bin2hex(random_bytes(4)).'.pdf';
        file_put_contents($path, "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");
        $this->files[] = $path;

        return new UploadedFile($path, 'compte-rendu.pdf', 'application/pdf', null, true);
    }

    private function png(): UploadedFile
    {
        $path = sys_get_temp_dir().'/portrait-'.bin2hex(random_bytes(4)).'.png';
        $image = imagecreatetruecolor(40, 60);
        imagepng($image, $path);
        $this->files[] = $path;

        return new UploadedFile($path, 'portrait.png', 'image/png', null, true);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
