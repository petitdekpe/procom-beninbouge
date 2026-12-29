<?php

namespace App\Service;

use Symfony\Component\String\Slugger\AsciiSlugger;

final class SeoMetadataGenerator
{
    private readonly AsciiSlugger $slugger;

    public function __construct()
    {
        $this->slugger = new AsciiSlugger();
    }

    public function slugify(string $text): string
    {
        return $this->slugger->slug($text)->lower()->toString();
    }

    /**
     * @param callable(string): bool $isTaken returns true if the candidate slug is already used
     */
    public function uniqueSlug(string $base, callable $isTaken): string
    {
        $slug = $this->slugify($base);
        $candidate = $slug;
        $suffix = 2;

        while ($isTaken($candidate)) {
            $candidate = sprintf('%s-%d', $slug, $suffix);
            ++$suffix;
        }

        return $candidate;
    }

    public function metaTitle(string $title, int $maxLength = 60): string
    {
        return self::shorten($title, $maxLength);
    }

    public function metaDescription(string $text, int $maxLength = 155): string
    {
        return self::shorten(self::plainText($text), $maxLength);
    }

    /**
     * Texte brut d'un contenu HTML : une espace avant chaque balise pour ne
     * pas coller les paragraphes, entités décodées (&nbsp;, &amp;…),
     * espaces normalisées.
     */
    public static function plainText(string $html): string
    {
        $text = strip_tags(str_replace('<', ' <', $html));
        $text = html_entity_decode($text, \ENT_QUOTES | \ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * Raccourcit un texte à $maxLength caractères au plus, « … » compris,
     * sans couper de mot : on s'arrête à la dernière espace (sauf mot
     * démesuré) et on retire la ponctuation pendante. Une coupe qui tombe
     * juste après une phrase complète se passe de points de suspension.
     */
    public static function shorten(string $text, int $maxLength): string
    {
        $text = trim($text);
        if (mb_strlen($text) <= $maxLength) {
            return $text;
        }

        $head = mb_substr($text, 0, $maxLength - 1);
        $endsOnWord = 1 === preg_match('/^\s/u', mb_substr($text, $maxLength - 1, 1));
        if (!$endsOnWord) {
            $space = mb_strrpos($head, ' ');
            if (false !== $space && $space >= intdiv($maxLength, 2)) {
                $head = mb_substr($head, 0, $space);
            }
        }

        $head = (string) preg_replace('/[\s,;:\-–—(«"\'’]+$/u', '', $head);

        return preg_match('/[.!?»]$/u', $head) ? $head : $head.'…';
    }
}
