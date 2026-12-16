<?php

namespace App\Form;

use App\Entity\Enum\LogoEffect;
use App\Entity\OnePage;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\File;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

final class OnePageAdminType extends AbstractType
{
    private const RASTER_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];

    /** Selon son contenu, un SVG est aussi reconnu comme du XML, du HTML ou du texte : App\Service\SvgSanitizer tranche. */
    private const SVG_TYPES = ['image/svg+xml', 'image/svg', 'text/xml', 'application/xml', 'text/html', 'text/plain'];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $code = [
            'spellcheck' => 'false',
            'autocapitalize' => 'off',
            'autocomplete' => 'off',
            'wrap' => 'off',
            'data-action' => 'input->onepage-editor#refresh',
        ];

        $builder
            ->add('title', TextType::class, [
                'label' => 'Titre',
                'help' => 'Affiché dans l\'onglet du navigateur et au survol du logo.',
                'attr' => ['maxlength' => 120],
            ])
            ->add('slug', TextType::class, [
                'label' => 'Adresse',
                'required' => false,
                'help' => 'Laissée vide : tirée du titre. Adresse finale : /votre-adresse, par exemple /vodundays. La changer casse les liens déjà partagés.',
            ])
            ->add('metaDescription', TextareaType::class, [
                'label' => 'Description (Google et partages)',
                'required' => false,
                'attr' => ['rows' => 2, 'maxlength' => 200],
            ])
            ->add('published', CheckboxType::class, [
                'label' => 'Publiée',
                'required' => false,
                'help' => 'Non publiée, la page n\'est visible que de vous et son logo n\'apparaît pas dans l\'en-tête.',
            ])
            ->add('html', TextareaType::class, [
                'label' => 'HTML',
                'trim' => false,
                'attr' => $code + ['rows' => 22, 'data-onepage-editor-target' => 'html'],
            ])
            ->add('css', TextareaType::class, [
                'label' => 'CSS',
                'required' => false,
                'trim' => false,
                'attr' => $code + ['rows' => 22, 'data-onepage-editor-target' => 'css'],
            ])
            ->add('formFields', CollectionType::class, [
                'label' => false,
                'entry_type' => OnePageFieldType::class,
                'entry_options' => ['label' => false],
                'allow_add' => true,
                'allow_delete' => true,
                'error_bubbling' => false,
                'constraints' => [new Callback(static function (?array $fields, ExecutionContextInterface $context): void {
                    $names = array_filter(array_column($fields ?? [], 'name'));
                    if (\count($names) !== \count(array_unique($names))) {
                        $context->addViolation('Deux champs ont le même nom dans le HTML : chaque nom doit être unique.');
                    }
                })],
            ])
            ->add('logoFile', FileType::class, [
                'label' => 'Logo',
                'mapped' => false,
                'required' => false,
                'help' => 'SVG, PNG, JPEG, WebP ou GIF animé, 1 Mo maximum. De préférence carré, 200 × 200 px, sur fond transparent et lisible en thème clair comme en thème sombre. Il est chargé sur toutes les pages du site : gardez un GIF léger.',
                'attr' => ['accept' => '.svg,image/svg+xml,image/png,image/jpeg,image/webp,image/gif'],
                'constraints' => [
                    new File(
                        maxSize: '1M',
                        extensions: [
                            'svg' => self::SVG_TYPES,
                            'png' => self::RASTER_TYPES,
                            'jpg' => self::RASTER_TYPES,
                            'jpeg' => self::RASTER_TYPES,
                            'webp' => self::RASTER_TYPES,
                            'gif' => self::RASTER_TYPES,
                        ],
                        extensionsMessage: 'Veuillez téléverser une image valide (SVG, PNG, JPEG, WebP ou GIF).',
                        mimeTypesMessage: 'Veuillez téléverser une image valide (SVG, PNG, JPEG, WebP ou GIF).',
                    ),
                ],
            ])
            ->add('logoEffect', EnumType::class, [
                'class' => LogoEffect::class,
                'label' => 'Animation du logo',
                'choice_label' => static fn (LogoEffect $effect): string => $effect->label(),
            ])
            ->add('headerSlot', ChoiceType::class, [
                'label' => 'Place à côté du menu',
                'required' => false,
                'placeholder' => 'Ne pas afficher',
                'choices' => ['Icône 1 (à gauche)' => 1, 'Icône 2 (à droite)' => 2],
                'help' => 'Si la place est déjà prise, cette one-page remplace l\'autre dès qu\'elle est publiée.',
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => OnePage::class]);
    }
}
