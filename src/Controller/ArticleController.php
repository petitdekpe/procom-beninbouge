<?php

namespace App\Controller;

use App\Entity\Comment;
use App\Entity\Enum\AdPlacement;
use App\Entity\Enum\ArticleStatus;
use App\Form\CommentPublicType;
use App\Repository\ArticleRepository;
use App\Repository\CategoryRepository;
use App\Repository\CommentRepository;
use App\Repository\HomeBannerRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class ArticleController extends AbstractController
{
    private const PER_PAGE = 18;
    private const SEARCH_MAX_LENGTH = 100;

    public function __construct(
        private ArticleRepository $articleRepository,
        private CommentRepository $commentRepository,
        private HomeBannerRepository $bannerRepository,
        private CategoryRepository $categoryRepository,
    ) {
    }

    /**
     * « Tous les articles » : tout ce qui est publié, du plus récent au plus ancien, par pages
     * de 18 (multiple de 2 et de 3 : la grille reste pleine). ?q= cherche dans les articles,
     * ?rubrique= filtre sur une rubrique (un slug inconnu est ignoré), ?page= pagine.
     */
    #[Route('/articles', name: 'app_article_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $search = mb_substr(trim((string) $request->query->get('q', '')), 0, self::SEARCH_MAX_LENGTH);
        $search = '' === $search ? null : $search;

        $slug = $request->query->get('rubrique');
        $category = \is_string($slug) && '' !== $slug ? $this->categoryRepository->findBySlug($slug) : null;

        $total = $this->articleRepository->countPublishedList($search, $category);
        $pageCount = max(1, (int) ceil($total / self::PER_PAGE));
        // Valeur non numérique ou < 1 : page 1 plutôt qu'une erreur 400.
        $page = (int) filter_var($request->query->get('page', 1), \FILTER_VALIDATE_INT, ['options' => ['default' => 1, 'min_range' => 1]]);

        $params = array_filter(['q' => $search, 'rubrique' => $category?->getSlug()]);

        // Page hors limites (ancien lien, saisie manuelle) : retour à la dernière page.
        if ($page > $pageCount) {
            return $this->redirectToRoute('app_article_index', $pageCount > 1 ? $params + ['page' => $pageCount] : $params);
        }

        return $this->render('article/index.html.twig', [
            'articles' => $this->articleRepository->findPublishedPage($page, self::PER_PAGE, $search, $category),
            'page' => $page,
            'pageCount' => $pageCount,
            'total' => $total,
            'search' => $search,
            'category' => $category,
            // Les paramètres conservés par la pagination et les filtres.
            'params' => $params,
            'banners' => $this->bannerRepository->findLiveOrdered(AdPlacement::CategoryPage),
        ]);
    }

    /**
     * Published articles are public. A non-published one (draft, scheduled,
     * or held pending approval) renders identically — same URL, same
     * template — but only to a logged-in editor, so reviewing an article
     * before it goes live means looking at literally the page it will
     * become, not a separate preview mode that could drift from it.
     */
    #[Route('/article/{slug}', name: 'app_article_show', methods: ['GET'])]
    public function show(string $slug): Response
    {
        $article = $this->articleRepository->findOneBy(['slug' => $slug]);

        if (!$article) {
            throw $this->createNotFoundException('Article introuvable.');
        }

        if (ArticleStatus::Published !== $article->getStatus() && !$this->isGranted('admin.access')) {
            throw $this->createNotFoundException('Article introuvable.');
        }

        $related = $this->articleRepository->findRelated($article, 3);
        $comments = $this->commentRepository->findApprovedByArticle($article);
        $commentForm = $this->createForm(CommentPublicType::class, (new Comment())->setArticle($article));

        $showAds = ArticleStatus::Published === $article->getStatus() && !$article->isSponsored();

        return $this->render('article/show.html.twig', [
            'article' => $article,
            'related' => $related,
            'comments' => $comments,
            'commentForm' => $commentForm,
            // Publicités « sous les articles » : jamais sur un brouillon ni un publi-reportage
            // (l'annonceur du contenu sponsorisé ne partage pas la page avec un concurrent).
            'banners' => $showAds ? $this->bannerRepository->findLiveOrdered(AdPlacement::ArticleInline) : [],
            // Dans le texte, après le 3e paragraphe (articles assez longs seulement : voir article_html_split).
            'bannersMid' => $showAds ? $this->bannerRepository->findLiveOrdered(AdPlacement::ArticleMid) : [],
        ]);
    }
}
