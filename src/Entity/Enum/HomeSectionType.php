<?php

namespace App\Entity\Enum;

enum HomeSectionType: string
{
    case HeroSlider = 'hero_slider';
    case Banner = 'banner';
    case LatestNews = 'latest_news';
    // Obsolète : plus affichée sur l'accueil, sa ligne est supprimée par
    // la migration Version20261229120000. Le cas reste pour les bases pas
    // encore migrées ; à retirer ensuite.
    case PopularArticles = 'popular_articles';
    case Videos = 'videos';
    case Recap = 'recap';
    case Carousel = 'carousel';
    case Podcasts = 'podcasts';
    case CategoryHighlight = 'category_highlight';
    case Contact = 'contact';
    case Announcements = 'announcements';
}
