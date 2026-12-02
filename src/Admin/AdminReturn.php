<?php

namespace App\Admin;

use Symfony\Component\HttpFoundation\Request;

/**
 * « Retour à la page précédente » de l'administration : l'adresse de la
 * dernière page de consultation visitée (liste, tableau de bord, file de
 * relecture… avec ses paramètres) est gardée dans un cookie, et
 * App\EventSubscriber\AdminReturnSubscriber y renvoie après l'enregistrement
 * d'un formulaire de création ou de modification. Un cookie plutôt que la
 * session : le pare-feu de l'application est sans état.
 *
 * Seules des adresses internes /admin sont acceptées, jamais une adresse
 * externe (pas de redirection ouverte).
 */
final class AdminReturn
{
    public const COOKIE = 'bo_back';

    /** Attribut de requête posé par un contrôleur dont la redirection est voulue : elle n'est pas remplacée par la page mémorisée. */
    public const KEEP_REDIRECT = '_bo_keep_redirect';

    private const MAX_LENGTH = 1500;

    /** Pages d'admin qui sont des formulaires ou des actions : jamais une destination de retour. */
    private const FORM_ROUTE = '/_(new|edit|password|pricing)$|^admin_(profile|account_password|site_settings_edit)$/';

    public static function isRecordable(string $route): bool
    {
        return str_starts_with($route, 'admin_') && 1 !== preg_match(self::FORM_ROUTE, $route);
    }

    public static function isFormRoute(string $route): bool
    {
        return 1 === preg_match('/_(new|edit)$/', $route);
    }

    /**
     * L'adresse de retour mémorisée (chemin et paramètres), ou null.
     */
    public function read(Request $request): ?string
    {
        $value = $request->cookies->get(self::COOKIE);
        if (!\is_string($value)) {
            return null;
        }

        return $this->sanitize(rawurldecode($value));
    }

    public function sanitize(string $path): ?string
    {
        if ('' === $path || \strlen($path) > self::MAX_LENGTH) {
            return null;
        }

        // Interne uniquement : « /admin… », sans « // », barre oblique inverse, schéma ni saut de ligne.
        if (!str_starts_with($path, '/admin') || 1 === preg_match('#//|\\|[\x00-\x1f]|^/admin[^/?\#]#', $path)) {
            return null;
        }

        return $path;
    }
}
