<?php

namespace App\Entity\Enum;

/**
 * Où une publicité ou une annonce est vue sur le site : source unique pour
 * la mesure (App\Controller\AdTrackingController), les bannières
 * (HomeBanner::$placement) et le rapport de la régie. Les mêmes valeurs
 * figurent dans les attributs data-ad-tracker-placement-value des templates.
 */
enum AdPlacement: string
{
    // Publicités (HomeBanner).
    case HomeSlider = 'home_slider';
    case HomeMid = 'home_mid';
    case ArticleMid = 'article_mid';
    case ArticleInline = 'article_inline';
    case CategoryPage = 'category_page';

    // Annonces payantes (Announcement) ; detail = la page de l'annonce elle-même.
    case HomeCard = 'home_card';
    case Popup = 'popup';
    case List = 'list';
    case Detail = 'detail';

    /** Cible de mesure : « banner » (HomeBanner) ou « announcement ». */
    public const TARGET_BANNER = 'banner';
    public const TARGET_ANNOUNCEMENT = 'announcement';

    /**
     * @return list<self>
     */
    public static function forTarget(string $target): array
    {
        return match ($target) {
            self::TARGET_BANNER => self::bannerPlacements(),
            self::TARGET_ANNOUNCEMENT => [self::HomeCard, self::Popup, self::List, self::Detail],
            default => [],
        };
    }

    /**
     * Emplacements qu'une publicité peut occuper.
     *
     * @return list<self>
     */
    public static function bannerPlacements(): array
    {
        return [self::HomeSlider, self::HomeMid, self::ArticleMid, self::ArticleInline, self::CategoryPage];
    }

    public function label(): string
    {
        return match ($this) {
            self::HomeSlider => 'Slider de la page d\'accueil',
            self::HomeMid => 'Milieu de l\'accueil (après les vidéos)',
            self::ArticleMid => 'Dans les articles (après le 3e paragraphe)',
            self::ArticleInline => 'Sous les articles',
            self::CategoryPage => 'Rubriques, mots-clés et « Tous les articles »',
            self::HomeCard => 'Carte de l\'accueil',
            self::Popup => 'Pop-up de l\'accueil',
            self::List => 'Liste des annonces',
            self::Detail => 'Page de l\'annonce',
        };
    }
}
