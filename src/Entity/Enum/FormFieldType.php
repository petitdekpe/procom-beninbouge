<?php

namespace App\Entity\Enum;

/** Types de champ d'un formulaire de one-page (App\Entity\OnePage::$formFields). */
enum FormFieldType: string
{
    case Text = 'text';
    case Textarea = 'textarea';
    case Phone = 'tel';
    case Email = 'email';
    case Choice = 'choice';
    case Choices = 'choices';
    case Checkbox = 'checkbox';

    public function label(): string
    {
        return match ($this) {
            self::Text => 'Texte court',
            self::Textarea => 'Texte long',
            self::Phone => 'Téléphone',
            self::Email => 'E-mail',
            self::Choice => 'Choix unique',
            self::Choices => 'Choix multiple',
            self::Checkbox => 'Case à cocher (oui / non)',
        };
    }

    public function hasOptions(): bool
    {
        return self::Choice === $this || self::Choices === $this;
    }

    /** Longueur acceptée quand le champ n'en fixe pas. */
    public function defaultMaxLength(): int
    {
        return match ($this) {
            self::Textarea => 2000,
            self::Email => 180,
            self::Phone => 30,
            default => 255,
        };
    }
}
