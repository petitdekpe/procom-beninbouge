<?php

namespace App\Form;

use App\Entity\Article;
use App\Entity\Author;
use App\Entity\Category;
use App\Entity\CouncilMeeting;
use App\Entity\Document;
use App\Entity\Enum\ArticleStatus;
use App\Entity\Tag;
use App\Service\DocumentLibrary;
use App\Service\TagResolver;
use Doctrine\ORM\EntityRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\All;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The status/publishedAt fields are only exposed to users holding the
 * "articles.publish_direct" permission (every ROLE_ADMIN does; a new article then
 * defaults to "Publié", see ArticleController::new()). Everyone else moves
 * an article through the editorial workflow (Création → Relecture →
 * Correction → Publication) via the dedicated actions in
 * App\Controller\Admin\ArticleController and App\Controller\Admin\WorkflowController
 * instead of picking a status directly — otherwise a journalist could
 * just select "Published" here and skip review entirely.
 */
final class ArticleAdminType extends AbstractType
{
    public function __construct(
        private Security $security,
        private TagResolver $tagResolver,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('title', TextType::class, ['label' => 'Titre'])
            ->add('slug', TextType::class, [
                'label' => 'Slug',
                'required' => false,
                'help' => 'Laissé vide : généré automatiquement à partir du titre.',
            ])
            ->add('content', TextareaType::class, [
                'label' => 'Contenu',
                'attr' => [
                    'rows' => 14,
                    'data-controller' => 'rich-text',
                    'data-rich-text-upload-url-value' => '/admin/editor/upload-image',
                    'data-rich-text-size-value' => 'tall',
                ],
            ])
            ->add('coverImage', TextType::class, ['label' => 'URL image de couverture', 'required' => false])
            ->add('coverImageFile', FileType::class, [
                'label' => 'Ou téléversez une image',
                'required' => false,
                'mapped' => false,
                'help' => 'JPEG, PNG, WebP ou GIF, 5 Mo maximum. Remplace l\'URL ci-dessus et apparaît aussi dans Médias.',
                'constraints' => [
                    new File(
                        maxSize: '5M',
                        mimeTypes: ['image/jpeg', 'image/png', 'image/webp', 'image/gif'],
                        mimeTypesMessage: 'Veuillez téléverser une image valide (JPEG, PNG, WebP ou GIF).',
                    ),
                ],
            ])
            ->add('category', EntityType::class, [
                'label' => 'Catégorie principale',
                'class' => Category::class,
                'choice_label' => 'name',
                'help' => 'Elle donne l\'adresse, la couleur et le fil d\'Ariane de l\'article.',
            ])
            ->add('extraCategories', EntityType::class, [
                'label' => 'Catégories supplémentaires',
                'class' => Category::class,
                'choice_label' => 'name',
                'multiple' => true,
                'required' => false,
                'by_reference' => false,
                'help' => sprintf(
                    'Facultatif : %d au maximum, soit %d catégories avec la principale (Ctrl/Cmd + clic pour en choisir plusieurs). L\'article apparaît aussi dans leurs rubriques.',
                    Article::MAX_CATEGORIES - 1,
                    Article::MAX_CATEGORIES,
                ),
                'attr' => [
                    'data-controller' => 'select-limit',
                    'data-select-limit-max-value' => Article::MAX_CATEGORIES - 1,
                    'data-select-limit-exclude-value' => 'select[name$="[category]"]',
                ],
            ])
            ->add('author', EntityType::class, [
                'label' => 'Auteur',
                'class' => Author::class,
                'choice_label' => fn (Author $author) => trim($author->getFirstName().' '.$author->getLastName()),
                'help' => "Par défaut, l'article est publié sous votre propre nom. S'il est attribué à un autre auteur, existant ou créé depuis Auteurs > Nouveau, sa diffusion devra être validée par un administrateur.",
            ])
            ->add('tags', EntityType::class, [
                'label' => 'Tags',
                'class' => Tag::class,
                'choice_label' => 'name',
                'multiple' => true,
                'required' => false,
                'query_builder' => fn (EntityRepository $repository) => $repository->createQueryBuilder('t')->orderBy('t.name', 'ASC'),
            ])
            ->add('documents', EntityType::class, [
                'label' => 'Documents joints',
                'class' => Document::class,
                'choice_label' => fn (Document $document) => $document->getName().' ('.$document->getExtension().')',
                'query_builder' => fn (EntityRepository $repository) => $repository->createQueryBuilder('d')->orderBy('d.name', 'ASC'),
                'multiple' => true,
                'required' => false,
                'by_reference' => false,
                'help' => 'Choisissez dans la documenthèque (Ctrl/Cmd + clic pour en sélectionner plusieurs). Ils seront proposés au téléchargement en bas de l\'article.',
            ])
            ->add('documentFiles', FileType::class, [
                'label' => 'Ou téléversez de nouveaux documents',
                'required' => false,
                'mapped' => false,
                'multiple' => true,
                'help' => DocumentLibrary::ALLOWED_FORMATS_LABEL.', '.str_replace('M', ' Mo', DocumentLibrary::MAX_SIZE).' maximum chacun. Ajoutés à la documenthèque sous le nom du fichier (renommables depuis Documents).',
                'constraints' => [
                    new All([DocumentLibrary::fileConstraint()]),
                ],
            ])
            ->add('featured', CheckboxType::class, ['label' => 'Mis en avant (À la une)', 'required' => false])
            ->add('pinned', CheckboxType::class, ['label' => 'Épinglé (bandeau alerte)', 'required' => false])
        ;

        // Créer des tags à la volée = gérer la taxonomie : même permission que
        // l'écran Mots-clés. Sans elle, on ne choisit que parmi les tags existants.
        if ($this->security->isGranted('taxonomy.manage')) {
            $builder->add('newTags', TextType::class, [
                'label' => 'Nouveaux tags',
                'mapped' => false,
                'required' => false,
                'help' => 'Un tag qui n\'existe pas encore ? Saisissez-le ici, puis Entrée ou virgule pour en ajouter plusieurs. Il est créé à l\'enregistrement ; un tag déjà existant est simplement réutilisé.',
                'attr' => [
                    'data-controller' => 'tag-picker',
                    'placeholder' => 'Ex. : Fespaco, Cinéma',
                    'autocomplete' => 'off',
                ],
                'constraints' => [
                    new Callback(function (?string $value, ExecutionContextInterface $context): void {
                        $error = $this->tagResolver->validate($value);
                        if (null !== $error) {
                            $context->buildViolation($error)->addViolation();
                        }
                    }),
                ],
            ]);
        }

        // Le rattachement à un Conseil des ministres est réservé à ceux qui les gèrent.
        if ($this->security->isGranted('council.manage')) {
            $builder->add('councilMeeting', EntityType::class, [
                'label' => 'Conseil des ministres',
                'class' => CouncilMeeting::class,
                'choice_label' => 'title',
                'required' => false,
                'placeholder' => 'Aucun',
                'query_builder' => fn (EntityRepository $repository) => $repository->createQueryBuilder('c')->orderBy('c.meetingDate', 'DESC'),
                'help' => 'L\'article apparaîtra sur la page publique de ce conseil, une fois publié.',
            ]);
        }

        // Choix du statut : réservé à ceux qui ont la permission de publier
        // directement (« articles.publish_direct », donnée d'office aux administrateurs). Les autres
        // suivent le circuit éditorial (Brouillon → Relecture → Correction →
        // Publication) depuis le panneau de suivi de l'article.
        if ($this->security->isGranted('articles.publish_direct')) {
            $builder
                ->add('status', ChoiceType::class, [
                    'label' => 'Statut',
                    'help' => 'Publié : en ligne dès l\'enregistrement. Programmé : en ligne à la date choisie ci-dessous. Brouillon : invisible sur le site.',
                    'choices' => $this->statusChoices($options['data'] ?? null),
                    'choice_value' => fn (?ArticleStatus $status) => $status?->value,
                ])
                ->add('publishedAt', DateTimeType::class, [
                    'label' => 'Date de publication',
                    'required' => false,
                    'widget' => 'single_text',
                    'help' => 'Obligatoire (date et heure à venir) pour un article programmé. Sinon laissée vide : réglée automatiquement à la publication.',
                ])
            ;
        }
    }

