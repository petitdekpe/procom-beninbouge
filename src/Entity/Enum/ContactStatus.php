<?php

namespace App\Entity\Enum;

/**
 * Qualification d'un message reçu via « Nous joindre ». « Spam » est posé
 * automatiquement à la réception (App\Contact\SpamDetector) ou à la main.
 */
enum ContactStatus: string
{
    case New = 'new';
    case InProgress = 'in_progress';
    case Done = 'done';
    case Spam = 'spam';

    public function label(): string
    {
        return match ($this) {
            self::New => 'Nouveau',
            self::InProgress => 'En cours',
            self::Done => 'Traité',
            self::Spam => 'Spam',
        };
    }
}
