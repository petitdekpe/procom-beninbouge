<?php

namespace App\Controller\Api\Mobile;

use App\Entity\Category;
use App\Entity\Enum\ActivityAction;
use App\Entity\Enum\ArticleStatus;
use App\Entity\Recap;
use App\Repository\RecapRepository;
use App\Service\ActivityLogger;
use App\Service\EditorProfileProvisioner;
use App\Service\Mobile\RequestKeys;
use App\Service\RecapSaver;
use App\Service\VideoUploader;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Récaps dans l'application mobile. Tout le monde voit les récaps publiés ;
 * les brouillons, l'envoi et la publication demandent « recaps.manage »,
 * comme au back-office.
 */
#[Route('/api/mobile/v1/recaps')]
final class RecapController extends AbstractMobileController
{
    private const PER_PAGE = 10;

    public function __construct(
        private RecapRepository $recapRepository,
        private EntityManagerInterface $entityManager,
        private RecapSaver $recapSaver,
        private ActivityLogger $activityLogger,
    ) {
    }

    #[Route('', name: 'mobile_recap_index', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        $page = max(1, $request->query->getInt('page', 1));
        $criteria = $this->isGranted('recaps.manage') ? [] : ['status' => ArticleStatus::Published];
        $recaps = $this->recapRepository->findBy($criteria, ['id' => 'DESC'], self::PER_PAGE + 1, ($page - 1) * self::PER_PAGE);

        return $this->json([
            'items' => array_map($this->recap(...), \array_slice($recaps, 0, self::PER_PAGE)),
            'hasMore' => \count($recaps) > self::PER_PAGE,
        ]);
    }

    /** Envoi multipart : la vidéo dans « video », les champs dans « data ». */
    #[IsGranted('recaps.manage')]
    #[Route('', name: 'mobile_recap_create', methods: ['POST'])]
    public function create(
        Request $request,
        RequestKeys $keys,
        VideoUploader $videoUploader,
        ValidatorInterface $validator,
        EditorProfileProvisioner $profiles,
    ): JsonResponse {
        // Au-delà de la limite de PHP, la demande arrive entièrement vide.
        $file = $request->files->get('video');
        if (!$file instanceof UploadedFile) {
            return $this->error('Aucune vidéo reçue. Vérifiez qu\'elle ne dépasse pas 50 Mo.', 400);
        }

        $user = $this->currentUser();
        $data = $this->payload($request);
        $clientId = (string) ($data['clientId'] ?? '');

        $existing = $keys->existing($user, $clientId, 'recap', Recap::class);
        if (null !== $existing) {
            return $this->json(['recap' => $this->recap($existing)]);
        }

        $violations = $validator->validate($file, new File(
            maxSize: '50M',
            mimeTypes: ['video/mp4', 'video/webm', 'video/quicktime', 'video/x-m4v'],
            mimeTypesMessage: 'Veuillez envoyer une vidéo MP4 ou WebM.',
        ));
        if (\count($violations) > 0) {
            return $this->error((string) $violations[0]->getMessage(), 422);
        }

        $title = trim((string) ($data['title'] ?? ''));
        if ('' === $title || mb_strlen($title) > 255) {
            return $this->error('Donnez un titre au récap (255 caractères au plus).', 422, ['title' => 'Titre obligatoire.']);
        }
        $text = trim((string) ($data['text'] ?? ''));

        $recap = (new Recap())
            ->setTitle($title)
            ->setContent($this->paragraphs('' === $text ? $title : $text))
            ->setStatus(true === ($data['publish'] ?? null) ? ArticleStatus::Published : ArticleStatus::Draft)
            ->setAuthor($profiles->ensureProfile($user));
        if (null !== ($data['categoryId'] ?? null)) {
            $recap->setCategory($this->entityManager->getRepository(Category::class)->find((int) $data['categoryId']));
        }

        try {
            $recap->setVideoUrl($videoUploader->upload($file));
        } catch (FileException $e) {
            return $this->error($e->getMessage(), 422);
        }
        $this->recapSaver->prepare($recap);

        $this->entityManager->wrapInTransaction(function () use ($recap, $keys, $user, $clientId): void {
            $this->entityManager->persist($recap);
            $this->entityManager->flush();
            $keys->remember($user, $clientId, 'recap', (int) $recap->getId());
        });
        $this->activityLogger->log(ActivityAction::Publication, 'Recap', $recap->getId(), 'status='.$recap->getStatus()->value);

        return $this->json(['recap' => $this->recap($recap)], 201);
    }

    /** L'état voulu est envoyé explicitement : renvoyer la demande ne l'inverse pas. */
    #[IsGranted('recaps.manage')]
    #[Route('/{id}/published', name: 'mobile_recap_published', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function setPublished(Request $request, Recap $recap): JsonResponse
    {
        $published = $this->payload($request)['published'] ?? null;
        if (!\is_bool($published)) {
            return $this->error('Indiquez l\'état voulu (published).', 400);
        }

        if ($recap->isPublished() !== $published) {
            $recap->setStatus($published ? ArticleStatus::Published : ArticleStatus::Draft);
            $this->recapSaver->prepare($recap);
            $this->entityManager->flush();
            $this->activityLogger->log(ActivityAction::Moderation, 'Recap', $recap->getId(), 'status='.$recap->getStatus()->value);
        }

        return $this->json(['recap' => $this->recap($recap)]);
    }

    /** La légende saisie sur le téléphone est du texte simple. */
    private function paragraphs(string $text): string
    {
        $lines = array_filter(array_map('trim', preg_split('/\R/u', $text) ?: []), static fn (string $line) => '' !== $line);

        return implode('', array_map(static fn (string $line) => '<p>'.htmlspecialchars($line, \ENT_QUOTES).'</p>', $lines));
    }

    /** @return array<string, mixed> */
    private function recap(Recap $recap): array
    {
        $author = $recap->getAuthor();
        $text = str_replace(['</p>', '<br>', '<br/>', '<br />'], "\n", (string) $recap->getContent());

        return [
            'id' => $recap->getId(),
            'title' => $recap->getTitle(),
            'text' => trim(html_entity_decode(strip_tags($text), \ENT_QUOTES | \ENT_HTML5)),
            'status' => $recap->getStatus()->value,
            'category' => $recap->getCategory()?->getName(),
            'author' => $author ? trim($author->getFirstName().' '.$author->getLastName()) : null,
            'coverImage' => $recap->getThumbnail(),
            'videoUrl' => $recap->getVideoFileUrl(),
            'youtubeId' => $recap->getVideoYoutubeId(),
            'date' => $this->date($recap->getPublishedAt() ?? $recap->getCreatedAt()),
            'path' => $recap->isPublished() ? '/recap/'.$recap->getSlug() : null,
        ];
    }
}
