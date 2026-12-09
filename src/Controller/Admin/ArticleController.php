<?php

namespace App\Controller\Admin;

use App\Admin\AdminReturn;
use App\Entity\Article;
use App\Entity\CouncilMeeting;
use App\Entity\Enum\ArticleStatus;
use App\Entity\Enum\MediaType;
use App\Entity\Media;
use App\Entity\User;
use App\Form\ArticleAdminType;
use App\Repository\ArticleRepository;
use App\Repository\ArticleRevisionRepository;
use App\Security\Mobile\ArticleAccess;
use App\Service\ArticleSaver;
use App\Service\DocumentLibrary;
use App\Service\EditorProfileProvisioner;
use App\Service\ImageUploader;
use App\Service\TagResolver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('articles.write')]
#[Route('/admin/articles')]
final class ArticleController extends AbstractController
{
    public function __construct(
        private ArticleRepository $articleRepository,
        private ArticleRevisionRepository $articleRevisionRepository,
        private ArticleSaver $articleSaver,
        private EditorProfileProvisioner $editorProfileProvisioner,
        private ImageUploader $imageUploader,
        private DocumentLibrary $documentLibrary,
        private EntityManagerInterface $entityManager,
        private TagResolver $tagResolver,
        private ArticleAccess $articleAccess,
    ) {
    }

    /**
     * Un article déjà entré dans le circuit (relecture, correction, publié,
     * programmé, archivé) ne se modifie pas par n'importe quel journaliste :
     * son auteur, ou la personne dont c'est l'étape (mêmes règles que
     * l'application mobile, voir ArticleAccess). Les brouillons restent
     * ouverts à la rédaction, la règle d'attribution s'y appliquant déjà.
     * Sans cela, enregistrer l'article d'un confrère le dépubliait.
     */
    private function denyUnlessCanEdit(Article $article): void
    {
        if ($this->isGranted('ROLE_ADMIN')
            || ArticleStatus::Draft === $article->getStatus()
            || $this->articleAccess->isOwn($article)
            || $this->articleAccess->canEdit($article)) {
            return;
        }

        throw $this->createAccessDeniedException("Cet article est déjà en cours de circuit ou publié : seul son auteur ou la personne qui en a la charge peut le modifier.");
    }

