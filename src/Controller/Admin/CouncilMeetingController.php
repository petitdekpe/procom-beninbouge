<?php

namespace App\Controller\Admin;

use App\Entity\CouncilMeeting;
use App\Entity\Enum\ArticleStatus;
use App\Form\CouncilMeetingAdminType;
use App\Repository\ArticleRepository;
use App\Repository\CouncilMeetingRepository;
use App\Service\DocumentLibrary;
use App\Service\SeoMetadataGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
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

        if ($form->isSubmitted() && $form->isValid() && $this->handleReport($council, $form)) {
            $this->applyDefaults($council);

            $this->entityManager->persist($council);
            $this->entityManager->flush();

            $this->addFlash('success', 'Conseil des ministres créé. Vous pouvez maintenant lui rattacher des articles.');

            return $this->redirectToRoute('admin_council_edit', ['id' => $council->getId()]);
        }

        return $this->render('admin/council/new.html.twig', [
            'council' => $council,
            'form' => $form,
        ]);
    }

    #[Route('/{id}/edit', name: 'admin_council_edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function edit(Request $request, CouncilMeeting $council): Response
    {
        $form = $this->createForm(CouncilMeetingAdminType::class, $council, ['has_report' => $council->hasReport()]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && $this->handleReport($council, $form)) {
            $this->applyDefaults($council);

            $this->entityManager->flush();

            $this->addFlash('success', 'Conseil des ministres mis à jour.');

            return $this->redirectToRoute('admin_council_edit', ['id' => $council->getId()]);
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
            $report = $council->getReport();

            // Les articles rattachés sont conservés (la base les détache).
            $this->entityManager->remove($council);
            $this->entityManager->flush();

            // Le compte rendu a été téléversé pour ce conseil : il part avec lui.
            if (null !== $report) {
                $this->documentLibrary->remove($report);
            }

            $this->addFlash('success', 'Conseil des ministres supprimé. Ses articles sont conservés.');
        }

        return $this->redirectToRoute('admin_council_index');
    }

    /**
     * Stores the uploaded report (replacing the file of the existing one, so
     * its download link never changes) and makes sure the council ends up
     * with one. Returns false — with an error on the form, which is then
     * shown again — when it doesn't.
     */
    private function handleReport(CouncilMeeting $council, FormInterface $form): bool
    {
        $file = $form->get('reportFile')->getData();

        if (!$file instanceof UploadedFile && !$council->hasReport()) {
            $form->get('reportFile')->addError(new FormError('Un conseil a besoin de son compte rendu : téléversez le fichier à télécharger.'));

            return false;
        }

        if ($file instanceof UploadedFile) {
            if (null !== $council->getReport()) {
                $this->documentLibrary->attachFile($council->getReport(), $file);
            } else {
                $council->setReport($this->documentLibrary->createFromUpload($file, 'Compte rendu : '.$council->getTitle()));
            }
        }

        return true;
    }

    /**
     * Same "only fill when blank" reasoning as ArticleSaver::applyDefaults().
     */
    private function applyDefaults(CouncilMeeting $council): void
    {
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
        $council->setMetaDescription($this->seo->metaDescription($council->getSummary() ?: (string) $council->getTitle()));

        if (ArticleStatus::Published === $council->getStatus() && !$council->getPublishedAt()) {
            $council->setPublishedAt(new \DateTimeImmutable());
        }
    }
}
