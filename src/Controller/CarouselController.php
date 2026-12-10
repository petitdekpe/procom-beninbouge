<?php

namespace App\Controller;

use App\Repository\CarouselRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class CarouselController extends AbstractController
{
    private const OTHERS_SIZE = 4;
    private const PER_PAGE = 12;

    public function __construct(
        private CarouselRepository $carouselRepository,
    ) {
    }

    #[Route('/carrousels', name: 'app_carousel_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $total = $this->carouselRepository->countPublished();
        $pageCount = max(1, (int) ceil($total / self::PER_PAGE));
        // Valeur non numérique ou < 1 : page 1 plutôt qu'une erreur 400.
        $page = (int) filter_var($request->query->get('page', 1), \FILTER_VALIDATE_INT, ['options' => ['default' => 1, 'min_range' => 1]]);

        // Page hors limites (ancien lien, saisie manuelle) : retour à la dernière page.
        if ($page > $pageCount) {
            return $this->redirectToRoute('app_carousel_index', $pageCount > 1 ? ['page' => $pageCount] : []);
        }

        return $this->render('carousel/index.html.twig', [
            'carousels' => $this->carouselRepository->findPublishedPage($page, self::PER_PAGE),
            'page' => $page,
            'pageCount' => $pageCount,
            'total' => $total,
        ]);
    }

    /**
     * Same preview rule as App\Controller\RecapController: a draft renders
     * identically, but only to a logged-in editor.
     */
    #[Route('/carrousel/{slug}', name: 'app_carousel_show', methods: ['GET'])]
    public function show(string $slug): Response
    {
        $carousel = $this->carouselRepository->findOneBy(['slug' => $slug]);

        if (!$carousel || $carousel->getSlides()->isEmpty() || (!$carousel->isPublished() && !$this->isGranted('admin.access'))) {
            throw $this->createNotFoundException('Carrousel introuvable.');
        }

        return $this->render('carousel/show.html.twig', [
            'carousel' => $carousel,
            'others' => $this->carouselRepository->findLatestPublished(self::OTHERS_SIZE, $carousel),
        ]);
    }
}
