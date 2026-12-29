<?php

namespace App\Twig;

use App\Service\ImageVariantGenerator;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

/**
 * url|thumb(640) : version réduite d'une image locale pour les vignettes
 * (voir App\Service\ImageVariantGenerator) ; l'URL d'origine sinon.
 * image_size(url) : { width, height } d'une image locale, ou null.
 */
final class ImageVariantExtension extends AbstractExtension
{
    public function __construct(private readonly ImageVariantGenerator $generator)
    {
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('thumb', $this->generator->forWidth(...)),
        ];
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('image_size', $this->generator->size(...)),
        ];
    }
}
