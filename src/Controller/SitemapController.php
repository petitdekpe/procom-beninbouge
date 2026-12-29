<?php

namespace App\Controller;

use App\Repository\ArticleRepository;
use App\Repository\CarouselRepository;
use App\Repository\CategoryRepository;
use App\Repository\CouncilMeetingRepository;
use App\Repository\DossierRepository;
use App\Repository\OnePageRepository;
use App\Repository\PageRepository;
use App\Repository\RecapRepository;
use App\Repository\TagRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class SitemapController extends AbstractController
{
    public function __construct(
        private ArticleRepository $articleRepository,
        private CarouselRepository $carouselRepository,
        private CategoryRepository $categoryRepository,
        private CouncilMeetingRepository $councilRepository,
        private DossierRepository $dossierRepository,
        private OnePageRepository $onePageRepository,
        private PageRepository $pageRepository,
        private RecapRepository $recapRepository,
        private TagRepository $tagRepository,
    ) {
    }

    #[Route('/sitemap.xml', name: 'app_sitemap', methods: ['GET'], format: 'xml')]
    public function index(): Response
    {
        $response = $this->render('sitemap.xml.twig', [
            'articles' => $this->articleRepository->findLatestPublished(5000),
            'categories' => $this->categoryRepository->findAll(),
            'dossiers' => $this->dossierRepository->findBy([], ['id' => 'DESC']),
            'recaps' => $this->recapRepository->findLatestPublished(1000),
            'carousels' => $this->carouselRepository->findLatestPublished(1000),
            'councils' => $this->councilRepository->findPublishedPage(1, 1000),
            'pages' => $this->pageRepository->findPublished(),
            'onepages' => $this->onePageRepository->findPublished(),
            'tags' => $this->tagRepository->findBy([], ['name' => 'ASC']),
        ]);

        $response->headers->set('Content-Type', 'application/xml; charset=UTF-8');

        return $response;
    }

    /**
     * Sitemap Google News : les articles des 48 dernières heures, au plus
     * 1 000 (limites fixées par Google), pour une indexation rapide.
     */
    #[Route('/news-sitemap.xml', name: 'app_news_sitemap', methods: ['GET'], format: 'xml')]
    public function news(): Response
    {
        $response = $this->render('news_sitemap.xml.twig', [
            'articles' => $this->articleRepository->findNewsPublishedSince(new \DateTimeImmutable('-48 hours')),
        ]);

        $response->headers->set('Content-Type', 'application/xml; charset=UTF-8');

        return $response;
    }
}
