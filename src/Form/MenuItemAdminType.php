<?php

namespace App\Form;

use App\Entity\Enum\MenuIcon;
use App\Entity\MenuItem;
use App\Service\MenuBuilder;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\File;

final class MenuItemAdminType extends AbstractType
{
    private const RASTER_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /** Selon son contenu, un SVG est aussi reconnu comme du XML, du HTML ou du texte : App\Service\SvgSanitizer tranche. */
    private const SVG_TYPES = ['image/svg+xml', 'image/svg', 'text/xml', 'application/xml', 'text/html', 'text/plain'];

    public function __construct(
        private MenuBuilder $menuBuilder,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var MenuItem $item */
        $item = $options['data'];

        $targets = $this->menuBuilder->targetChoices();
        // Contenu dépublié ou supprimé depuis : la destination reste choisie tant qu'on ne la change pas.
        if (null !== $item->getTarget() && !\in_array($item->getTarget(), array_merge(...array_values($targets)), true)) {
            $targets['Autre']['Destination actuelle (introuvable ou non publiée)'] = $item->getTarget();
        }

        $builder
            ->add('label', TextType::class, [
                'label' => 'Nom',
                'help' => 'À remplir même si un logo le remplace : il est affiché au survol et lu par les lecteurs d\'écran.',
                'attr' => ['maxlength' => 60],
            ])
            ->add('target', ChoiceType::class, [
                'label' => 'Destination',
                'required' => false,
                'placeholder' => 'Aucune : simple titre de sous-menu',
                'choices' => $targets,
            ])
            ->add('url', TextType::class, [
                'label' => 'Autre adresse',
                'required' => false,
                'help' => 'Utilisée si la destination est « Autre adresse » : https://… ou une page du site (/ma-page).',
                'attr' => ['placeholder' => 'https://', 'inputmode' => 'url', 'autocapitalize' => 'off'],
            ])
        ;

        // Deux niveaux au plus : une entrée qui a un sous-menu reste dans le menu principal.
        if (!$options['has_children']) {
            $builder->add('parent', ChoiceType::class, [
                'label' => 'Emplacement',
                'required' => false,
                'placeholder' => 'Menu principal',
                'choices' => $options['parents'],
                'choice_value' => 'id',
                'choice_label' => static fn (MenuItem $parent): string => \sprintf('Dans le sous-menu de « %s »', $parent->getLabel()),
            ]);
        }

        $builder
            ->add('enabled', CheckboxType::class, ['label' => 'Affichée sur le site', 'required' => false])
            ->add('icon', EnumType::class, [
                'class' => MenuIcon::class,
                'label' => 'Icône',
                'required' => false,
                'placeholder' => 'Aucune',
                'choice_label' => static fn (MenuIcon $icon): string => $icon->label(),
                'help' => 'Elle prend la couleur du menu, en thème clair comme en thème sombre.',
            ])
            ->add('imageFile', FileType::class, $this->imageOptions(
                'Logo',
                'SVG, PNG, JPEG ou WebP, 1 Mo maximum, sur fond transparent. Il passe avant l\'icône.',
            ))
            ->add('imageDarkFile', FileType::class, $this->imageOptions(
                'Logo pour fond sombre',
                'Facultatif : version claire du logo, pour le thème sombre et pour l\'entrée de la page en cours.',
            ))
        ;
        if (null !== $item->getImage()) {
            $builder->add('removeImages', CheckboxType::class, ['label' => 'Retirer le logo (les deux versions)', 'mapped' => false, 'required' => false]);
        }
        $builder->add('showLabel', CheckboxType::class, [
            'label' => 'Afficher aussi le nom',
            'required' => false,
            'help' => 'Décochée, l\'icône ou le logo remplace le texte.',
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => MenuItem::class,
            'parents' => [],
            'has_children' => false,
        ]);
    }

    /** @return array<string, mixed> */
    private function imageOptions(string $label, string $help): array
    {
        $message = 'Veuillez téléverser une image valide (SVG, PNG, JPEG ou WebP).';

        return [
            'label' => $label,
            'mapped' => false,
            'required' => false,
            'help' => $help,
            'attr' => ['accept' => '.svg,image/svg+xml,image/png,image/jpeg,image/webp'],
            'constraints' => [
                new File(
                    maxSize: '1M',
                    extensions: ['svg' => self::SVG_TYPES, 'png' => self::RASTER_TYPES, 'jpg' => self::RASTER_TYPES, 'jpeg' => self::RASTER_TYPES, 'webp' => self::RASTER_TYPES],
                    extensionsMessage: $message,
                    mimeTypesMessage: $message,
                ),
            ],
        ];
    }
}
