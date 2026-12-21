<?php

namespace App\Controller;

use App\Entity\Document;
use App\Repository\DocumentRepository;
use App\Service\DocumentCatalog;
use App\Service\DocumentLibrary;
use App\Service\HumanRequestDetector;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\String\UnicodeString;

/**
 * Page publique « Documenthèque » et lien de téléchargement direct d'un
 * document de la bibliothèque.
 */
final class DocumentController extends AbstractController
{
    private const PER_PAGE = 20;

    #[Route('/documentheque', name: 'app_document_library', methods: ['GET'])]
    public function library(Request $request, DocumentCatalog $catalog): Response
    {
        $search = trim($request->query->getString('q'));
        $group = $request->query->getString('rubrique');
        if (!isset(DocumentCatalog::GROUPS[$group])) {
            $group = '';
        }

        $entries = $catalog->all();

        if ('' !== $search) {
            // Sans accents ni majuscules : « decret » trouve « Décret ».
            $normalize = static fn (string $text) => (new UnicodeString($text))->ascii()->lower()->toString();
            $needle = $normalize($search);
            $entries = array_values(array_filter($entries, static fn (array $entry) => str_contains(
                $normalize($entry['name'].' '.($entry['context']['label'] ?? '')),
                $needle,
            )));
        }

        $counts = array_count_values(array_column($entries, 'group'));
        $total = \count($entries);

        if ('' !== $group) {
            $entries = array_values(array_filter($entries, static fn (array $entry) => $entry['group'] === $group));
        }

        $pageCount = max(1, (int) ceil(\count($entries) / self::PER_PAGE));
        $page = min(max(1, $request->query->getInt('page', 1)), $pageCount);

        return $this->render('document/index.html.twig', [
            'entries' => \array_slice($entries, ($page - 1) * self::PER_PAGE, self::PER_PAGE),
            'groups' => DocumentCatalog::GROUPS,
            'group' => $group,
            'counts' => $counts,
            'total' => $total,
            'search' => $search,
            'page' => $page,
            'pageCount' => $pageCount,
        ]);
    }

    #[Route('/documents/{slug}', name: 'app_document_download', methods: ['GET'])]
    public function download(
        Request $request,
        string $slug,
        #[MapEntity(mapping: ['slug' => 'slug'])] ?Document $document,
        DocumentLibrary $documentLibrary,
        DocumentRepository $documentRepository,
        HumanRequestDetector $humanRequest,
    ): Response {
        if (null === $document) {
            return $this->redirectTruncatedLink($slug, $documentRepository);
        }

        $path = $documentLibrary->absolutePath($document);
        if (!is_file($path)) {
            throw $this->createNotFoundException('Fichier introuvable.');
        }

        if ($humanRequest->isHuman($request)) {
            $documentRepository->incrementDownloadCount($document);
        }

        BinaryFileResponse::trustXSendfileTypeHeader();

        $response = new BinaryFileResponse($path);
        $response->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, $documentLibrary->downloadFilename($document));
        if ($document->getMimeType()) {
            $response->headers->set('Content-Type', $document->getMimeType());
        }
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }

    /**
     * Lien coupé dans un post ou un message (« /documents/nouvelle-loi-sur-le- »),
     * ou suivi d'une ponctuation collée (« …-18). ») : 301 vers le seul document
     * public dont le slug commence ainsi. Plusieurs candidats ou aucun : 404.
     */
    private function redirectTruncatedLink(string $slug, DocumentRepository $documentRepository): Response
    {
        // Un slug ne contient que [a-z0-9-] : on coupe au premier autre caractère.
        $prefix = (string) preg_replace('/[^a-z0-9-].*$/s', '', strtolower($slug));
        $document = $documentRepository->findPublicBySlugPrefix($prefix);
        if (null === $document) {
            throw $this->createNotFoundException('Document introuvable.');
        }

        return $this->redirectToRoute('app_document_download', ['slug' => $document->getSlug()], Response::HTTP_MOVED_PERMANENTLY);
    }
}
