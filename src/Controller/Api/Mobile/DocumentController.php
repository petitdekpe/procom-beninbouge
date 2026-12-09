<?php

namespace App\Controller\Api\Mobile;

use App\Entity\Document;
use App\Repository\DocumentRepository;
use App\Service\DocumentLibrary;
use App\Service\Mobile\RequestKeys;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Documenthèque dans l'application mobile : consulter, importer et partager
 * le lien stable /documents/{slug}. Ouverte à « media.manage » comme au
 * back-office, et aux rédacteurs, qui joignent des documents à leurs
 * articles. Ni renommage ni suppression depuis le téléphone.
 */
#[Route('/api/mobile/v1/documents')]
final class DocumentController extends AbstractMobileController
{
    private const PER_PAGE = 30;

    private const TYPES = [
        'pdf' => ['pdf'],
        'word' => ['doc', 'docx', 'odt', 'rtf'],
        'excel' => ['xls', 'xlsx', 'ods', 'csv'],
    ];

    #[Route('', name: 'mobile_document_index', methods: ['GET'])]
    public function index(Request $request, DocumentRepository $documents): JsonResponse
    {
        $this->requireAccess();

        $page = max(1, $request->query->getInt('page', 1));
        $qb = $documents->createQueryBuilder('d')
            ->orderBy('d.createdAt', 'DESC')
            ->addOrderBy('d.id', 'DESC')
            ->setFirstResult(($page - 1) * self::PER_PAGE)
            ->setMaxResults(self::PER_PAGE + 1);

        $search = trim((string) $request->query->get('q'));
        if ('' !== $search) {
            $qb->andWhere('d.name LIKE :search')->setParameter('search', '%'.addcslashes($search, '%_\\').'%');
        }

        $extensions = self::TYPES[(string) $request->query->get('type')] ?? null;
        if (null !== $extensions) {
            $either = $qb->expr()->orX();
            foreach ($extensions as $i => $extension) {
                $either->add('d.filePath LIKE :ext'.$i);
                $qb->setParameter('ext'.$i, '%.'.$extension);
            }
            $qb->andWhere($either);
        }

        $found = $qb->getQuery()->getResult();

        return $this->json([
            'items' => array_map($this->document(...), \array_slice($found, 0, self::PER_PAGE)),
            'hasMore' => \count($found) > self::PER_PAGE,
        ]);
    }

    /** Envoi multipart : le fichier dans « file », les champs dans « data ». */
    #[Route('', name: 'mobile_document_create', methods: ['POST'])]
    public function create(
        Request $request,
        RequestKeys $keys,
        DocumentLibrary $library,
        ValidatorInterface $validator,
        EntityManagerInterface $entityManager,
    ): JsonResponse {
        $this->requireAccess();

        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile) {
            return $this->error('Aucun fichier reçu. Vérifiez qu\'il ne dépasse pas 50 Mo.', 400);
        }

        $user = $this->currentUser();
        $data = $this->payload($request);
        $clientId = (string) ($data['clientId'] ?? '');

        $existing = $keys->existing($user, $clientId, 'document', Document::class);
        if (null !== $existing) {
            return $this->json(['document' => $this->document($existing)]);
        }

        $violations = $validator->validate($file, DocumentLibrary::fileConstraint());
        if (\count($violations) > 0) {
            return $this->error((string) $violations[0]->getMessage(), 422);
        }

        try {
            $document = $library->createFromUpload($file, mb_substr((string) ($data['name'] ?? ''), 0, 255));
        } catch (FileException $e) {
            return $this->error($e->getMessage(), 422);
        }

        $entityManager->wrapInTransaction(function () use ($document, $entityManager, $keys, $user, $clientId): void {
            $entityManager->flush();
            $keys->remember($user, $clientId, 'document', (int) $document->getId());
        });

        return $this->json(['document' => $this->document($document)], 201);
    }

    private function requireAccess(): void
    {
        if (!$this->isGranted('media.manage') && !$this->isGranted('articles.write')) {
            throw $this->createAccessDeniedException();
        }
    }

    /** @return array<string, mixed> */
    private function document(Document $document): array
    {
        return [
            'id' => $document->getId(),
            'name' => $document->getName(),
            'extension' => $document->getExtension(),
            'size' => $document->getSize(),
            'date' => $this->date($document->getCreatedAt()),
            'downloads' => $document->getDownloadCount(),
            'path' => '/documents/'.$document->getSlug(),
        ];
    }
}
