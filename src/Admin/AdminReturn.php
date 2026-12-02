<?php

namespace App\Admin;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Exception\ExceptionInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * « Retour à la page d'où l'on vient » de l'administration. Chaque formulaire
 * de création ou de modification retient SA propre page d'origine :
 *
 *  - à l'ouverture du formulaire (GET), c'est la page consultée juste avant
 *    (en-tête Referer : liste, tableau de bord, file de relecture… avec ses
 *    filtres), à condition que ce soit une page de consultation de l'admin ;
 *  - le formulaire la porte ensuite dans un champ caché (_bo_back, ajouté par
 *    le script du layout), si bien qu'un envoi refusé pour erreur de saisie la
 *    conserve ;
 *  - après l'enregistrement, App\EventSubscriber\AdminReturnSubscriber y
 *    renvoie.
 *
 * Rien n'est partagé entre onglets ni entre formulaires. Sans origine connue
 * (adresse tapée à la main, lien venu de l'extérieur), le contrôleur garde sa
 * redirection d'origine, vers la liste de son contenu.
 *
 * Seules des adresses internes /admin sont acceptées, jamais une adresse
 * externe (pas de redirection ouverte).
 */
final class AdminReturn
{
    public const FIELD = '_bo_back';

    /** Attribut de requête posé par un contrôleur dont la redirection est voulue : elle n'est pas remplacée. */
    public const KEEP_REDIRECT = '_bo_keep_redirect';

    private const MAX_LENGTH = 1500;

    /** Pages d'admin qui sont des formulaires, exports ou actions : jamais une origine. */
    private const NOT_AN_ORIGIN = '/_(new|edit|password|pricing|export)$|^admin_(profile|account_password|site_settings_edit|editor_upload_image)$/';

    public function __construct(
        private RouterInterface $router,
    ) {
    }

    public static function isFormRoute(string $route): bool
    {
        return 1 === preg_match('/_(new|edit)$/', $route);
    }

    /**
     * La page d'origine du formulaire en cours (chemin et paramètres), ou null.
     */
    public function origin(Request $request): ?string
    {
        // Envoi du formulaire : la valeur qu'il portait depuis son ouverture.
        if ($request->isMethod('POST')) {
            $posted = $request->request->get(self::FIELD);

            return \is_string($posted) ? $this->sanitize($posted) : null;
        }

        return $this->fromReferer($request);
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

    private function fromReferer(Request $request): ?string
    {
        $referer = (string) $request->headers->get('Referer');
        $parts = '' === $referer ? false : parse_url($referer);
        if (!\is_array($parts) || !isset($parts['path'])) {
            return null;
        }

        // Une page d'un autre site n'est jamais une origine.
        if (isset($parts['host']) && 0 !== strcasecmp($parts['host'], $request->getHost())) {
            return null;
        }

        $path = $parts['path'].(isset($parts['query']) ? '?'.$parts['query'] : '');
        $path = $this->sanitize($path);
        if (null === $path || $parts['path'] === $request->getPathInfo() || !$this->isConsultationPage($parts['path'])) {
            return null;
        }

        return $path;
    }

    /**
     * Une page qu'on lit (liste, tableau de bord…), pas un formulaire ni un export.
     */
    private function isConsultationPage(string $path): bool
    {
        $context = $this->router->getContext();
        $method = $context->getMethod();
        $context->setMethod('GET');
        try {
            $route = (string) ($this->router->match($path)['_route'] ?? '');
        } catch (ExceptionInterface) {
            return false;
        } finally {
            $context->setMethod($method);
        }

        return str_starts_with($route, 'admin_') && 1 !== preg_match(self::NOT_AN_ORIGIN, $route);
    }
}
