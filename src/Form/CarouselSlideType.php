<?php

namespace App\Form;

use App\Entity\CarouselSlide;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Une image de l'étape « Images » (collection de CarouselAdminType) : sa
 * description et son rang. Le rang est un champ masqué que le navigateur
 * remet à jour quand on déplace l'image (voir collection_controller.js).
 */
final class CarouselSlideType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('alt', TextType::class, [
                'label' => 'Description de l\'image',
                'required' => false,
                'attr' => ['placeholder' => 'Pour les lecteurs d\'écran (facultatif)', 'autocomplete' => 'off', 'maxlength' => 255],
            ])
            ->add('sortOrder', IntegerType::class, [
                'label' => false,
                'attr' => ['data-collection-position' => ''],
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => CarouselSlide::class]);
    }
}
