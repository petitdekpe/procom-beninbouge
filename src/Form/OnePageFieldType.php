<?php

namespace App\Form;

use App\Entity\Enum\FormFieldType;
use App\Entity\OnePage;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Validator\Constraints as Assert;

/** Un champ du formulaire d'une one-page. Ses données sont un tableau, voir OnePage::$formFields. */
final class OnePageFieldType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $types = [];
        foreach (FormFieldType::cases() as $type) {
            $types[$type->label()] = $type->value;
        }

        $builder
            ->add('label', TextType::class, [
                'label' => 'Libellé',
                'help' => 'Titre de la colonne dans les réponses.',
                'attr' => ['maxlength' => 100],
                'constraints' => [new Assert\NotBlank(message: 'Donnez un libellé au champ.'), new Assert\Length(max: 100)],
            ])
            ->add('name', TextType::class, [
                'label' => 'Nom dans le HTML',
                'help' => 'L\'attribut name du champ : minuscules, chiffres et _. Le changer sépare les anciennes réponses des nouvelles.',
                'attr' => ['maxlength' => 50, 'pattern' => '[a-z][a-z0-9_]*', 'spellcheck' => 'false', 'autocapitalize' => 'off'],
                'constraints' => [
                    new Assert\NotBlank(message: 'Donnez un nom au champ.'),
                    new Assert\Length(max: 50),
                    new Assert\Regex(pattern: '/^[a-z][a-z0-9_]*$/', message: 'Utilisez des minuscules sans accent, des chiffres et _, en commençant par une lettre.'),
                    new Assert\NotEqualTo(value: OnePage::HONEYPOT_FIELD, message: 'Le nom « site » est réservé au champ piège. Choisissez par exemple « site_web ».'),
                ],
            ])
            ->add('type', ChoiceType::class, ['label' => 'Type', 'choices' => $types])
            ->add('maxLength', IntegerType::class, [
                'label' => 'Longueur maximale',
                'required' => false,
                'help' => 'Facultatif, pour les textes.',
                'attr' => ['min' => 1, 'max' => 5000],
                'constraints' => [new Assert\Range(min: 1, max: 5000)],
            ])
            ->add('options', TextareaType::class, [
                'label' => 'Choix possibles',
                'required' => false,
                'help' => 'Pour les choix unique et multiple, un par ligne.',
                'attr' => ['rows' => 3],
            ])
            ->add('required', CheckboxType::class, ['label' => 'Obligatoire', 'required' => false])
            ->add('position', HiddenType::class, ['required' => false, 'attr' => ['data-collection-position' => '']])
        ;

        $builder->get('options')->addModelTransformer(new CallbackTransformer(
            static fn (?array $options): string => implode("\n", $options ?? []),
            static fn (?string $text): array => array_values(array_unique(array_filter(array_map(trim(...), explode("\n", (string) $text)), static fn (string $line): bool => '' !== $line))),
        ));

        $builder->addEventListener(FormEvents::POST_SUBMIT, static function (FormEvent $event): void {
            $form = $event->getForm();
            $type = FormFieldType::tryFrom((string) $form->get('type')->getData());
            if (true === $type?->hasOptions() && [] === $form->get('options')->getData()) {
                $form->get('options')->addError(new FormError('Indiquez les choix possibles, un par ligne.'));
            }
        });
    }
}
