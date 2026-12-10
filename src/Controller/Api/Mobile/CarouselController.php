<?php

namespace App\Controller\Api\Mobile;

use App\Entity\Carousel;
use App\Entity\CarouselSlide;
use App\Entity\Category;
use App\Entity\Enum\ActivityAction;
use App\Entity\Enum\ArticleStatus;
use App\Entity\Enum\CarouselFormat;
use App\Repository\CarouselRepository;
use App\Service\ActivityLogger;
use App\Service\CarouselSaver;
use App\Service\EditorProfileProvisioner;
use App\Service\ImageUploader;
use App\Service\Mobile\RequestKeys;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints\Image;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Carrousels dans l'application mobile. Tout le monde voit les carrousels
 * publiés ; les brouillons, l'envoi et la publication demandent
 * « recaps.manage », comme au back-office (voir Admin\CarouselController).
 */
#[Route('/api/mobile/v1/carousels')]
final class CarouselController extends AbstractMobileController
{
    private const PER_PAGE = 10;
    private const MIN_SLIDES = 2;
    private const IMAGE_MAX_SIDE = 1350;

    public function __construct(
        private CarouselRepository $carouselRepository,
        private EntityManagerInterface $entityManager,
        private CarouselSaver $carouselSaver,
        private ActivityLogger $activityLogger,
    ) {
    }

    #[Route('', name: 'mobile_carousel_index', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        $page = max(1, $request->query->getInt('page', 1));
        $criteria = $this->isGranted('recaps.manage') ? [] : ['status' => ArticleStatus::Published];
        $carousels = $this->carouselRepository->findBy($criteria, ['id' => 'DESC'], self::PER_PAGE + 1, ($page - 1) * self::PER_PAGE);

