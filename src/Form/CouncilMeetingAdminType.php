<?php

namespace App\Form;

use App\Entity\CouncilMeeting;
use App\Entity\Enum\ArticleStatus;
use App\Service\DocumentLibrary;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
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
                'help' => 'Le titre est généré à partir de la date : « Conseil des ministres du mercredi 2 décembre 2026 ».',
            ])
            ->add('summary', TextareaType::class, [
                'label' => 'Présentation',
                'required' => false,
                'attr' => ['rows' => 6],
                'help' => 'Quelques lignes sur les principales décisions : affichées sur l\'accueil et en tête de la page du conseil (texte brut).',
            ])
            ->add('reportFile', FileType::class, [
                'label' => $options['has_report'] ? 'Remplacer le compte rendu' : 'Compte rendu (fichier à télécharger)',
                'required' => false,
                'mapped' => false,
                'help' => DocumentLibrary::ALLOWED_FORMATS_LABEL.', '.str_replace('M', ' Mo', DocumentLibrary::MAX_SIZE).' maximum.'
                    .($options['has_report'] ? ' Le lien de téléchargement reste le même.' : ' Obligatoire : sans compte rendu, le conseil n\'est pas affiché sur le site.'),
                'constraints' => [DocumentLibrary::fileConstraint()],
            ])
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
            'has_report' => false,
        ]);
        $resolver->setAllowedTypes('has_report', 'bool');
    }
}
