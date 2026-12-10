<?php

namespace App\Controller\Admin;

use App\Entity\RedirectLink;
use App\Form\RedirectLinkAdminType;
use App\Repository\RedirectLinkRepository;
use App\Service\RedirectLinkSlugger;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Liens redirigés : chaque lien a un nom, une destination et une adresse
 * courte /liens/{slug}, à coller n'importe où (article, réseaux, newsletter…).
 * Les clics sont comptés comme les téléchargements des documents.
 */
#[IsGranted('media.manage')]
#[Route('/admin/liens')]
final class RedirectLinkController extends AbstractController
{
    public function __construct(
        private RedirectLinkRepository $linkRepository,
        private RedirectLinkSlugger $slugger,
        private EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('', name: 'admin_link_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $sort = 'clics' === $request->query->get('tri') ? 'clicks' : 'recent';

        return $this->render('admin/link/index.html.twig', [
            'links' => $this->linkRepository->findBy([], 'clicks' === $sort
                ? ['clickCount' => 'DESC', 'id' => 'DESC']
                : ['id' => 'DESC']),
            'sort' => $sort,
        ]);
    }

    #[Route('/new', name: 'admin_link_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $link = new RedirectLink();
        $form = $this->createForm(RedirectLinkAdminType::class, $link, ['is_new' => true]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $requested = $this->slugger->normalize(trim((string) $form->get('slug')->getData()));

            if ('' !== $requested && $this->slugger->isTaken($requested)) {
                $form->get('slug')->addError(new FormError('Cette fin de lien est déjà utilisée.'));
            } else {
                $this->slugger->assign($link, $requested);
                $this->entityManager->persist($link);
                $this->entityManager->flush();

                $this->addFlash('success', 'Lien créé. Copiez son adresse courte dans la liste ci-dessous.');

                return $this->redirectToRoute('admin_link_index');
            }
        }

        return $this->render('admin/link/new.html.twig', [
            'link' => $link,
            'form' => $form,
        ]);
    }

    #[Route('/{id}/edit', name: 'admin_link_edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function edit(Request $request, RedirectLink $link): Response
    {
        $form = $this->createForm(RedirectLinkAdminType::class, $link);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->entityManager->flush();

            $this->addFlash('success', 'Lien mis à jour.');

            return $this->redirectToRoute('admin_link_index');
        }

        return $this->render('admin/link/edit.html.twig', [
            'link' => $link,
            'form' => $form,
        ]);
    }

    #[Route('/{id}/delete', name: 'admin_link_delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(Request $request, RedirectLink $link): Response
    {
        if ($this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            $this->entityManager->remove($link);
            $this->entityManager->flush();

            $this->addFlash('success', 'Lien supprimé.');
        }

        return $this->redirectToRoute('admin_link_index');
    }
}
