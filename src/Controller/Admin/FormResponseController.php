<?php

namespace App\Controller\Admin;

use App\Entity\Enum\ActivityAction;
use App\Entity\Enum\ContactStatus;
use App\Entity\OnePage;
use App\Entity\OnePageSubmission;
use App\Repository\OnePageRepository;
use App\Repository\OnePageSubmissionRepository;
use App\Service\ActivityLogger;
use App\Service\FormResponsePdf;
use App\Service\FormResponseSpreadsheet;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Réponses aux formulaires des one-pages, page par page, avec export Excel et PDF.
 * Même droit d'accès que « Messages » : elles contiennent des coordonnées.
 */
#[IsGranted('contact.manage')]
#[Route('/admin/reponses')]
final class FormResponseController extends AbstractController
{
    public function __construct(
        private OnePageSubmissionRepository $submissionRepository,
        private EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('', name: 'admin_form_response_index', methods: ['GET'])]
    public function index(OnePageRepository $onePageRepository): Response
    {
        $counts = $this->submissionRepository->countByPageAndStatus();

        return $this->render('admin/form_response/index.html.twig', [
            'onepages' => array_filter(
                $onePageRepository->findBy([], ['id' => 'DESC']),
                static fn (OnePage $page): bool => [] !== $page->getFormFields() || isset($counts[$page->getId()]),
            ),
            'counts' => $counts,
        ]);
    }

    #[Route('/{id}', name: 'admin_form_response_show', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(Request $request, OnePage $page): Response
    {
        $status = ContactStatus::tryFrom($request->query->getString('statut'));
        $submissions = $this->submissionRepository->findForPage($page, $status);

        return $this->render('admin/form_response/show.html.twig', [
            'onepage' => $page,
            'submissions' => $submissions,
            'columns' => $this->columns($page, $submissions),
            'status' => $status,
            'statuses' => ContactStatus::cases(),
            'counts' => $this->submissionRepository->countByPageAndStatus()[$page->getId()] ?? [],
        ]);
    }

    /** Les réponses affichées (même filtre), en Excel. */
    #[Route('/{id}/export.xlsx', name: 'admin_form_response_export', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function export(Request $request, OnePage $page, FormResponseSpreadsheet $spreadsheet): Response
    {
        $submissions = $this->submissionRepository->findForPage($page, ContactStatus::tryFrom($request->query->getString('statut')));
        $columns = $this->columns($page, $submissions);

        $content = $spreadsheet->render(
            (string) $page->getTitle(),
            ['Date', ...array_values($columns), 'Statut'],
            array_map(static fn (OnePageSubmission $submission): array => [
                $submission->getCreatedAt()->format('d/m/Y H:i'),
                ...array_map(static fn (string $name): string => $submission->getAnswers()[$name] ?? '', array_keys($columns)),
                $submission->getStatus()->label(),
            ], $submissions),
        );

        return new Response($content, Response::HTTP_OK, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, \sprintf('reponses-%s-%s.xlsx', $page->getSlug(), date('Y-m-d'))),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** Les réponses affichées (même filtre), en PDF : paysage si le tableau est trop large. */
    #[Route('/{id}/export.pdf', name: 'admin_form_response_export_pdf', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function exportPdf(Request $request, OnePage $page, FormResponsePdf $pdf): Response
    {
        $status = ContactStatus::tryFrom($request->query->getString('statut'));
        $submissions = $this->submissionRepository->findForPage($page, $status);

        $content = $pdf->render($page, $this->columns($page, $submissions), $submissions, $status, new \DateTimeImmutable());

        return new Response($content, Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, \sprintf('reponses-%s-%s.pdf', $page->getSlug(), date('Y-m-d'))),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    #[Route('/reponse/{id}/status',name: 'admin_form_response_status', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function status(Request $request, OnePageSubmission $submission): Response
    {
        $status = ContactStatus::tryFrom($request->request->getString('status'));
        if (null !== $status && $this->isCsrfTokenValid('submit', $request->request->getString('_token'))) {
            $submission->setStatus($status);
            $this->entityManager->flush();

            $this->addFlash('success', \sprintf('Réponse qualifiée « %s ».', $status->label()));
        }

        return $this->backToList($request, $submission);
    }

    #[Route('/reponse/{id}/delete', name: 'admin_form_response_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(Request $request, OnePageSubmission $submission, ActivityLogger $activityLogger): Response
    {
        if ($this->isCsrfTokenValid('submit', $request->request->getString('_token'))) {
            $id = $submission->getId();
            $this->entityManager->remove($submission);
            $this->entityManager->flush();
            $activityLogger->log(ActivityAction::Deletion, 'OnePageSubmission', $id);

            $this->addFlash('success', 'Réponse supprimée.');
        }

        return $this->backToList($request, $submission);
    }

    private function backToList(Request $request, OnePageSubmission $submission): Response
    {
        return $this->redirectToRoute('admin_form_response_show', [
            'id' => $submission->getOnePage()->getId(),
            'statut' => $request->query->get('statut'),
        ]);
    }

    /**
     * Champs déclarés, puis ceux retirés depuis mais présents dans d'anciennes
     * réponses (affichés par leur nom), pour ne rien masquer.
     *
     * @param list<OnePageSubmission> $submissions
     *
     * @return array<string, string> nom du champ => titre de colonne
     */
    private function columns(OnePage $page, array $submissions): array
    {
        $columns = array_column($page->getFormFields(), 'label', 'name');
        foreach ($submissions as $submission) {
            foreach (array_keys($submission->getAnswers()) as $name) {
                $columns[$name] ??= $name;
            }
        }

        return $columns;
    }
}
