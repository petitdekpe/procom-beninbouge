<?php

namespace App\Service;

use App\Entity\Category;
use App\Entity\MenuItem;
use App\Entity\OnePage;
use App\Entity\Page;
use App\Repository\CategoryRepository;
use App\Repository\MenuItemRepository;
use App\Repository\OnePageRepository;
use App\Repository\PageRepository;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Prépare le menu principal du site à partir des entrées gérées dans l'admin
 * (App\Entity\MenuItem) : adresses, entrée de la page en cours, sous-menus.
 *
 * Une entrée désactivée, ou dont la destination n'existe plus ou n'est pas
 * publiée, n'est pas affichée (sauf comme titre si son sous-menu a des liens).
 */
final class MenuBuilder
{
    /** Pages proposées dans l'admin : route => [nom, début des routes qui allument l'entrée]. */
    private const PAGES = [
        'app_home' => ['Accueil', 'app_home'],
        'app_article_index' => ['Tous les articles', 'app_article_index'],
        'app_videos' => ['Vidéos', 'app_videos'],
        'app_recap_index' => ['Récap', 'app_recap'],
        'app_carousel_index' => ['Carrousels', 'app_carousel'],
        'app_dossier_index' => ['Dossiers', 'app_dossier'],
        'app_council_index' => ['Conseil des ministres', 'app_council'],
        'app_announcement_index' => ['Annonces', 'app_announcement'],
        'app_focus_emploi' => ['Focus emploi', 'app_focus_emploi'],
        'app_document_library' => ['Documenthèque', 'app_document_library'],
        'app_about' => ['À propos', 'app_about'],
        'app_contact' => ['Nous joindre', 'app_contact'],
    ];

    public function __construct(
        private MenuItemRepository $menuItemRepository,
        private CategoryRepository $categoryRepository,
        private PageRepository $pageRepository,
        private OnePageRepository $onePageRepository,
        private UrlGeneratorInterface $urlGenerator,
        private RequestStack $requestStack,
    ) {
    }

    /**
     * @param string        $route    route de la page en cours
     * @param Category|null $category rubrique de la page en cours
     *
     * @return list<array{item: MenuItem, href: ?string, current: bool, active: bool, children: list<array{item: MenuItem, href: string, current: bool}>}>
     */
    public function build(string $route, ?Category $category): array
    {
        $byParent = [];
        foreach ($this->menuItemRepository->findBy(['enabled' => true], ['position' => 'ASC', 'id' => 'ASC']) as $item) {
            $byParent[$item->getParent()?->getId() ?? 0][] = $item;
        }

        $menu = [];
        foreach ($byParent[0] ?? [] as $item) {
            $children = [];
            foreach ($byParent[$item->getId()] ?? [] as $child) {
                if (null !== $href = $this->href($child)) {
                    $children[] = ['item' => $child, 'href' => $href, 'current' => $this->isCurrent($child, $href, $route, $category)];
                }
            }

            $href = $this->href($item);
            if (null === $href && [] === $children) {
                continue;
            }

            $current = null !== $href && $this->isCurrent($item, $href, $route, $category);
            $menu[] = [
                'item' => $item,
                'href' => $href,
                'current' => $current,
                'active' => $current || [] !== array_filter($children, static fn (array $child): bool => $child['current']),
                'children' => $children,
            ];
        }

        return $menu;
    }

    /** Adresse de l'entrée, ou null si elle n'en a pas (titre de sous-menu, contenu absent ou non publié). */
    public function href(MenuItem $item): ?string
    {
        $target = $item->getTarget();
        if (null === $target) {
            return null;
        }
        if (MenuItem::TARGET_URL === $target) {
            return $item->getUrl();
        }
        if (isset(self::PAGES[$target])) {
            return $this->urlGenerator->generate($target);
        }

        [$type, $id] = explode(':', $target, 2) + [1 => ''];
        $slug = match ($type) {
            'category' => $this->categoryRepository->find((int) $id)?->getSlug(),
            'page' => $this->publishedSlug($this->pageRepository->find((int) $id)),
            'onepage' => $this->publishedSlug($this->onePageRepository->find((int) $id)),
            default => null,
        };

        return null === $slug ? null : $this->urlGenerator->generate('app_'.$type.'_show', ['slug' => $slug]);
    }

    /**
     * Destinations proposées dans le formulaire de l'admin.
     *
     * @return array<string, array<string, string>> groupe => nom => destination
     */
    public function targetChoices(): array
    {
        $groups = ['Autre' => ['Autre adresse (à saisir)' => MenuItem::TARGET_URL], 'Pages du site' => [], 'Rubriques' => [], 'Pages' => [], 'One-pages' => []];
        foreach (self::PAGES as $route => [$label]) {
            $groups['Pages du site'][$label] = $route;
        }
        foreach ($this->categoryRepository->findBy([], ['name' => 'ASC']) as $category) {
            $groups['Rubriques'][$this->unique($groups['Rubriques'], (string) $category->getName(), $category->getId())] = 'category:'.$category->getId();
        }
        foreach ($this->pageRepository->findPublished() as $page) {
            $groups['Pages'][$this->unique($groups['Pages'], (string) $page->getTitle(), $page->getId())] = 'page:'.$page->getId();
        }
        foreach ($this->onePageRepository->findPublished() as $page) {
            $groups['One-pages'][$this->unique($groups['One-pages'], (string) $page->getTitle(), $page->getId())] = 'onepage:'.$page->getId();
        }

        return array_filter($groups);
    }

    private function isCurrent(MenuItem $item, string $href, string $route, ?Category $category): bool
    {
        $target = (string) $item->getTarget();
        if (isset(self::PAGES[$target])) {
            return str_starts_with($route, self::PAGES[$target][1]);
        }
        if (str_starts_with($target, 'category:')) {
            $id = (int) substr($target, \strlen('category:'));

            return null !== $category && \in_array($id, [$category->getId(), $category->getParent()?->getId()], true);
        }

        $request = $this->requestStack->getMainRequest();

        return null !== $request && $href === $request->getBaseUrl().$request->getPathInfo();
    }

    private function publishedSlug(Page|OnePage|null $page): ?string
    {
        return true === $page?->isPublished() ? $page->getSlug() : null;
    }

    /**
     * Deux contenus de même nom restent distincts dans la liste.
     *
     * @param array<string, string> $choices
     */
    private function unique(array $choices, string $label, ?int $id): string
    {
        return isset($choices[$label]) ? \sprintf('%s (n° %d)', $label, $id) : $label;
    }
}
