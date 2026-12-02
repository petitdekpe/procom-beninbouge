<?php

namespace App\Controller\Admin;

use App\Entity\CouncilAppointment;
use App\Entity\CouncilMeeting;
use App\Entity\Document;
use App\Entity\Enum\ArticleStatus;
use App\Form\CouncilMeetingAdminType;
use App\Repository\ArticleRepository;
use App\Repository\CouncilMeetingRepository;
use App\Service\DocumentLibrary;
use App\Service\ImageUploader;
use App\Service\SeoMetadataGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Conseils des ministres : date, présentation, compte rendu téléchargeable
 * (un Document de la documenthèque) et articles associés. Un CRUD simple,
 * sans le workflow éditorial des articles (brouillon ou publié, c'est tout).
 * Les articles rattachés se créent ici (bouton « Rédiger un article ») ou se
 * rattachent depuis leur propre formulaire.
 */
#[IsGranted('council.manage')]
#[Route('/admin/conseils-des-ministres')]
final class CouncilMeetingController extends AbstractController
{
    public function __construct(
        private CouncilMeetingRepository $councilRepository,
        private ArticleRepository $articleRepository,
        private DocumentLibrary $documentLibrary,
        private ImageUploader $imageUploader,
        private SeoMetadataGenerator $seo,
        private EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('', name: 'admin_council_index', methods: ['GET'])]
    public function index(): Response
    {
        $councils = $this->councilRepository->findBy([], ['meetingDate' => 'DESC', 'id' => 'DESC']);

        return $this->render('admin/council/index.html.twig', [
            'councils' => $councils,
            'latest' => $this->councilRepository->findLatestPublished(),
        ]);
    }

    #[Route('/new', name: 'admin_council_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $council = new CouncilMeeting();
        $council->setMeetingDate(new \DateTimeImmutable('today'));

        $form = $this->createForm(CouncilMeetingAdminType::class, $council);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->handleDocuments($council, $form);
            $this->handleAppointmentPhotos($form);
            $this->applyDefaults($council);

            $this->entityManager->persist($council);
            $this->entityManager->flush();

            $this->addFlash('success', 'Conseil des ministres créé.');

            return $this->redirectToRoute('admin_council_index');
        }

        return $this->render('admin/council/new.html.twig', [
            'council' => $council,
            'form' => $form,
        ]);
    }

    #[Route('/{id}/edit', name: 'admin_council_edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function edit(Request $request, CouncilMeeting $council): Response
    {
        $form = $this->createForm(CouncilMeetingAdminType::class, $council, [
            'has_decisions' => null !== $council->getDecisions(),
            'has_report' => null !== $council->getReport(),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $removed = $this->handleDocuments($council, $form);
            $this->handleAppointmentPhotos($form);
            $this->applyDefaults($council);

            $this->entityManager->flush();

            // Documents retirés : supprimés de la documenthèque une fois le conseil détaché.
            foreach ($removed as $document) {
                $this->documentLibrary->remove($document);
            }

            $this->addFlash('success', 'Conseil des ministres mis à jour.');

            return $this->redirectToRoute('admin_council_index');
        }

        return $this->render('admin/council/edit.html.twig', [
            'council' => $council,
            'form' => $form,
            'articles' => $this->articleRepository->findBy(['councilMeeting' => $council], ['id' => 'DESC']),
        ]);
    }

    #[Route('/{id}/delete', name: 'admin_council_delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(Request $request, CouncilMeeting $council): Response
    {
        if ($this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            $documents = array_column($council->getDownloads(), 'document');

            // Les articles rattachés sont conservés (la base les détache).
            $this->entityManager->remove($council);
            $this->entityManager->flush();

            // Les documents ont été téléversés pour ce conseil : ils partent avec lui.
            foreach ($documents as $document) {
                $this->documentLibrary->remove($document);
            }

            $this->addFlash('success', 'Conseil des ministres supprimé. Ses articles sont conservés.');
        }

        return $this->redirectToRoute('admin_council_index');
    }

    /**
     * Stores the uploaded documents (a file replaces the one already there,
     * so its download link never changes; a ticked box removes it). Both
     * documents are optional. Returns the documents to delete from the
     * library once the council no longer points to them.
     *
     * @return list<Document>
     */
    private function handleDocuments(CouncilMeeting $council, FormInterface $form): array
    {
        $removed = [];

        foreach ([
            'decisions' => ['Grandes décisions', $council->getDecisions(...), $council->setDecisions(...)],
            'report' => ['Compte rendu', $council->getReport(...), $council->setReport(...)],
        ] as $name => [$label, $get, $set]) {
            $file = $form->get($name.'File')->getData();
            $current = $get();

            if ($file instanceof UploadedFile) {
                if (null !== $current) {
                    $this->documentLibrary->attachFile($current, $file);
                } else {
                    $set($this->documentLibrary->createFromUpload($file, $label.' : '.$council->getTitle()));
                }
            } elseif (null !== $current && $form->get('remove'.ucfirst($name))->getData()) {
                $set(null);
                $removed[] = $current;
            }
        }

        return $removed;
    }

    /**
     * Photo de chaque nomination : un fichier téléversé remplace l'actuelle
     * (entière, sans recadrage), la case la retire.
     */
    private function handleAppointmentPhotos(FormInterface $form): void
    {
        foreach ($form->get('appointments') as $row) {
            $appointment = $row->getData();
            if (!$appointment instanceof CouncilAppointment) {
                continue;
            }

            $file = $row->get('photoFile')->getData();
            if ($file instanceof UploadedFile) {
                $appointment->setPhoto($this->imageUploader->uploadPhoto($file));
            } elseif ($row->get('removePhoto')->getData()) {
                $appointment->setPhoto(null);
            }
        }
    }

    /**
     * Same "only fill when blank" reasoning as ArticleSaver::applyDefaults().
     */
    private function applyDefaults(CouncilMeeting $council): void
    {
        // Les nominations gardent l'ordre des lignes du formulaire.
        $rank = 0;
        foreach ($council->getAppointments() as $appointment) {
            $appointment->setSortOrder($rank++);
        }

        // Les nominations gardent l'ordre des lignes du formulaire.
        $rank = 0;
        foreach ($council->getAppointments() as $appointment) {
            $appointment->setSortOrder($rank++);
        }

        if (!$council->getSlug() && $council->getTitle()) {
            $council->setSlug($this->seo->uniqueSlug(
                $council->getTitle(),
                function (string $candidate) use ($council): bool {
                    $existing = $this->councilRepository->findOneBy(['slug' => $candidate]);

                    return null !== $existing && $existing !== $council;
                },
            ));
        }

        // Titre généré depuis la date et aucun champ SEO dans le formulaire :
        // les meta suivent toujours le titre et la présentation.
        $council->setMetaTitle($this->seo->metaTitle((string) $council->getTitle()));
        $council->setMetaDescription($this->seo->metaDescription($council->getVisibleSummary() ?: (string) $council->getTitle()));

        if (ArticleStatus::Published === $council->getStatus() && !$council->getPublishedAt()) {
            $council->setPublishedAt(new \DateTimeImmutable());
        }
    }
}
