<?php

namespace App\Entity\Enum;

/**
 * Animation du logo d'une one-page dans l'en-tête du site. Les valeurs sont
 * les suffixes des classes .bb-header-logo--* (assets/styles/layout.css).
 */
enum LogoEffect: string
{
    case None = 'none';
    case Grow = 'grow';
    case Bounce = 'bounce';
    case Tilt = 'tilt';
    case Pulse = 'pulse';

    public function label(): string
    {
        return match ($this) {
            self::None => 'Aucun (conseillé pour un GIF)',
            self::Grow => 'Grossit au survol',
            self::Bounce => 'Rebondit au survol',
            self::Tilt => 'Se balance au survol',
            self::Pulse => 'Pulse en continu',
        };
    }
}
