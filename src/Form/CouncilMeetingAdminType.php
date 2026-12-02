<?php

namespace App\Form;

use App\Entity\CouncilAppointment;
use App\Entity\CouncilMeeting;
use App\Entity\Enum\ArticleStatus;
use App\Service\DocumentLibrary;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class CouncilMeetingAdminType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('slug', TextType::class, [
                'label' => 'Slug',
                'required' => false,
                'help' => 'Laissé vide : généré automatiquement à partir du titre.',
            ])
            ->add('meetingDate', DateType::class, [
                'label' => 'Date du conseil',
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'attr' => [
                    'data-council-date-target' => 'input',
                    'data-action' => 'input->council-date#update change->council-date#update',
                ],
                'help' => 'Le titre du conseil est généré à partir de la date.',
            ])
            ->add('showSummary', CheckboxType::class, [
                'label' => 'Afficher la présentation sur le site',
                'required' => false,
                'help' => 'Décochée, la présentation est conservée mais ne s\'affiche ni sur l\'accueil ni sur la page du conseil.',
            ])
            ->add('summary', TextareaType::class, [
                'label' => 'Présentation',
                'required' => false,
                'attr' => [
                    'rows' => 14,
                    'data-controller' => 'rich-text',
                    'data-rich-text-upload-url-value' => '/admin/editor/upload-image',
                    'data-rich-text-collapsible-value' => 'true',
                ],
                'help' => 'Le texte de la page du conseil (principales décisions, contexte…). Un extrait s\'affiche sur l\'accueil.',
            ])
        ;

        // Nominations : lignes ajoutées / retirées dans le formulaire (collection_controller.js).
        $builder->add('appointments', CollectionType::class, [
            'label' => false,
            'entry_type' => CouncilAppointmentType::class,
            'entry_options' => ['label' => false],
            'allow_add' => true,
            'allow_delete' => true,
            'by_reference' => false,
            'delete_empty' => static fn (?CouncilAppointment $a): bool => null === $a || (null === $a->getName() && null === $a->getPosition()),
            'error_bubbling' => false,
        ]);

        // Deux documents facultatifs, mêmes règles : un fichier remplace l'actuel
        // (le lien de téléchargement reste le même), la case le retire.
        foreach ([
            'decisions' => ['Les grandes décisions', $options['has_decisions']],
            'report' => ['Le compte rendu', $options['has_report']],
        ] as $name => [$label, $has]) {
            $builder
                ->add($name.'File', FileType::class, [
                    'label' => $has ? $label.' : remplacer le fichier' : $label.' (fichier à télécharger)',
                    'required' => false,
                    'mapped' => false,
                    'help' => DocumentLibrary::ALLOWED_FORMATS_LABEL.', '.str_replace('M', ' Mo', DocumentLibrary::MAX_SIZE).' maximum. Facultatif.'
                        .($has ? ' Le lien de téléchargement reste le même.' : ''),
                    'constraints' => [DocumentLibrary::fileConstraint()],
                ])
                ->add('remove'.ucfirst($name), CheckboxType::class, [
                    'label' => 'Retirer ce document',
                    'required' => false,
                    'mapped' => false,
                ])
            ;
        }

        $builder
            ->add('status', ChoiceType::class, [
                'label' => 'Statut',
                'choices' => [
                    'Brouillon' => ArticleStatus::Draft,
                    'Publié' => ArticleStatus::Published,
                ],
                'choice_value' => fn (?ArticleStatus $status) => $status?->value,
                'help' => 'Un conseil publié apparaît en tête de l\'accueil pendant '.CouncilMeeting::FRESH_DAYS.' jours, puis au-dessus de la section « Récap ».',
            ])
            ->add('publishedAt', DateTimeType::class, [
                'label' => 'Date de publication',
                'required' => false,
                'widget' => 'single_text',
                'input' => 'datetime_immutable',
                'help' => 'Laissé vide : réglée automatiquement à la publication. Le décompte des '.CouncilMeeting::FRESH_DAYS.' jours en tête d\'accueil part de cette date.',
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => CouncilMeeting::class,
            'has_decisions' => false,
            'has_report' => false,
        ]);
        $resolver->setAllowedTypes('has_decisions', 'bool');
        $resolver->setAllowedTypes('has_report', 'bool');
    }
}
