<?php

namespace App\Twig;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * rich_text : affiche un texte saisi soit en texte brut (dépôt public d'une
 * annonce, anciennes annonces), soit en HTML par l'éditeur riche de l'admin.
 * Le texte brut est échappé avec ses retours à la ligne ; le HTML passe par
 * le sanitizer app.rich_text_sanitizer (config/packages/html_sanitizer.yaml),
 * qui ne garde que la mise en forme. Jamais de |raw sur ces contenus.
 */
final class RichTextExtension extends AbstractExtension
{
    public function __construct(
        #[Autowire(service: 'html_sanitizer.sanitizer.app.rich_text_sanitizer')]
        private readonly HtmlSanitizerInterface $sanitizer,
        #[Autowire(service: 'html_sanitizer.sanitizer.app.article_sanitizer')]
        private readonly HtmlSanitizerInterface $articleSanitizer,
    ) {
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('rich_text', [$this, 'richText'], ['is_safe' => ['html']]),
            new TwigFilter('article_html', [$this, 'articleHtml'], ['is_safe' => ['html']]),
            new TwigFilter('article_html_split', [$this, 'articleHtmlSplit'], ['is_safe' => ['html']]),
        ];
    }

    /**
     * article_html : le HTML d'un article, d'une page ou d'une version de
     * l'historique, nettoyé par app.article_sanitizer. À utiliser à la place
     * de |raw : un rédacteur ne doit pas pouvoir y glisser de script.
     */
    public function articleHtml(?string $html): string
    {
        return $this->articleSanitizer->sanitize((string) $html);
    }

    /**
     * article_html_split : comme article_html, mais coupé en deux après le
     * N-ième paragraphe de premier niveau non vide, pour glisser une publicité
     * au milieu du texte. Renvoie [début, fin]. Sans coupure possible (article
     * trop court : il faut au moins $minRemaining paragraphes après la
     * coupure, sinon la publicité tomberait contre celle du bas de page), le
     * texte entier est dans [0] et [1] est vide.
     *
     * @return array{0: string, 1: string}
     */
    public function articleHtmlSplit(?string $html, int $afterParagraphs = 3, int $minRemaining = 2): array
    {
        $clean = $this->articleHtml($html);
        if ('' === trim($clean)) {
            return [$clean, ''];
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $doc = new \DOMDocument();
            $loaded = $doc->loadHTML('<?xml encoding="UTF-8"><div>'.$clean.'</div>', \LIBXML_HTML_NOIMPLIED | \LIBXML_HTML_NODEFDTD);
            $root = $loaded ? $doc->getElementsByTagName('div')->item(0) : null;
            if (null === $root) {
                return [$clean, ''];
            }

            $isParagraph = static fn (\DOMNode $n): bool => 'p' === strtolower($n->nodeName)
                && '' !== trim(str_replace("\u{00A0}", ' ', $n->textContent));

            $children = iterator_to_array($root->childNodes, false);
            $paragraphs = 0;
            $cut = null;
            foreach ($children as $i => $child) {
                if ($isParagraph($child)) {
                    ++$paragraphs;
                    if (null === $cut && $paragraphs === $afterParagraphs) {
                        $cut = $i;
                    }
                }
            }
            if (null === $cut || $paragraphs - $afterParagraphs < $minRemaining) {
                return [$clean, ''];
            }

            $head = $tail = '';
            foreach ($children as $i => $child) {
                if ($i <= $cut) {
                    $head .= $doc->saveHTML($child);
                } else {
                    $tail .= $doc->saveHTML($child);
                }
            }

            return [$head, $tail];
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    public function richText(?string $text): string
    {
        $text = (string) $text;

        if (!preg_match('/<[a-z][^>]*>/i', $text)) {
            return nl2br(htmlspecialchars($text, \ENT_QUOTES | \ENT_HTML5, 'UTF-8'), false);
        }

        return $this->sanitizer->sanitize($text);
    }
}
