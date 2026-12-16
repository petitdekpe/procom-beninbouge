<?php

namespace App\Controller;

use App\Repository\OnePageRepository;
use App\Service\OnePageRenderer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Affiche une one-page (App\Entity\OnePage) à la racine du site : /{slug}.
 * Priorité la plus basse : une page du site passe toujours avant. L'admin refuse
 * les adresses déjà prises (App\Controller\Admin\OnePageController). Un brouillon n'est visible que
 * des utilisateurs qui gèrent les one-pages : c'est leur aperçu en taille
 * réelle.
 *
 * Le code saisi dans l'admin est rendu sans nettoyage et ses scripts
 * s'exécutent sur le domaine du site : d'où un droit d'accès à part, « onepages.manage ».
 */
final class OnePageController extends AbstractController
{
    /** Adresses changées après coup : ancienne => nouvelle. */
    private const RENAMED = ['partenaires-vodun-days-2027' => 'vodundays', 'partenariat-vodundays' => 'vodundays'];

    public function __construct(
        private OnePageRepository $onePageRepository,
        private OnePageRenderer $renderer,
    ) {
    }

    #[Route('/{slug}', name: 'app_onepage_show', requirements: ['slug' => '[a-z0-9]+(?:-[a-z0-9]+)*'], methods: ['GET'], priority: -100)]
    public function show(Request $request, string $slug): Response
    {
        $page = $this->onePageRepository->findOneBy(['slug' => $slug]);
        if (null === $page || (!$page->isPublished() && !$this->isGranted('onepages.manage'))) {
            throw $this->createNotFoundException('One-page introuvable.');
        }

        // Demandée par Turbo (fetch) et non par une navigation : on ne renvoie
        // que l'ordre de recharger, jamais le contenu (OnePageRenderer::FULL_LOAD_META).
        $destination = $request->headers->get('Sec-Fetch-Dest');
        $content = 'empty' === $destination
            ? '<!DOCTYPE html><html lang="fr"><head>'.OnePageRenderer::FULL_LOAD_META.'<title></title></head><body></body></html>'
            : $this->renderer->render($page);

        $response = new Response($content);
        $response->headers->set('Content-Type', 'text/html; charset=UTF-8');
        $response->setVary('Sec-Fetch-Dest');
        if (!$page->isPublished()) {
            $response->headers->set('X-Robots-Tag', 'noindex');
        }

        return $response;
    }

    /**
     * Les one-pages étaient à /i/{slug} : liens déjà partagés, et envois d'une
     * page restée ouverte (308 : le navigateur renvoie le formulaire tel quel).
     * « partenariat-vodundays » a aussi été en ligne à la racine.
     */
    #[Route('/{slug}/{action}', name: 'app_onepage_renamed', requirements: ['slug' => 'partenariat-vodundays', 'action' => 'formulaire|vue'], defaults: ['action' => null], methods: ['GET', 'POST'])]
    #[Route('/i/{slug}/{action}', name: 'app_onepage_legacy', requirements: ['slug' => '[a-z0-9]+(?:-[a-z0-9]+)*', 'action' => 'formulaire|vue'], defaults: ['action' => null], methods: ['GET', 'POST'])]
    public function legacy(Request $request, string $slug, ?string $action): Response
    {
        $query = $request->getQueryString();
        $url = $this->generateUrl('app_onepage_show', ['slug' => self::RENAMED[$slug] ?? $slug]).(null !== $action ? '/'.$action : '').(null !== $query ? '?'.$query : '');

        return $this->redirect($url, $request->isMethod('POST') ? Response::HTTP_PERMANENTLY_REDIRECT : Response::HTTP_MOVED_PERMANENTLY);
    }
}
