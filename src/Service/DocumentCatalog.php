<?php

namespace App\Service;

use App\Entity\Enum\ArticleStatus;
use App\Repository\AnnouncementRepository;
use App\Repository\CouncilMeetingRepository;
use App\Repository\DocumentRepository;
use App\Repository\MediaRepository;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Tous les documents visibles sur le site, réunis pour la page publique
 * « Documenthèque » : la bibliothèque Admin > Documents (dont ceux des
 * Conseils des ministres), les documents joints aux annonces en ligne et
 * les médias PDF. Un fichier n'y apparaît que s'il est déjà public.
 *
 * @phpstan-type Entry array{
 *     name: string, url: string, extension: string, size: ?int, date: \DateTimeImmutable,
 *     group: string, context: ?array{label: string, url: string}
 * }
 */
final class DocumentCatalog
{
    public const GROUP_COUNCIL = 'conseil';
    public const GROUP_ANNOUNCEMENT = 'annonces';
    public const GROUP_OTHER = 'autres';

    public const GROUPS = [
        self::GROUP_COUNCIL => 'Conseil des ministres',
        self::GROUP_ANNOUNCEMENT => 'Annonces',
        self::GROUP_OTHER => 'Autres documents',
    ];

    public function __construct(
        private DocumentRepository $documentRepository,
        private CouncilMeetingRepository $councilRepository,
        private AnnouncementRepository $announcementRepository,
        private MediaRepository $mediaRepository,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * Du plus récent au plus ancien.
     *
     * @return list<Entry>
     */
    public function all(): array
    {
        $entries = [...$this->libraryEntries(), ...$this->announcementEntries(), ...$this->mediaEntries()];
        usort($entries, static fn (array $a, array $b) => [$b['date'], $a['name']] <=> [$a['date'], $b['name']]);

        return $entries;
    }

    /** @return list<Entry> */
    private function libraryEntries(): array
    {
        // Documents de conseil : datés et situés par le conseil publié.
        $councils = [];
        foreach ($this->councilRepository->findPublishedPage(1, 10000) as $council) {
            foreach ($council->getDownloads() as $download) {
                $councils[$download['document']->getId()] = $council;
            }
        }

        $entries = [];
        foreach ($this->documentRepository->findPublic() as $document) {
            $council = $councils[$document->getId()] ?? null;
            $context = null;

            if ($council) {
                $context = [
                    'label' => $council->getTitle(),
                    'url' => $this->urlGenerator->generate('app_council_show', ['slug' => $council->getSlug()]),
                ];
            } else {
                foreach ($document->getArticles() as $article) {
                    if (ArticleStatus::Published === $article->getStatus()) {
                        $context = [
                            'label' => $article->getTitle(),
                            'url' => $this->urlGenerator->generate('app_article_show', ['slug' => $article->getSlug()]),
                        ];
                        break;
                    }
                }
            }

            $entries[] = [
                'name' => (string) $document->getName(),
                'url' => $this->urlGenerator->generate('app_document_download', ['slug' => $document->getSlug()]),
                'extension' => $document->getExtension(),
                'size' => $document->getSize(),
                'date' => $council?->getMeetingDate() ?? $document->getCreatedAt(),
                'group' => $council ? self::GROUP_COUNCIL : self::GROUP_OTHER,
                'context' => $context,
            ];
        }

        return $entries;
    }

    /** @return list<Entry> */
    private function announcementEntries(): array
    {
        $entries = [];
        foreach ($this->announcementRepository->findOnlineWithDocument() as $announcement) {
            $entries[] = [
                'name' => (string) $announcement->getTitle(),
                'url' => $announcement->getDocument(),
                'extension' => (string) $announcement->getDocumentType(),
                'size' => null,
                'date' => $announcement->getStartsAt(),
                'group' => self::GROUP_ANNOUNCEMENT,
                'context' => [
                    'label' => 'Voir l’annonce',
                    'url' => $this->urlGenerator->generate('app_announcement_show', ['key' => $announcement->getPublicKey()]),
                ],
            ];
        }

        return $entries;
    }

    /** @return list<Entry> */
    private function mediaEntries(): array
    {
        $entries = [];
        foreach ($this->mediaRepository->findPublicDocuments() as $media) {
            $article = $media->getArticle();
            $path = (string) parse_url((string) $media->getDocumentUrl(), \PHP_URL_PATH);

            $entries[] = [
                'name' => $media->getTitle() ?: ($article?->getTitle() ?? 'Document'),
                'url' => $media->getDocumentUrl(),
                'extension' => strtoupper(pathinfo($path, \PATHINFO_EXTENSION)) ?: 'PDF',
                'size' => null,
                'date' => $media->getCreatedAt(),
                'group' => self::GROUP_OTHER,
                'context' => $article ? [
                    'label' => $article->getTitle(),
                    'url' => $this->urlGenerator->generate('app_article_show', ['slug' => $article->getSlug()]),
                ] : null,
            ];
        }

        return $entries;
    }
}
