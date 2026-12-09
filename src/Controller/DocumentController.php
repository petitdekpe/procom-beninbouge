<?php

namespace App\Controller;

use App\Entity\Document;
use App\Repository\DocumentRepository;
use App\Service\DocumentCatalog;
use App\Service\DocumentLibrary;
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
    private const BOT_PATTERN = '/bot|crawl|spider|slurp|facebookexternalhit|facebookcatalog|whatsapp|telegram|skypeuripreview|embedly|preview|curl|wget|python-requests|headless/i';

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
        #[MapEntity(mapping: ['slug' => 'slug'])] Document $document,
        DocumentLibrary $documentLibrary,
        DocumentRepository $documentRepository,
    ): Response {
        $path = $documentLibrary->absolutePath($document);
        if (!is_file($path)) {
            throw $this->createNotFoundException('Fichier introuvable.');
        }

        if ($this->isRealDownload($request)) {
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
     * Ne compte pas les requêtes HEAD ni les robots : moteurs de recherche
     * et aperçus de liens (WhatsApp, Facebook, X, Telegram…) appellent
     * l'URL dès qu'elle est partagée, sans que personne ne télécharge.
     */
    private function isRealDownload(Request $request): bool
    {
        if (!$request->isMethod('GET')) {
            return false;
        }

        $userAgent = (string) $request->headers->get('User-Agent');
        if ('' === $userAgent) {
            return false;
        }

        return 1 !== preg_match(self::BOT_PATTERN, $userAgent);
    }
}
