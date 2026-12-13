<?php

namespace App\Controller;

use App\Repository\MediaRepository;
use App\Repository\RecapRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Page « Vidéos », en deux parties : les récaps (formats courts verticaux,
 * App\Entity\Recap) d'abord, puis les reportages (vidéos YouTube de la
 * médiathèque), paginés. Les récaps ne figurent qu'en page 1 ; la liste
 * complète reste sur /recaps.
 */
final class VideoController extends AbstractController
{
    public function __construct(
        private MediaRepository $mediaRepository,
        private RecapRepository $recapRepository,
    ) {
    }

    private const PER_PAGE = 12;
    private const RECAP_SIZE = 10;

    #[Route('/videos', name: 'app_videos', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $total = $this->mediaRepository->countPublicVideos();
        $pageCount = max(1, (int) ceil($total / self::PER_PAGE));
        // Valeur non numérique ou < 1 : page 1 plutôt qu'une erreur 400.
        $page = (int) filter_var($request->query->get('page', 1), \FILTER_VALIDATE_INT, ['options' => ['default' => 1, 'min_range' => 1]]);

        // Page hors limites (ancien lien, saisie manuelle) : retour à la dernière page.
        if ($page > $pageCount) {
            return $this->redirectToRoute('app_videos', $pageCount > 1 ? ['page' => $pageCount] : []);
        }

        return $this->render('video/index.html.twig', [
            'videos' => $this->mediaRepository->findPublicVideosPage($page, self::PER_PAGE),
            'recaps' => 1 === $page ? $this->recapRepository->findLatestPublished(self::RECAP_SIZE) : [],
            'recapCount' => 1 === $page ? $this->recapRepository->countPublished() : 0,
            'page' => $page,
            'pageCount' => $pageCount,
            'total' => $total,
        ]);
    }
}