    /**
     * Statuts proposés, en français. Les administrateurs ont les six (ils
     * court-circuitent le circuit éditorial) ; les autres, la simple
     * alternative brouillon / publié / programmé, plus le statut actuel de
     * l'article s'il en a un autre (relecture, archive…) pour ne pas le perdre.
     *
     * @return array<string, ArticleStatus>
     */
    private function statusChoices(mixed $article): array
    {
        $labels = [
            ArticleStatus::Published->value => 'Publié',
            ArticleStatus::Draft->value => 'Brouillon',
            ArticleStatus::Scheduled->value => 'Programmé',
            ArticleStatus::InReview->value => 'En relecture',
            ArticleStatus::InCorrection->value => 'En correction',
            ArticleStatus::Archived->value => 'Archivé',
        ];

        $allowed = $this->security->isGranted('ROLE_ADMIN')
            ? ArticleStatus::cases()
            : [ArticleStatus::Published, ArticleStatus::Draft, ArticleStatus::Scheduled];
        if ($article instanceof Article && !\in_array($article->getStatus(), $allowed, true)) {
            $allowed[] = $article->getStatus();
        }

        $choices = [];
        foreach ($labels as $value => $label) {
            $status = ArticleStatus::from($value);
            if (\in_array($status, $allowed, true)) {
                $choices[$label] = $status;
            }
        }

        return $choices;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => Article::class]);
    }
}
