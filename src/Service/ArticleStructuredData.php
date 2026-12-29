<?php

namespace App\Service;

use App\Entity\Article;
use App\Entity\Category;
use App\Entity\Tag;
use App\Repository\SiteSettingsRepository;
use Symfony\Component\Asset\Packages;
use Symfony\Component\HttpFoundation\UrlHelper;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Données structurées schema.org d'une page article, en JSON-LD : l'article
 * (NewsArticle, ou AdvertiserContentArticle pour un publi-reportage), le
 * média qui le publie et le fil d'Ariane. Google s'en sert pour la date, la
 * photo et l'auteur dans ses résultats, Discover et « À la une ».
 * Toutes les adresses sont absolues : Google ignore les chemins relatifs.
 */
final class ArticleStructuredData
{
    /** Google tronque au-delà de 110 caractères. */
    private const HEADLINE_LENGTH = 110;

    public function __construct(
        private readonly UrlGeneratorInterface $urls,
        private readonly UrlHelper $urlHelper,
        private readonly Packages $packages,
        private readonly SiteSettingsRepository $settings,
        private readonly SocialImageGenerator $socialImages,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function build(Article $article): array
    {
        $settings = $this->settings->getSettings();
        $homeUrl = $this->urls->generate('app_home', [], UrlGeneratorInterface::ABSOLUTE_URL);
        $articleUrl = $this->urls->generate('app_article_show', ['slug' => $article->getSlug()], UrlGeneratorInterface::ABSOLUTE_URL);
        $organizationId = $homeUrl.'#organization';

        $author = $article->getAuthor();
        $authorName = $author ? trim($author->getFirstName().' '.$author->getLastName()) : '';
        $published = $article->getPublishedAt();
        $modified = $article->getUpdatedAt();
        if (null !== $published && (null === $modified || $modified < $published)) {
            $modified = $published;
        }
        $description = $article->getMetaDescription() ?: SeoMetadataGenerator::shorten(SeoMetadataGenerator::plainText((string) ($article->getChapo() ?: $article->getContent())), 155);
        $sections = array_map(static fn (Category $c) => $c->getName(), $article->allCategories());
        $keywords = array_map(static fn (Tag $t) => $t->getName(), $article->getTags()->toArray());

        $news = array_filter([
            '@type' => $article->isSponsored() ? 'AdvertiserContentArticle' : 'NewsArticle',
            '@id' => $articleUrl.'#article',
            'mainEntityOfPage' => $articleUrl,
            'url' => $articleUrl,
            'headline' => SeoMetadataGenerator::shorten((string) $article->getTitle(), self::HEADLINE_LENGTH),
            'description' => $description ?: null,
            'image' => $this->images($article->getDisplayCoverImage()) ?: null,
            'datePublished' => $published?->format(\DateTimeInterface::ATOM),
            'dateModified' => $modified?->format(\DateTimeInterface::ATOM),
            'author' => '' !== $authorName
                ? [['@type' => 'Person', 'name' => $authorName]]
                : [['@id' => $organizationId]],
            'publisher' => ['@id' => $organizationId],
            'articleSection' => match (\count($sections)) {
                0 => null,
                1 => $sections[0],
                default => $sections,
            },
            'keywords' => $keywords ? implode(', ', $keywords) : null,
            'inLanguage' => 'fr',
            'isAccessibleForFree' => true,
            'sponsor' => $article->isSponsored() && $article->getSponsor()
                ? ['@type' => 'Organization', 'name' => $article->getSponsor()->getName()]
                : null,
        ], static fn ($value) => null !== $value);

        $logo = $settings->getLogoUrl() ?: $this->packages->getUrl('images/logo-benin-bouge-noir.png');
        $organization = [
            '@type' => 'NewsMediaOrganization',
            '@id' => $organizationId,
            'name' => $settings->getSiteName(),
            'url' => $homeUrl,
            'logo' => ['@type' => 'ImageObject', 'url' => $this->absolute($logo)],
        ];

        $trail = [['Accueil', $homeUrl]];
        if ($category = $article->getCategory()) {
            $trail[] = [$category->getName(), $this->urls->generate('app_category_show', ['slug' => $category->getSlug()], UrlGeneratorInterface::ABSOLUTE_URL)];
        }
        $trail[] = [(string) $article->getTitle(), $articleUrl];

        $breadcrumb = [
            '@type' => 'BreadcrumbList',
            'itemListElement' => array_map(static fn (array $step, int $index) => [
                '@type' => 'ListItem',
                'position' => $index + 1,
                'name' => $step[0],
                'item' => $step[1],
            ], $trail, array_keys($trail)),
        ];

        return [
            '@context' => 'https://schema.org',
            '@graph' => [$news, $organization, $breadcrumb],
        ];
    }

    /**
     * La couverture d'origine et, pour une image du site, sa version
     * 1200 × 630 : Google conseille plusieurs formats de grande taille.
     *
     * @return list<string>
     */
    private function images(?string $cover): array
    {
        if (null === $cover || '' === $cover) {
            return [];
        }

        $images = [$this->absolute($cover)];
        if (null !== $social = $this->socialImages->forPath($cover)) {
            $images[] = $this->absolute($social);
        }

        return array_values(array_unique($images));
    }

    private function absolute(string $path): string
    {
        return preg_match('#^https?://#i', $path) ? $path : $this->urlHelper->getAbsoluteUrl($path);
    }
}
