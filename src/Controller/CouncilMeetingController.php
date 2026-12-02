<?php

namespace App\Controller;

use App\Repository\CouncilMeetingRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Pages publiques des Conseils des ministres : la liste et la page d'un
 * conseil (présentation, compte rendu à télécharger, articles associés).
 * Tout se crée dans l'admin (App\Controller\Admin\CouncilMeetingController).
 */
final class CouncilMeetingController extends AbstractController
{
    private const PER_PAGE = 12;

    public function __construct(
        private CouncilMeetingRepository $councilRepository,
    ) {
    }

    #[Route('/conseil-des-ministres', name: 'app_council_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $total = $this->councilRepository->countPublished();
        $pageCount = max(1, (int) ceil($total / self::PER_PAGE));
        // Valeur non numérique ou < 1 : page 1 plutôt qu'une erreur 400.
        $page = (int) filter_var($request->query->get('page', 1), \FILTER_VALIDATE_INT, ['options' => ['default' => 1, 'min_range' => 1]]);

        // Page hors limites (ancien lien, saisie manuelle) : retour à la dernière page.
        if ($page > $pageCount) {
            return $this->redirectToRoute('app_council_index', $pageCount > 1 ? ['page' => $pageCount] : []);
        }

        return $this->render('council/index.html.twig', [
            'councils' => $this->councilRepository->findPublishedPage($page, self::PER_PAGE),
            'page' => $page,
            'pageCount' => $pageCount,
            'total' => $total,
        ]);
    }

    /**
     * Page d'une nomination (bouton « À propos » de la carte) : nom, poste et
     * biographie. Une nomination sans biographie n'a pas de page.
     */
    #[Route('/conseil-des-ministres/{slug}/nominations/{ref}', name: 'app_council_appointment', methods: ['GET'], requirements: ['ref' => '\d+(-[a-z0-9-]*)?'])]
    public function appointment(string $slug, string $ref): Response
    {
        $id = (int) $ref;
        $council = $this->councilRepository->findOneBy(['slug' => $slug]);

        if (!$council || (!$council->isPublished() && !$this->isGranted('admin.access'))) {
            throw $this->createNotFoundException('Conseil des ministres introuvable.');
        }

        foreach ($council->getAppointments() as $appointment) {
            if ($appointment->getId() === $id && $appointment->getBio()) {
                // Adresse canonique « id-nom » : l'ancienne (« 12 » seul, ou nom modifié depuis) y redirige.
                if ($ref !== $appointment->getRef()) {
                    return $this->redirectToRoute('app_council_appointment', ['slug' => $council->getSlug(), 'ref' => $appointment->getRef()], Response::HTTP_MOVED_PERMANENTLY);
                }

                return $this->render('council/appointment.html.twig', [
                    'council' => $council,
                    'appointment' => $appointment,
                ]);
            }
        }

        throw $this->createNotFoundException('Nomination introuvable.');
    }

    /**
     * Same preview rule as App\Controller\RecapController: a draft renders
     * identically, but only to a logged-in editor.
     */
    #[Route('/conseil-des-ministres/{slug}', name: 'app_council_show', methods: ['GET'])]
    public function show(string $slug): Response
    {
        $council = $this->councilRepository->findOneBy(['slug' => $slug]);

        if (!$council || (!$council->isPublished() && !$this->isGranted('admin.access'))) {
            throw $this->createNotFoundException('Conseil des ministres introuvable.');
        }

        return $this->render('council/show.html.twig', [
            'council' => $council,
            'articles' => $council->isPublished() ? $council->getPublishedArticles() : $council->getArticles(),
        ]);
    }
}
