<?php

namespace App\Entity\Enum;

/**
 * Catégorie d'une annonce. Les offres d'emploi et de stage (Job) ont leur
 * propre rubrique, « Focus emploi » (/focus-emploi) ; les autres catégories
 * restent sur la page « Annonces & Opportunités » (/annonces). Le dépôt, le
 * paiement, la validation et les options d'accueil sont les mêmes pour toutes.
 */
enum AnnouncementCategory: string
{
    case Job = 'emploi';
    case Tender = 'appel-offres';
    case Training = 'bourse-formation';
    case Event = 'evenement';
    case Other = 'annonce';

    public function label(): string
    {
        return match ($this) {
            self::Job => 'Emploi & stage',
            self::Tender => "Appel d'offres",
            self::Training => 'Bourse & formation',
            self::Event => 'Événement',
            self::Other => 'Annonce',
        };
    }

    /** L'annonce relève de la rubrique « Focus emploi ». */
    public function isFocusEmploi(): bool
    {
        return self::Job === $this;
    }
}
