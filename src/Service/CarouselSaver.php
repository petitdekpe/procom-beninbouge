<?php

namespace App\Service;

use App\Entity\Carousel;
use App\Entity\Enum\ArticleStatus;
use App\Repository\CarouselRepository;

/**
 * Complète un carrousel avant son enregistrement : ordre des images, slug,
 * métadonnées et date de publication. Rien de ce qui est déjà saisi n'est
 * écrasé. Même rôle que App\Service\RecapSaver.
 */
final class CarouselSaver
{
    public function __construct(
        private CarouselRepository $carouselRepository,
        private SeoMetadataGenerator $seo,
        private UnicodeStyleNormalizer $unicodeStyles,
    ) {
    }

    public function prepare(Carousel $carousel): void
    {
        // Faux gras/italiques Unicode collés depuis Facebook ou WhatsApp ramenés
        // à du vrai texte, avant le slug et les meta.
        $this->unicodeStyles->normalizeCarousel($carousel);

        // Les images gardent l'ordre choisi : rang 0, 1, 2… sans trou ni doublon.
        $slides = $carousel->getSlides()->toArray();
        usort($slides, static fn ($a, $b): int => [$a->getSortOrder(), $a->getId() ?? \PHP_INT_MAX] <=> [$b->getSortOrder(), $b->getId() ?? \PHP_INT_MAX]);
        foreach ($slides as $rank => $slide) {
            $slide->setSortOrder($rank);
        }

        if (!$carousel->getSlug() && $carousel->getTitle()) {
            $carousel->setSlug($this->seo->uniqueSlug(
                $carousel->getTitle(),
                function (string $candidate) use ($carousel): bool {
                    $existing = $this->carouselRepository->findOneBy(['slug' => $candidate]);

                    return null !== $existing && $existing !== $carousel;
                },
            ));
        }

        if (!$carousel->getMetaTitle() && $carousel->getTitle()) {
            $carousel->setMetaTitle($this->seo->metaTitle($carousel->getTitle()));
        }

        if (!$carousel->getMetaDescription()) {
            $source = $carousel->getContent() ? html_entity_decode((string) $carousel->getContent(), \ENT_QUOTES | \ENT_HTML5) : $carousel->getTitle();
            if ($source) {
                $carousel->setMetaDescription($this->seo->metaDescription($source));
            }
        }

        if (ArticleStatus::Published === $carousel->getStatus() && !$carousel->getPublishedAt()) {
            $carousel->setPublishedAt(new \DateTimeImmutable());
        }
    }
}
