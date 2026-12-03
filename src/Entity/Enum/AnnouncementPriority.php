<?php

namespace App\Entity\Enum;

/**
 * Priorité d'une annonce, fixée par la rédaction (jamais par l'annonceur).
 *
 * Elle joue sur trois endroits :
 * - la page Annonces et les cartes de l'accueil : les plus prioritaires
 *   passent devant, à priorité égale la plus récente d'abord ;
 * - le pop-up de l'accueil : le tirage au sort de l'ordre des slides est
 *   pondéré (weight()), une annonce prioritaire a donc plus de chances
 *   d'ouvrir le slider et d'y figurer, sans jamais en exclure une autre ;
 * - le badge « À la une » sur la carte, réservé au niveau le plus haut.
 *
 * Valeurs entières : l'ordre SQL (ORDER BY priority DESC) suit l'ordre de priorité.
 */
enum AnnouncementPriority: int
{
    case Normal = 0;
    case High = 1;
    case Featured = 2;

    public function label(): string
    {
        return match ($this) {
            self::Normal => 'Normale',
            self::High => 'Haute',
            self::Featured => 'À la une',
        };
    }

    /** Poids dans le tirage au sort du pop-up. */
    public function weight(): int
    {
        return match ($this) {
            self::Normal => 1,
            self::High => 3,
            self::Featured => 8,
        };
    }

    /** Explication affichée sous le champ du formulaire d'admin. */
    public static function help(): string
    {
        return 'Normale : ordre d\'arrivée. Haute : devant les annonces normales, et plus souvent en premier dans le pop-up. À la une : tout en haut, badge « À la une » et très souvent en premier dans le pop-up.';
    }
}
