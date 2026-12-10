<?php

namespace App\Controller\Api\Mobile;

use App\Entity\Article;
use App\Entity\Carousel;
use App\Entity\Enum\ArticleStatus;
use App\Entity\Recap;
use App\Repository\ArticleRepository;
use App\Repository\CarouselRepository;
use App\Repository\RecapRepository;
use App\Security\Mobile\ArticleAccess;
use App\Service\Mobile\ArticleStats;
use App\Service\SeoMetadataGenerator;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Accueil de l'application : les quatre compteurs et le fil des dernières
 * publications (articles et récaps mêlés).
 *
 * Les lectures et les partages de tout le site demandent « stats.view » ;
 * sans cette permission, on ne voit que ceux de ses propres articles.
 */
#[Route('/api/mobile/v1/home')]
final class HomeController extends AbstractMobileController
{
    private const LIMIT = 20;
    private const FILTERS = ['all', 'articles', 'recaps', 'carousels', 'drafts'];

    public function __construct(
        private ArticleRepository $articles,
        private RecapRepository $recaps,
        private CarouselRepository $carousels,
        private ArticleAccess $access,
        private ArticleStats $stats,
        private SeoMetadataGenerator $seo,
    ) {
    }

    #[Route('', name: 'mobile_home', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        $filter = (string) $request->query->get('filter', 'all');
        $filter = \in_array($filter, self::FILTERS, true) ? $filter : 'all';
        $author = $this->currentUser()->getAuthor();
        $browse = $this->access->canBrowse();
        $allStats = $this->isGranted('stats.view');

        $items = [];
        // Les filtres « recaps » et « carousels » ne montrent que leur propre contenu.
        if ($browse && \in_array($filter, ['all', 'articles', 'drafts'], true)) {
            foreach ($this->latestArticles($filter) as $row) {
                $items[] = $row;
            }
        }
        if (\in_array($filter, ['all', 'carousels'], true)) {
            // Qui gère les récaps voit aussi les brouillons de carrousels : sans onglet dédié, c'est ici qu'on les publie.
            $criteria = $this->isGranted('recaps.manage') ? [] : ['status' => ArticleStatus::Published];
            foreach ($this->carousels->findBy($criteria, ['id' => 'DESC'], self::LIMIT) as $carousel) {
                $items[] = $this->carouselItem($carousel);
            }
        }
        if (\in_array($filter, ['all', 'recaps'], true)) {
            foreach ($this->recaps->findBy(['status' => ArticleStatus::Published], ['publishedAt' => 'DESC', 'id' => 'DESC'], self::LIMIT) as $recap) {
                $items[] = $this->recapItem($recap);
            }
        }
        usort($items, static fn (array $a, array $b): int => $b['sort'] <=> $a['sort']);
        $items = array_map(static function (array $item): array {
            unset($item['sort']);

            return $item;
        }, \array_slice($items, 0, self::LIMIT));

