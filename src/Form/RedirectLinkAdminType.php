<?php

namespace App\Form;

use App\Entity\RedirectLink;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\Regex;

final class RedirectLinkAdminType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label' => 'Nom du lien',
                'help' => 'Pour vous repérer dans la liste, il n’apparaît pas pour les visiteurs.',
            ])
            ->add('targetUrl', TextType::class, [
                'label' => 'Adresse de destination',
                'help' => 'Adresse complète (https://…) ou page du site (/conseil-des-ministres). Modifiable à tout moment, le lien court reste le même.',
                'attr' => ['placeholder' => 'https://', 'inputmode' => 'url', 'autocapitalize' => 'off'],
            ])
        ;

        // Le slug se choisit à la création seulement : il ne change plus ensuite.
        if ($options['is_new']) {
            $builder->add('slug', TextType::class, [
                'label' => 'Fin du lien court',
                'required' => false,
                'help' => 'Laissé vide : généré à partir du nom. Le lien sera /liens/ suivi de ce texte.',
                'constraints' => [
                    new Length(max: 160),
                    new Regex(pattern: '/^[A-Za-z0-9]+(?:[-_][A-Za-z0-9]+)*$/', message: 'Lettres, chiffres, tirets et tirets bas uniquement, sans espace.'),
                ],
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => RedirectLink::class,
            'is_new' => false,
        ]);
        $resolver->setAllowedTypes('is_new', 'bool');
    }
}
