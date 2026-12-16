<?php

namespace App\Service;

/**
 * Nettoie un SVG envoyé dans l'admin. Affiché par <img>, un SVG n'exécute
 * rien ; ouvert directement à son adresse, il agirait comme une page du site.
 * On retire donc scripts, attributs « on… », liens et contenus étrangers. Les
 * animations CSS et SMIL sont gardées.
 */
final class SvgSanitizer
{
    private const SVG_NS = 'http://www.w3.org/2000/svg';

    /** Comparés en minuscules. */
    private const FORBIDDEN_ELEMENTS = ['script', 'foreignobject', 'handler', 'listener', 'iframe', 'embed', 'object', 'audio', 'video'];

    /**
     * @throws \InvalidArgumentException si le fichier n'est pas un SVG utilisable
     */
    public function sanitize(string $svg): string
    {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = '' !== trim($svg) && $document->loadXML($svg, \LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $document->documentElement;
        if (!$loaded || null === $root || 'svg' !== $root->localName || self::SVG_NS !== $root->namespaceURI) {
            throw new \InvalidArgumentException('Ce fichier SVG est illisible.');
        }
        if (($document->doctype?->entities->length ?? 0) > 0) {
            throw new \InvalidArgumentException('Ce SVG contient des entités XML : réexportez-le en « SVG simple » ou « SVG optimisé ».');
        }

        // Tout ce qui entoure la racine part avec l'ancien document : DOCTYPE, feuilles de style XSLT.
        $clean = new \DOMDocument('1.0', 'UTF-8');
        $root = $clean->importNode($root, true);
        $clean->appendChild($root);

        $xpath = new \DOMXPath($clean);
        foreach (iterator_to_array($xpath->query('//processing-instruction() | //comment()')) as $node) {
            $node->parentNode?->removeChild($node);
        }
        foreach (iterator_to_array($xpath->query('//*')) as $element) {
            if ($this->isForbidden($element)) {
                $element->parentNode?->removeChild($element);
                continue;
            }
            foreach (iterator_to_array($element->attributes) as $attribute) {
                $name = strtolower($attribute->localName);
                if (str_starts_with($name, 'on') || ('href' === $name && !$this->isSafeReference($attribute->value))) {
                    $element->removeAttributeNode($attribute);
                }
            }
        }

        // Sans viewBox, le dessin serait rogné au lieu d'être mis à l'échelle.
        $width = (float) $root->getAttribute('width');
        $height = (float) $root->getAttribute('height');
        if (!$root->hasAttribute('viewBox') && $width > 0 && $height > 0 && !str_contains($root->getAttribute('width').$root->getAttribute('height'), '%')) {
            $root->setAttribute('viewBox', \sprintf('0 0 %s %s', $width, $height));
        }

        return (string) $clean->saveXML();
    }

    private function isForbidden(\DOMElement $element): bool
    {
        if (self::SVG_NS !== $element->namespaceURI || \in_array(strtolower($element->localName), self::FORBIDDEN_ELEMENTS, true)) {
            return true;
        }

        // <set>/<animate> peuvent écrire un lien « javascript: » ou un attribut « on… » après coup.
        $target = strtolower(trim($element->getAttribute('attributeName')));

        return str_ends_with($target, 'href') || str_starts_with($target, 'on');
    }

    /** Renvoi interne (#dégradé) ou image matricielle incluse dans le fichier. */
    private function isSafeReference(string $value): bool
    {
        return 1 === preg_match('~^\s*(?:#|data:image/(?:png|jpe?g|gif|webp)[;,])~i', $value);
    }
}
