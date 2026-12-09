<?php

namespace App\Service;

use App\Entity\Enum\ArticleStatus;
use App\Entity\Recap;
use App\Repository\RecapRepository;

/**
 * Complète un récap avant son enregistrement, depuis le back-office comme
 * depuis l'application mobile : couverture, slug, métadonnées et date de
 * publication. Rien de ce qui est déjà saisi n'est écrasé.
 */
final class RecapSaver
{
    public function __construct(
        private RecapRepository $recapRepository,
        private RecapCoverResolver $coverResolver,
        private SeoMetadataGenerator $seo,
        private UnicodeStyleNormalizer $unicodeStyles,
    ) {
    }

    public function prepare(Recap $recap): void
    {
        $this->coverResolver->apply($recap);

        // Comme pour les articles : faux gras/italiques Unicode collés depuis
        // Facebook ou WhatsApp ramenés à du vrai texte, avant le slug et les meta.
        $this->unicodeStyles->normalizeRecap($recap);

        if (!$recap->getSlug() && $recap->getTitle()) {
            $recap->setSlug($this->seo->uniqueSlug(
                $recap->getTitle(),
                function (string $candidate) use ($recap): bool {
                    $existing = $this->recapRepository->findOneBy(['slug' => $candidate]);

                    return null !== $existing && $existing !== $recap;
                },
            ));
        }

        if (!$recap->getMetaTitle() && $recap->getTitle()) {
            $recap->setMetaTitle($this->seo->metaTitle($recap->getTitle()));
        }

        if (!$recap->getMetaDescription() && $recap->getContent()) {
            $recap->setMetaDescription($this->seo->metaDescription($recap->getContent()));
        }

        if (ArticleStatus::Published === $recap->getStatus() && !$recap->getPublishedAt()) {
            $recap->setPublishedAt(new \DateTimeImmutable());
        }
    }
}
