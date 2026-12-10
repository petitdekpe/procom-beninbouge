<?php

namespace App\Controller\Admin;

use App\Entity\BillingRequest;
use App\Entity\Enum\ActivityAction;
use App\Entity\Enum\ContactStatus;
use App\Repository\BillingRequestRepository;
use App\Service\ActivityLogger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Demandes de devis envoyées depuis la page « Facturation »
 * (App\Controller\BillingController) : prestations choisies, tarif pratiqué
 * et prix proposé par le client, à lire avant de le rappeler. Réservé,
 * comme les messages « Nous joindre », à ceux qui peuvent voir des
 * coordonnées de visiteurs.
 */
#[IsGranted('contact.manage')]
#[Route('/admin/devis')]
final class BillingRequestController extends AbstractController
{
    public function __construct(
        private BillingRequestRepository $billingRequestRepository,
        private EntityManagerInterface $entityManager,
        private ActivityLogger $activityLogger,
    ) {
    }

    #[Route('', name: 'admin_billing_request_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $view = match ($request->query->get('filter')) {
            'all' => BillingRequestRepository::VIEW_ALL,
            'spam' => BillingRequestRepository::VIEW_SPAM,
            default => BillingRequestRepository::VIEW_UNREAD,
        };

        return $this->render('admin/billing_request/index.html.twig', [
            'requests' => $this->billingRequestRepository->findForAdmin($view),
            'view' => $view,
            'filter' => BillingRequestRepository::VIEW_UNREAD === $view ? null : $view,
            'unreadCount' => $this->billingRequestRepository->countUnread(),
            'spamCount' => $this->billingRequestRepository->countSpam(),
            'statuses' => ContactStatus::cases(),
        ]);
    }

    #[Route('/{id}/toggle-read', name: 'admin_billing_request_toggle_read', methods: ['POST'])]
    public function toggleRead(Request $request, BillingRequest $billingRequest): Response
    {
        if ($this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            $billingRequest->setIsRead(!$billingRequest->isRead());
            $this->entityManager->flush();

            $this->addFlash('success', $billingRequest->isRead() ? 'Demande marquée comme lue.' : 'Demande marquée comme non lue.');
        }

        return $this->redirectToRoute('admin_billing_request_index', ['filter' => $request->query->get('filter')]);
    }

    /** Qualifie la demande ; sortir de « spam » la remet dans la boîte de réception. */
    #[Route('/{id}/status', name: 'admin_billing_request_status', methods: ['POST'])]
    public function status(Request $request, BillingRequest $billingRequest): Response
    {
        $status = ContactStatus::tryFrom((string) $request->request->get('status'));

        if (null !== $status && $this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            $billingRequest->setStatus($status);
            // Une demande prise en charge ou traitée a forcément été lue.
            if (\in_array($status, [ContactStatus::InProgress, ContactStatus::Done], true)) {
                $billingRequest->setIsRead(true);
            }
            $this->entityManager->flush();

            $this->addFlash('success', ContactStatus::Spam === $status
                ? 'Demande classée dans le spam.'
                : \sprintf('Demande qualifiée « %s ».', $status->label()));
        }

        return $this->redirectToRoute('admin_billing_request_index', ['filter' => $request->query->get('filter')]);
    }

    #[Route('/{id}/delete', name: 'admin_billing_request_delete', methods: ['POST'])]
    public function delete(Request $request, BillingRequest $billingRequest): Response
    {
        if ($this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            $id = $billingRequest->getId();
            $this->entityManager->remove($billingRequest);
            $this->entityManager->flush();
            $this->activityLogger->log(ActivityAction::Deletion, 'BillingRequest', $id);

            $this->addFlash('success', 'Demande supprimée.');
        }

        return $this->redirectToRoute('admin_billing_request_index', ['filter' => $request->query->get('filter')]);
    }
}
