<?php

namespace App\Controller;

use App\Entity\Enum\AnnouncementCategory;
use App\Repository\AnnouncementRepository;
use App\Service\AnnouncementPricing;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Rubrique « Focus emploi » : les annonces de la catégorie « Emploi & stage »,
 * à part de la page « Annonces & Opportunités ». Le principe ne change pas :
 * mêmes annonces payantes, même formulaire (présélectionné sur l'emploi),
 * même validation et même page d'annonce (/annonces/{key}).
 */
final class FocusEmploiController extends AbstractController
{
    private const PER_PAGE = 12;

    public function __construct(
        private AnnouncementRepository $announcementRepository,
        private AnnouncementPricing $pricing,
    ) {
    }

    #[Route('/focus-emploi', name: 'app_focus_emploi', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $total = $this->announcementRepository->countOnline(null, true);
        $pageCount = max(1, (int) ceil($total / self::PER_PAGE));
        $page = (int) filter_var($request->query->get('page', 1), \FILTER_VALIDATE_INT, ['options' => ['default' => 1, 'min_range' => 1]]);

        if ($page > $pageCount) {
            return $this->redirectToRoute('app_focus_emploi', $pageCount > 1 ? ['page' => $pageCount] : []);
        }

        return $this->render('focus_emploi/index.html.twig', [
            'announcements' => $this->announcementRepository->findOnlinePage(null, $page, self::PER_PAGE, true),
            'total' => $total,
            'page' => $page,
            'pageCount' => $pageCount,
            'startingPrice' => $this->pricing->quote($this->pricing->minDays(), false, false),
            'minDays' => $this->pricing->minDays(),
            'jobCategory' => AnnouncementCategory::Job,
        ]);
    }
}