    #[Route('', name: 'admin_article_index', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('admin/article/index.html.twig', [
            'articles' => $this->articleRepository->findAllForAdminList(),
            'trashedCount' => $this->articleRepository->countTrashed(),
        ]);
    }

    #[Route('/corbeille', name: 'admin_article_trash', methods: ['GET'])]
    public function trash(): Response
    {
        return $this->render('admin/article/trash.html.twig', [
            'articles' => $this->articleRepository->findTrashed(),
        ]);
    }

    #[Route('/new', name: 'admin_article_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $article = new Article();

        $user = $this->getUser();
        if ($user instanceof User && !$this->isGranted('ROLE_ADMIN')) {
            $article->setAuthor($this->editorProfileProvisioner->ensureProfile($user));
        }

        // Qui a la permission de publier directement n'a pas à le demander à chaque article :
        // « Publié » est présélectionné (modifiable). Les autres restent en brouillon.
        if ($this->isGranted('articles.publish_direct')) {
            $article->setStatus(ArticleStatus::Published);
        }

        // « Rédiger un article pour ce conseil » (admin des Conseils des ministres).
        if ($request->isMethod('GET') && $this->isGranted('council.manage')) {
            $councilId = filter_var($request->query->get('conseil'), \FILTER_VALIDATE_INT);
            if (false !== $councilId) {
                $article->setCouncilMeeting($this->entityManager->getRepository(CouncilMeeting::class)->find($councilId));
            }
        }

        $form = $this->createForm(ArticleAdminType::class, $article);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && !$this->scheduleIsInvalid($article, $form)) {
            $uploadedCover = $this->handleCoverImageUpload($article, $form);
            $this->handleDocumentUploads($article, $form);
            $this->attachNewTags($article, $form);

            $wasPublished = $this->articleSaver->applyDefaults($article);
            $this->articleSaver->save($article, $wasPublished);

            if ($uploadedCover) {
                $this->createCoverMedia($article);
            }

            $this->addFlash('success', $article->isPendingApproval()
                ? 'Article enregistré comme brouillon : il est attribué à un autre auteur et devra être validé par un administrateur avant diffusion.'
                : 'Article créé.');

            return $this->redirectAfterSave($request, $article);
        }

        return $this->render('admin/article/new.html.twig', [
            'article' => $article,
            'form' => $form,
        ]);
    }

    #[Route('/{id}/edit', name: 'admin_article_edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, Article $article): Response
    {
        $this->denyUnlessCanEdit($article);

        $form = $this->createForm(ArticleAdminType::class, $article);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid() && !$this->scheduleIsInvalid($article, $form)) {
            $uploadedCover = $this->handleCoverImageUpload($article, $form);
            $this->handleDocumentUploads($article, $form);
            $this->attachNewTags($article, $form);

            $wasPublished = $this->articleSaver->applyDefaults($article);
            $this->articleSaver->save($article, $wasPublished);

            if ($uploadedCover) {
                $this->createCoverMedia($article);
            }

            $this->addFlash('success', $article->isPendingApproval()
                ? 'Article enregistré comme brouillon : il est attribué à un autre auteur et devra être validé par un administrateur avant diffusion.'
                : 'Article mis à jour.');

            return $this->redirectAfterSave($request, $article);
        }

        return $this->render('admin/article/edit.html.twig', [
            'article' => $article,
            'form' => $form,
        ]);
    }

    #[Route('/{id}/history', name: 'admin_article_history', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function history(Article $article): Response
    {
        return $this->render('admin/article/history.html.twig', [
            'article' => $article,
            'revisions' => $this->articleRevisionRepository->findByArticle($article),
        ]);
    }

    #[Route('/{id}/history/{revisionId}/restore', name: 'admin_article_restore_revision', methods: ['POST'], requirements: ['id' => '\d+', 'revisionId' => '\d+'])]
    public function restoreRevision(Request $request, Article $article, int $revisionId): Response
    {
        $this->denyUnlessCanEdit($article);

        $revision = $this->articleRevisionRepository->find($revisionId);

        if ($revision && $revision->getArticle() === $article && $this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            $this->articleSaver->restoreRevision($article, $revision);
            $this->addFlash('success', 'Version restaurée. Le titre et le contenu ont été remis à cet état, sans modifier le statut de publication.');
        }

        return $this->redirectToRoute('admin_article_history', ['id' => $article->getId()]);
    }

    #[Route('/{id}/submit-for-review', name: 'admin_article_submit_for_review', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function submitForReview(Request $request, Article $article): Response
    {
        if (ArticleStatus::Draft !== $article->getStatus() || !$this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            return $this->redirectToRoute('admin_article_index');
        }

        if (!$article->getTitle() || !$article->getContent()) {
            $this->addFlash('error', 'Titre et contenu sont obligatoires avant de soumettre pour relecture.');

            return $this->redirectToRoute('admin_article_edit', ['id' => $article->getId()]);
        }

        $this->articleSaver->submitForReview($article);
        $this->addFlash('success', 'Article soumis pour relecture au rédacteur en chef.');

        return $this->redirectToRoute('admin_article_index');
    }

    #[IsGranted('articles.publish')]
    #[Route('/{id}/unpublish', name: 'admin_article_unpublish', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function unpublish(Request $request, Article $article): Response
    {
        if (ArticleStatus::Published === $article->getStatus() && $this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            $this->articleSaver->unpublish($article);
            $this->addFlash('success', 'Article dépublié : repassé en brouillon.');
        }

        return $this->redirectToRoute('admin_article_index');
    }

    #[IsGranted('articles.publish')]
    #[Route('/{id}/archive', name: 'admin_article_archive', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function archive(Request $request, Article $article): Response
    {
        if (ArticleStatus::Published === $article->getStatus() && $this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            $this->articleSaver->archive($article);
            $this->addFlash('success', 'Article archivé : retiré du site public, conservé dans l\'admin.');
        }

        return $this->redirectToRoute('admin_article_index');
    }

    #[IsGranted('articles.publish')]
    #[Route('/{id}/unarchive', name: 'admin_article_unarchive', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function unarchive(Request $request, Article $article): Response
    {
        if (ArticleStatus::Archived === $article->getStatus() && $this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            $this->articleSaver->unarchive($article);
            $this->addFlash('success', 'Article désarchivé : de nouveau publié.');
        }

        return $this->redirectToRoute('admin_article_index');
    }

    #[Route('/{id}/delete', name: 'admin_article_delete', methods: ['POST'])]
    public function delete(Request $request, Article $article): Response
    {
        if ($this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            $this->articleSaver->softDelete($article);
            $this->addFlash('success', 'Article déplacé dans la corbeille.');
        }

        return $this->redirectToRoute('admin_article_index');
    }

    #[Route('/{id}/restore', name: 'admin_article_restore', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function restore(Request $request, int $id): Response
    {
        $article = $this->articleRepository->findTrashedById($id);

        if ($article && $this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            $this->articleSaver->restore($article);
            $this->addFlash('success', 'Article restauré.');
        }

        return $this->redirectToRoute('admin_article_trash');
    }

    #[Route('/{id}/force-delete', name: 'admin_article_force_delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function forceDelete(Request $request, int $id): Response
    {
        $article = $this->articleRepository->findTrashedById($id);

        if ($article && $this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            $this->articleSaver->delete($article);
            $this->addFlash('success', 'Article supprimé définitivement.');
        }

        return $this->redirectToRoute('admin_article_trash');
    }

    /**
     * Un article rattaché à un Conseil des ministres ramène à la liste des
     * articles de ce conseil (si l'on peut le gérer) ; sinon, comportement
     * habituel : retour à la page précédente de l'admin.
     */
    private function redirectAfterSave(Request $request, Article $article): Response
    {
        $council = $article->getCouncilMeeting();
        if (null !== $council && $this->isGranted('council.manage')) {
            $request->attributes->set(AdminReturn::KEEP_REDIRECT, true);

            return $this->redirect($this->generateUrl('admin_council_edit', ['id' => $council->getId()]).'#articles');
        }

        return $this->redirectToRoute('admin_article_index');
    }

    /**
     * Moves an uploaded cover-image file into place and points
     * Article::$coverImage at it, taking priority over a hand-typed URL.
     */
    /**
     * Un article « Programmé » doit avoir une date de mise en ligne à venir
     * (la commande de publication programmée s'appuie dessus) : sinon on
     * réaffiche le formulaire avec l'erreur sur la date.
     */
    private function scheduleIsInvalid(Article $article, FormInterface $form): bool
    {
        if (ArticleStatus::Scheduled !== $article->getStatus()) {
            return false;
        }

        $at = $article->getPublishedAt();
        if (null !== $at && $at > new \DateTimeImmutable()) {
            return false;
        }

        if ($form->has('publishedAt')) {
            $form->get('publishedAt')->addError(new FormError('Pour un article programmé, choisissez une date et une heure à venir.'));
        }

        return true;
    }

    private function handleCoverImageUpload(Article $article, FormInterface $form): bool
    {
        $file = $form->get('coverImageFile')->getData();
        if (!$file instanceof UploadedFile) {
            return false;
        }

        $article->setCoverImage($this->imageUploader->upload($file));

        return true;
    }

    /**
     * Tags saisis à la volée dans le champ « Nouveaux tags » : créés s'ils
     * n'existent pas, sinon réutilisés, puis rattachés à l'article (le flush
     * de l'enregistrement emporte les deux). Le champ n'existe que pour qui
     * peut gérer les mots-clés.
     */
    private function attachNewTags(Article $article, FormInterface $form): void
    {
        if (!$form->has('newTags')) {
            return;
        }

        foreach ($this->tagResolver->resolve($form->get('newTags')->getData()) as $tag) {
            $article->addTag($tag);
        }
    }

    /**
     * Each file uploaded from the article form becomes a Document of the
     * documenthèque (named after the file) and is attached to the article.
     */
    private function handleDocumentUploads(Article $article, FormInterface $form): void
    {
        foreach ((array) $form->get('documentFiles')->getData() as $file) {
            if ($file instanceof UploadedFile) {
                $article->addDocument($this->documentLibrary->createFromUpload($file));
            }
        }
    }

    /**
     * An uploaded cover image is also a piece of media in its own right —
     * it must show up in the Médias list, not just on the article.
     */
    private function createCoverMedia(Article $article): void
    {
        $media = new Media();
        $media->setType(MediaType::Image);
        $media->setArticle($article);
        $media->setImageUrl($article->getCoverImage());
        $media->setTitle($article->getTitle());

        $this->entityManager->persist($media);
        $this->entityManager->flush();
    }
}
