<?php

namespace App\Controller\Admin;

use App\Entity\OnePage;
use App\Form\OnePageAdminType;
use App\Repository\OnePageRepository;
use App\Repository\OnePageSubmissionRepository;
use App\Service\ImageUploader;
use App\Service\SeoMetadataGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * One-pages en HTML, CSS et JavaScript, et les deux logos à côté du menu qui
 * y mènent. Droit d'accès propre, voir App\Security\Permission::OnePagesManage.
 */
#[IsGranted('onepages.manage')]
#[Route('/admin/onepages')]
final class OnePageController extends AbstractController
{
    public function __construct(
        private OnePageRepository $onePageRepository,
        private EntityManagerInterface $entityManager,
        private ImageUploader $imageUploader,
        private SeoMetadataGenerator $seo,
        private RouterInterface $router,
    ) {
    }

    #[Route('', name: 'admin_onepage_index', methods: ['GET'])]
    public function index(OnePageSubmissionRepository $submissionRepository): Response
    {
        return $this->render('admin/onepage/index.html.twig', [
            'onepages' => $this->onePageRepository->findBy([], ['id' => 'DESC']),
            'responses' => $submissionRepository->countByPageAndStatus(),
        ]);
    }

    #[Route('/new', name: 'admin_onepage_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        // Un exemple à remplacer, plutôt que deux champs de code vides.
        $page = (new OnePage())
            ->setHtml($this->renderView('admin/onepage/_starter.html.twig'))
            ->setCss($this->renderView('admin/onepage/_starter.css.twig'));

        return $this->handleForm($request, $page, 'admin/onepage/new.html.twig');
    }

    #[Route('/{id}/edit', name: 'admin_onepage_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(Request $request, OnePage $page): Response
    {
        return $this->handleForm($request, $page, 'admin/onepage/edit.html.twig');
    }

    #[Route('/{id}/delete', name: 'admin_onepage_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(Request $request, OnePage $page): Response
    {
        if ($this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            $files = [$page->getLogo(), $page->getLogoStill()];
            $this->entityManager->remove($page);
            $this->entityManager->flush();
            array_map($this->imageUploader->remove(...), $files);

            $this->addFlash('success', 'One-page supprimée.');
        }

        return $this->redirectToRoute('admin_onepage_index');
    }

    private function handleForm(Request $request, OnePage $page, string $template): Response
    {
        // Titre de la page enregistrée : celui du formulaire peut être refusé (vide, trop long).
        $savedTitle = $page->getTitle();
        $form = $this->createForm(OnePageAdminType::class, $page);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && $this->applySlug($form, $page)) {
            $oldFiles = [$page->getLogo(), $page->getLogoStill()];

            if ($this->storeLogo($form, $page)) {
                $replaced = $this->releaseHeaderSlot($page);
                $this->entityManager->persist($page);
                $this->entityManager->flush();

                // L'ancien logo part une fois le nouveau enregistré.
                if ($oldFiles[0] !== $page->getLogo()) {
                    array_map($this->imageUploader->remove(...), $oldFiles);
                }

                $this->addFlash('success', 'One-page enregistrée.');
                foreach ($replaced as $other) {
                    $this->addFlash('success', \sprintf('Elle remplace « %s » à côté du menu. Cette page reste en ligne, sans logo dans l\'en-tête.', $other->getTitle()));
                }

                return $this->redirectToRoute('admin_onepage_edit', ['id' => $page->getId()]);
            }
        }

        return $this->render($template, [
            'onepage' => $page,
            'savedTitle' => $savedTitle,
            'form' => $form,
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /** Adresse choisie (mise au format, refusée si elle est prise) ou tirée du titre. */
    private function applySlug(FormInterface $form, OnePage $page): bool
    {
        $isTaken = fn (string $slug): bool => $this->isReserved($slug) || !\in_array($this->onePageRepository->findOneBy(['slug' => $slug]), [null, $page], true);

        $requested = $this->seo->slugify((string) $page->getSlug());
        if ('' === $requested) {
            $base = $this->seo->slugify((string) $page->getTitle());
            // Tout ce qui commence par « admin » demande une connexion (security.yaml).
            $base = str_starts_with($base, 'admin') ? 'page-'.$base : $base;
            $page->setSlug($this->seo->uniqueSlug('' !== $base ? $base : 'onepage', $isTaken));

            return true;
        }

        if ($isTaken($requested)) {
            $form->get('slug')->addError(new FormError('Cette adresse est déjà utilisée par une page du site ou une autre one-page.'));

            return false;
        }
        $page->setSlug($requested);

        return true;
    }

    /** Les one-pages sont à la racine : leur adresse ne doit être ni celle d'une page du site, ni un dossier de public/. */
    private function isReserved(string $slug): bool
    {
        if (str_starts_with($slug, 'admin') || \in_array($slug, ['i', 'assets', 'build', 'bundles', 'images', 'redaction', 'uploads'], true)) {
            return true;
        }

        $context = $this->router->getContext();
        $this->router->setContext((clone $context)->setMethod('GET'));
        try {
            return 'app_onepage_show' !== $this->router->match('/'.$slug)['_route'];
        } catch (RoutingException) {
            return true;
        } finally {
            $this->router->setContext($context);
        }
    }

    private function storeLogo(FormInterface $form, OnePage $page): bool
    {
        $file = $form->get('logoFile')->getData();

        if (!$file instanceof UploadedFile) {
            if ($page->isPublished() && null !== $page->getHeaderSlot() && null === $page->getLogo()) {
                $form->get('logoFile')->addError(new FormError('Ajoutez un logo pour afficher cette one-page à côté du menu.'));

                return false;
            }

            return true;
        }

        try {
            $page->setLogo($this->imageUploader->uploadLogo($file));
        } catch (FileException $e) {
            $form->get('logoFile')->addError(new FormError($e->getMessage()));

            return false;
        }

        return true;
    }

    /**
     * Une place n'a qu'un logo. Seule une page publiée la prend : un brouillon
     * peut la réserver sans retirer du site le logo en ligne.
     *
     * @return list<OnePage> les one-pages qui perdent leur place
     */
    private function releaseHeaderSlot(OnePage $page): array
    {
        if (!$page->isPublished() || null === $page->getHeaderSlot()) {
            return [];
        }

        $replaced = [];
        foreach ($this->onePageRepository->findBy(['headerSlot' => $page->getHeaderSlot(), 'published' => true]) as $other) {
            if ($other !== $page) {
                $other->setHeaderSlot(null);
                $replaced[] = $other;
            }
        }

        return $replaced;
    }
}
