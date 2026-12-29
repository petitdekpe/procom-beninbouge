<?php

namespace App\Twig;

use App\Entity\Article;
use App\Service\ArticleStructuredData;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * article_structured_data(article) : le JSON-LD de la page article
 * (voir App\Service\ArticleStructuredData).
 */
final class StructuredDataExtension extends AbstractExtension
{
    public function __construct(private readonly ArticleStructuredData $articleStructuredData)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('article_structured_data', $this->articleStructuredData->build(...)),
        ];
    }
}
