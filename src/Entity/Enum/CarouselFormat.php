<?php

namespace App\Entity\Enum;

/**
 * Format d'affichage d'un carrousel. Comme sur Instagram, toutes les images
 * d'un carrousel partagent le même cadre : on choisit celui dans lequel elles
 * ont été conçues (en général 4:5, le format portrait d'Instagram).
 */
enum CarouselFormat: string
{
    case Portrait = 'portrait';
    case Square = 'square';
    case Landscape = 'landscape';

    public function label(): string
    {
        return match ($this) {
            self::Portrait => 'Portrait 4:5 (1080 × 1350 px)',
            self::Square => 'Carré 1:1 (1080 × 1080 px)',
            self::Landscape => 'Paysage 1,91:1 (1080 × 566 px)',
        };
    }

    /** Valeur de la propriété CSS aspect-ratio. */
    public function cssRatio(): string
    {
        return match ($this) {
            self::Portrait => '4 / 5',
            self::Square => '1 / 1',
            self::Landscape => '1.91 / 1',
        };
    }
}