        return $this->json([
            'stats' => [
                'views' => $allStats ? $this->stats->totalViews() : (null === $author ? 0 : $this->stats->totalViews($author)),
                'ownViewsOnly' => !$allStats,
                'articles' => $this->articles->count(['status' => ArticleStatus::Published]),
                'recaps' => $this->recaps->count(['status' => ArticleStatus::Published]),
                'carousels' => $this->carousels->count(['status' => ArticleStatus::Published]),
                'drafts' => null === $author ? 0 : $this->articles->count(['status' => ArticleStatus::Draft, 'author' => $author]),
            ],
            'items' => $items,
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function latestArticles(string $filter): array
    {
        $qb = $this->articles->createQueryBuilder('a')
            ->orderBy('a.updatedAt', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->setMaxResults(self::LIMIT);

        if ('drafts' === $filter) {
            $author = $this->currentUser()->getAuthor();
            if (null === $author) {
                return [];
            }
            $qb->andWhere('a.author = :author AND a.status = :draft')
                ->setParameter('author', $author)
                ->setParameter('draft', ArticleStatus::Draft);
        } else {
            // Le fil commun montre ce qui est en ligne ; chacun y voit aussi son propre travail en cours.
            $author = $this->currentUser()->getAuthor();
            $qb->andWhere(null === $author ? 'a.status = :published' : 'a.status = :published OR a.author = :author')
                ->setParameter('published', ArticleStatus::Published);
            if (null !== $author) {
                $qb->setParameter('author', $author);
            }
        }

        $articles = $qb->getQuery()->getResult();
        $counts = $this->stats->counts($articles);
        $allStats = $this->isGranted('stats.view');

        return array_map(function (Article $article) use ($counts, $allStats): array {
            $published = ArticleStatus::Published === $article->getStatus();
            $date = $published ? ($article->getPublishedAt() ?? $article->getUpdatedAt()) : $article->getUpdatedAt();
            $own = $this->access->isOwn($article);
            $count = $counts[(int) $article->getId()];
            $signature = $article->getAuthor();

            return [
                'type' => 'article',
                'id' => $article->getId(),
                'title' => $article->getTitle(),
                'excerpt' => $this->seo->metaDescription(html_entity_decode((string) ($article->getChapo() ?: $article->getContent()), \ENT_QUOTES | \ENT_HTML5), 180),
                'status' => $article->getStatus()->value,
                'category' => $article->getCategory()?->getName(),
                'author' => $signature ? trim($signature->getFirstName().' '.$signature->getLastName()) : null,
                'coverImage' => $article->getCoverImage(),
                'date' => $this->date($date),
                'views' => $published && ($allStats || $own) ? $count['views'] : null,
                'comments' => $published ? $count['comments'] : null,
                'path' => $published ? '/article/'.$article->getSlug() : null,
                'sort' => $date?->getTimestamp() ?? 0,
            ];
        }, $articles);
    }

    /** @return array<string, mixed> */
    private function carouselItem(Carousel $carousel): array
    {
        $date = $carousel->getPublishedAt() ?? $carousel->getUpdatedAt();
        $author = $carousel->getAuthor();

        return [
            'type' => 'carousel',
            'id' => $carousel->getId(),
            'title' => $carousel->getTitle(),
            'excerpt' => $this->seo->metaDescription(html_entity_decode((string) $carousel->getContent(), \ENT_QUOTES | \ENT_HTML5), 180),
            'status' => $carousel->getStatus()->value,
            'category' => $carousel->getCategory()?->getName(),
            'author' => $author ? trim($author->getFirstName().' '.$author->getLastName()) : null,
            'coverImage' => $carousel->getThumbnail(),
            'imageCount' => $carousel->getSlides()->count(),
            'date' => $this->date($date),
            'views' => null,
            'comments' => null,
            'path' => $carousel->isPublished() ? '/carrousel/'.$carousel->getSlug() : null,
            'sort' => $date?->getTimestamp() ?? 0,
        ];
    }

    /** @return array<string, mixed> */
    private function recapItem(Recap $recap): array
    {
        $date = $recap->getPublishedAt() ?? $recap->getUpdatedAt();
        $author = $recap->getAuthor();

        return [
            'type' => 'recap',
            'id' => $recap->getId(),
            'title' => $recap->getTitle(),
            'excerpt' => $this->seo->metaDescription(html_entity_decode((string) $recap->getContent(), \ENT_QUOTES | \ENT_HTML5), 180),
            'status' => $recap->getStatus()->value,
            'category' => $recap->getCategory()?->getName(),
            'author' => $author ? trim($author->getFirstName().' '.$author->getLastName()) : null,
            'coverImage' => $recap->getThumbnail(),
            'date' => $this->date($date),
            'views' => null,
            'comments' => null,
            'path' => '/recap/'.$recap->getSlug(),
            'sort' => $date?->getTimestamp() ?? 0,
        ];
    }
}
