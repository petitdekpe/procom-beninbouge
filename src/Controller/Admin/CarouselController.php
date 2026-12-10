<?php

namespace App\Controller\Admin;

use App\Entity\Carousel;
use App\Entity\CarouselSlide;
use App\Form\CarouselAdminType;
use App\Repository\CarouselRepository;
use App\Service\CarouselSaver;
use App\Service\ImageUploader;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Carrousels : séries d'images à faire défiler, avec leur légende. Un CRUD
 * simple, sans le workflow éditorial des articles (brouillon ou publié,
 * c'est tout). Même droit d'accès que les récaps (« recaps.manage »).
 */
#[IsGranted('recaps.manage')]
#[Route('/admin/carrousels')]
final class CarouselController extends AbstractController
{
    /** Un carrousel a besoin d'au moins deux images pour défiler. */
    private const MIN_SLIDES = 2;

    /** Plus grand côté d'une image : de quoi garder un visuel 1080 × 1350 intact. */
    private const IMAGE_MAX_SIDE = 1350;

    public function __construct(
        private CarouselRepository $carouselRepository,
        private EntityManagerInterface $entityManager,
        private ImageUploader $imageUploader,
        private CarouselSaver $carouselSaver,
    ) {
    }

    #[Route('', name: 'admin_carousel_index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('admin/carousel/index.html.twig', [
            'carousels' => $this->carouselRepository->findBy([], ['id' => 'DESC']),
        ]);
    }

    #[Route('/new', name: 'admin_carousel_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $carousel = new Carousel();
        $form = $this->createForm(CarouselAdminType::class, $carousel);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && null !== $this->storeNewImages($carousel, $form)) {
            $this->carouselSaver->prepare($carousel);

            $this->entityManager->persist($carousel);
            $this->entityManager->flush();

            $this->addFlash('success', 'Carrousel créé.');

            return $this->redirectToRoute('admin_carousel_index');
        }

        return $this->render('admin/carousel/new.html.twig', [
            'carousel' => $carousel,
            'form' => $form,
        ]);
    }

    #[Route('/{id}/edit', name: 'admin_carousel_edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function edit(Request $request, Carousel $carousel): Response
    {
        $before = $carousel->getSlides()->toArray();

        $form = $this->createForm(CarouselAdminType::class, $carousel);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && null !== $this->storeNewImages($carousel, $form)) {
            $this->carouselSaver->prepare($carousel);

            $this->entityManager->flush();

            // Images retirées du formulaire : leurs fichiers partent une fois l'enregistrement fait.
            foreach ($before as $slide) {
                if (!$carousel->getSlides()->contains($slide)) {
                    $this->imageUploader->remove($slide->getImage());
                }
            }

            $this->addFlash('success', 'Carrousel mis à jour.');

            return $this->redirectToRoute('admin_carousel_index');
        }

        return $this->render('admin/carousel/edit.html.twig', [
            'carousel' => $carousel,
            'form' => $form,
        ]);
    }

    #[Route('/{id}/delete', name: 'admin_carousel_delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(Request $request, Carousel $carousel): Response
    {
        if ($this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            $images = $carousel->getImageUrls();

            $this->entityManager->remove($carousel);
            $this->entityManager->flush();

            foreach ($images as $image) {
                $this->imageUploader->remove($image);
            }

            $this->addFlash('success', 'Carrousel supprimé.');
        }

        return $this->redirectToRoute('admin_carousel_index');
    }

    /**
     * Checks the number of images (kept ones + new ones), then stores the new
     * images and appends them to the carousel, in the order they were chosen.
     * Returns the number of images added, or null — with an error on the form,
     * which is then shown again — when the carousel can't be saved as is.
     * Nothing is written to disk before the count is known to be right, and a
     * failure halfway through removes what that request had already written.
     */
    private function storeNewImages(Carousel $carousel, FormInterface $form): ?int
    {
        $files = array_values(array_filter(
            (array) $form->get('newImages')->getData(),
            static fn (mixed $file): bool => $file instanceof UploadedFile,
        ));

        $total = $carousel->getSlides()->count() + \count($files);
        if ($total < self::MIN_SLIDES) {
            $form->get('newImages')->addError(new FormError(\sprintf('Un carrousel a besoin d\'au moins %d images.', self::MIN_SLIDES)));

            return null;
        }
        if ($total > Carousel::MAX_SLIDES) {
            $form->get('newImages')->addError(new FormError(\sprintf('Un carrousel ne peut pas dépasser %d images (il y en aurait %d).', Carousel::MAX_SLIDES, $total)));

            return null;
        }

        $rank = array_reduce(
            $carousel->getSlides()->toArray(),
            static fn (int $max, CarouselSlide $slide): int => max($max, $slide->getSortOrder()),
            -1,
        ) + 1;

        $stored = [];
        try {
            foreach ($files as $file) {
                $stored[] = $this->imageUploader->uploadPhoto($file, self::IMAGE_MAX_SIDE);
            }
        } catch (FileException $e) {
            foreach ($stored as $url) {
                $this->imageUploader->remove($url);
            }
            $form->get('newImages')->addError(new FormError($e->getMessage()));

            return null;
        }

        foreach ($stored as $url) {
            $carousel->addSlide((new CarouselSlide())->setImage($url)->setSortOrder($rank++));
        }

        return \count($stored);
    }
}
