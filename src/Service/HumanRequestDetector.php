<?php

namespace App\Service;

use Symfony\Component\HttpFoundation\Request;

/**
 * Distingue une vraie visite d'un robot : moteurs de recherche et aperçus de
 * liens (WhatsApp, Facebook, X, Telegram…) appellent l'URL dès qu'elle est
 * partagée, sans que personne ne l'ouvre. Sert aux compteurs de
 * téléchargements (documents) et de clics (liens redirigés).
 */
final class HumanRequestDetector
{
    private const BOT_PATTERN = '/bot|crawl|spider|slurp|facebookexternalhit|facebookcatalog|whatsapp|telegram|skypeuripreview|embedly|preview|curl|wget|python-requests|headless/i';

    /** Ne compte pas les requêtes HEAD, ni celles sans User-Agent ou venant d'un robot. */
    public function isHuman(Request $request): bool
    {
        if (!$request->isMethod('GET')) {
            return false;
        }

        $userAgent = (string) $request->headers->get('User-Agent');
        if ('' === $userAgent) {
            return false;
        }

        return 1 !== preg_match(self::BOT_PATTERN, $userAgent);
    }
}
