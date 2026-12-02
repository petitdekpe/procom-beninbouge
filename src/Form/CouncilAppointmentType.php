<?php

namespace App\Form;

use App\Entity\CouncilAppointment;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Une ligne de l'étape « Nominations » (collection de CouncilMeetingAdminType).
 */
final class CouncilAppointmentType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label' => 'Nom',
                'attr' => ['placeholder' => 'Prénom NOM', 'autocomplete' => 'off'],
            ])
            ->add('position', TextType::class, [
                'label' => 'Poste',
                'attr' => ['placeholder' => 'Ex. Directeur général de…', 'autocomplete' => 'off'],
            ])
            ->add('photoFile', AvatarFileType::class, [
                'label' => 'Photo (facultatif)',
                'help' => 'JPEG, PNG, WebP ou GIF, 5 Mo maximum. Visage centré conseillé : la photo est recadrée en carré.',
            ])
            ->add('removePhoto', CheckboxType::class, [
                'label' => 'Retirer la photo',
                'required' => false,
                'mapped' => false,
            ])
            ->add('bio', TextareaType::class, [
                'label' => 'Biographie (facultatif)',
                'required' => false,
                'attr' => ['rows' => 3],
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => CouncilAppointment::class]);
    }
}
