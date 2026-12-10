<?php

namespace App\Form;

use App\Entity\Author;
use App\Entity\Carousel;
use App\Entity\Category;
use App\Entity\Enum\ArticleStatus;
use App\Entity\Enum\CarouselFormat;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\All;
use Symfony\Component\Validator\Constraints\Image;

final class CarouselAdminType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('title', TextType::class, ['label' => 'Titre'])
            ->add('slug', TextType::class, [
                'label' => 'Slug',
                'required' => false,
                'help' => 'Laissé vide : généré automatiquement à partir du titre.',
            ])
            ->add('format', ChoiceType::class, [
                'label' => 'Format des images',
                'choices' => CarouselFormat::cases(),
                'choice_label' => static fn (CarouselFormat $format): string => $format->label(),
                'choice_value' => static fn (?CarouselFormat $format): ?string => $format?->value,
                'help' => 'Toutes les images partagent le même cadre, comme sur Instagram : choisissez celui dans lequel elles ont été conçues.',
            ])
            // Images déjà enregistrées : description, ordre, retrait. L'ajout passe par « newImages ».
            ->add('slides', CollectionType::class, [
                'label' => false,
                'entry_type' => CarouselSlideType::class,
                'allow_add' => false,
                'allow_delete' => true,
                'by_reference' => false,
            ])
            ->add('newImages', FileType::class, [
                'label' => 'Ajouter des images',
                'required' => false,
                'mapped' => false,
                'multiple' => true,
                'help' => \sprintf('JPEG, PNG, WebP ou GIF, 5 Mo maximum chacune, %d images au plus par carrousel. Sélectionnez-en plusieurs d\'un coup : elles sont ajoutées à la suite, dans l\'ordre du choix.', Carousel::MAX_SLIDES),
                'attr' => ['accept' => 'image/jpeg,image/png,image/webp,image/gif'],
                'constraints' => [
                    new All(constraints: [
                        new Image(
                            maxSize: '5M',
                            maxPixels: 25_000_000,
                            mimeTypes: ['image/jpeg', 'image/png', 'image/webp', 'image/gif'],
                            mimeTypesMessage: 'Veuillez téléverser des images valides (JPEG, PNG, WebP ou GIF).',
                            maxPixelsMessage: 'Cette image est trop grande ({{ pixels }} pixels, {{ max_pixels }} maximum).',
                        ),
                    ]),
                ],
            ])
            ->add('content', TextareaType::class, [
                'label' => 'Légende',
                'required' => false,
                'attr' => [
                    'rows' => 12,
                    'data-controller' => 'rich-text',
                    'data-rich-text-upload-url-value' => '/admin/editor/upload-image',
                    'data-rich-text-size-value' => 'tall',
                ],
            ])
            ->add('category', EntityType::class, [
                'label' => 'Catégorie',
                'class' => Category::class,
                'choice_label' => 'name',
                'required' => false,
                'placeholder' => 'Aucune',
            ])
            ->add('author', EntityType::class, [
                'label' => 'Auteur',
                'class' => Author::class,
                'choice_label' => fn (Author $author) => trim($author->getFirstName().' '.$author->getLastName()),
                'required' => false,
                'placeholder' => 'Aucun (signé du nom du site)',
            ])
            ->add('status', ChoiceType::class, [
                'label' => 'Statut',
                'choices' => [
                    'Brouillon' => ArticleStatus::Draft,
                    'Publié' => ArticleStatus::Published,
                ],
                'choice_value' => fn (?ArticleStatus $status) => $status?->value,
                'help' => 'Un carrousel publié apparaît sur l\'accueil (section « Carrousels ») et sur sa propre page.',
            ])
            ->add('publishedAt', DateTimeType::class, [
                'label' => 'Date de publication',
                'required' => false,
                'widget' => 'single_text',
                'help' => 'Laissé vide : réglée automatiquement à la publication.',
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => Carousel::class]);
    }
}