        return $this->json([
            'items' => array_map($this->carousel(...), \array_slice($carousels, 0, self::PER_PAGE)),
            'hasMore' => \count($carousels) > self::PER_PAGE,
        ]);
    }

    #[Route('/{id}', name: 'mobile_carousel_show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(Carousel $carousel): JsonResponse
    {
        if (!$carousel->isPublished() && !$this->isGranted('recaps.manage')) {
            return $this->error('Carrousel introuvable.', 404);
        }

        return $this->json(['carousel' => $this->carousel($carousel)]);
    }

    /** Envoi multipart : les images dans « images[] » (dans l'ordre), les champs dans « data ». */
    #[IsGranted('recaps.manage')]
    #[Route('', name: 'mobile_carousel_create', methods: ['POST'])]
    public function create(
        Request $request,
        RequestKeys $keys,
        ImageUploader $imageUploader,
        ValidatorInterface $validator,
        EditorProfileProvisioner $profiles,
    ): JsonResponse {
        $user = $this->currentUser();
        $data = $this->payload($request);
        $clientId = (string) ($data['clientId'] ?? '');

        $existing = $keys->existing($user, $clientId, 'carousel', Carousel::class);
        if (null !== $existing) {
            return $this->json(['carousel' => $this->carousel($existing)]);
        }

        // Au-delà de la limite de PHP, la demande arrive entièrement vide.
        $files = array_values(array_filter(
            (array) $request->files->get('images'),
            static fn (mixed $file): bool => $file instanceof UploadedFile,
        ));
        if (\count($files) < self::MIN_SLIDES) {
            return $this->error(\sprintf('Un carrousel a besoin d\'au moins %d images. Vérifiez qu\'elles ne dépassent pas la taille permise.', self::MIN_SLIDES), 400);
        }
        if (\count($files) > Carousel::MAX_SLIDES) {
            return $this->error(\sprintf('Un carrousel ne peut pas dépasser %d images.', Carousel::MAX_SLIDES), 422);
        }

        $image = new Image(
            maxSize: '5M',
            maxPixels: 25_000_000,
            mimeTypes: ['image/jpeg', 'image/png', 'image/webp', 'image/gif'],
            mimeTypesMessage: 'Veuillez envoyer des images JPEG, PNG, WebP ou GIF.',
            maxPixelsMessage: 'Une image est trop grande ({{ pixels }} pixels, {{ max_pixels }} maximum).',
        );
        foreach ($files as $file) {
            $violations = $validator->validate($file, $image);
            if (\count($violations) > 0) {
                return $this->error((string) $violations[0]->getMessage(), 422);
            }
        }

        $title = trim((string) ($data['title'] ?? ''));
        if ('' === $title || mb_strlen($title) > 255) {
            return $this->error('Donnez un titre au carrousel (255 caractères au plus).', 422, ['title' => 'Titre obligatoire.']);
        }
        $text = trim((string) ($data['text'] ?? ''));

        $carousel = (new Carousel())
            ->setTitle($title)
            ->setContent('' === $text ? null : $this->paragraphs($text))
            ->setFormat(CarouselFormat::tryFrom((string) ($data['format'] ?? '')) ?? CarouselFormat::Portrait)
            ->setStatus(true === ($data['publish'] ?? null) ? ArticleStatus::Published : ArticleStatus::Draft)
            ->setAuthor($profiles->ensureProfile($user));
        if (null !== ($data['categoryId'] ?? null)) {
            $carousel->setCategory($this->entityManager->getRepository(Category::class)->find((int) $data['categoryId']));
        }

        $stored = [];
        try {
            foreach ($files as $rank => $file) {
                $url = $imageUploader->uploadPhoto($file, self::IMAGE_MAX_SIDE);
                $stored[] = $url;
                $carousel->addSlide((new CarouselSlide())->setImage($url)->setSortOrder($rank));
            }
            $this->carouselSaver->prepare($carousel);

            $this->entityManager->wrapInTransaction(function () use ($carousel, $keys, $user, $clientId): void {
                $this->entityManager->persist($carousel);
                $this->entityManager->flush();
                $keys->remember($user, $clientId, 'carousel', (int) $carousel->getId());
            });
        } catch (FileException $e) {
            foreach ($stored as $url) {
                $imageUploader->remove($url);
            }

            return $this->error($e->getMessage(), 422);
        }
        $this->activityLogger->log(ActivityAction::Publication, 'Carousel', $carousel->getId(), 'status='.$carousel->getStatus()->value);

        return $this->json(['carousel' => $this->carousel($carousel)], 201);
    }

    /** L'état voulu est envoyé explicitement : renvoyer la demande ne l'inverse pas. */
    #[IsGranted('recaps.manage')]
    #[Route('/{id}/published', name: 'mobile_carousel_published', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function setPublished(Request $request, Carousel $carousel): JsonResponse
    {
        $published = $this->payload($request)['published'] ?? null;
        if (!\is_bool($published)) {
            return $this->error('Indiquez l\'état voulu (published).', 400);
        }

        if ($carousel->isPublished() !== $published) {
            $carousel->setStatus($published ? ArticleStatus::Published : ArticleStatus::Draft);
            $this->carouselSaver->prepare($carousel);
            $this->entityManager->flush();
            $this->activityLogger->log(ActivityAction::Moderation, 'Carousel', $carousel->getId(), 'status='.$carousel->getStatus()->value);
        }

        return $this->json(['carousel' => $this->carousel($carousel)]);
    }

    /** La légende saisie sur le téléphone est du texte simple. */
    private function paragraphs(string $text): string
    {
        $lines = array_filter(array_map('trim', preg_split('/\R/u', $text) ?: []), static fn (string $line) => '' !== $line);

        return implode('', array_map(static fn (string $line) => '<p>'.htmlspecialchars($line, \ENT_QUOTES).'</p>', $lines));
    }

    /** @return array<string, mixed> */
    private function carousel(Carousel $carousel): array
    {
        $author = $carousel->getAuthor();
        $text = str_replace(['</p>', '<br>', '<br/>', '<br />'], "\n", (string) $carousel->getContent());

        return [
            'id' => $carousel->getId(),
            'title' => $carousel->getTitle(),
            'text' => trim(html_entity_decode(strip_tags($text), \ENT_QUOTES | \ENT_HTML5)),
            'status' => $carousel->getStatus()->value,
            'format' => $carousel->getFormat()->value,
            'category' => $carousel->getCategory()?->getName(),
            'author' => $author ? trim($author->getFirstName().' '.$author->getLastName()) : null,
            'coverImage' => $carousel->getThumbnail(),
            'images' => $carousel->getImageUrls(),
            'date' => $this->date($carousel->getPublishedAt() ?? $carousel->getCreatedAt()),
            'path' => $carousel->isPublished() ? '/carrousel/'.$carousel->getSlug() : null,
        ];
    }
}
