<?php

namespace App\EventSubscriber;

use App\Admin\AdminReturn;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Retient la dernière page de consultation de l'administration et y renvoie
 * après l'enregistrement d'un formulaire (routes *_new et *_edit), où que
 * l'on soit parti : liste, tableau de bord, file de relecture… Sans page
 * mémorisée, ou si le contrôleur renvoie volontairement sur la page même
 * (paramètres du site), le comportement d'origine est conservé.
 */
final class AdminReturnSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private AdminReturn $adminReturn,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => 'onResponse'];
    }

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        $response = $event->getResponse();
        $route = (string) $request->attributes->get('_route');
        if (!str_starts_with($route, 'admin_')) {
            return;
        }

        // Après un enregistrement réussi : retour à la page d'où l'on vient.
        if ($request->isMethod('POST') && $response instanceof RedirectResponse && AdminReturn::isFormRoute($route)) {
            if ($request->attributes->getBoolean(AdminReturn::KEEP_REDIRECT)) {
                return;
            }

            $back = $this->adminReturn->read($request);
            $here = parse_url($request->getRequestUri(), \PHP_URL_PATH);
            $target = parse_url($response->getTargetUrl(), \PHP_URL_PATH);

            if (null !== $back && parse_url($back, \PHP_URL_PATH) !== $here && $target !== $here) {
                $response->setTargetUrl($back);
            }

            return;
        }

        // Page de consultation affichée normalement : c'est la prochaine « page précédente ».
        if (
            $request->isMethod('GET')
            && 200 === $response->getStatusCode()
            && !$request->isXmlHttpRequest()
            && AdminReturn::isRecordable($route)
            && $this->isHtml($response)
        ) {
            $uri = $this->adminReturn->sanitize($request->getRequestUri());
            if (null !== $uri && $uri !== $this->adminReturn->read($request)) {
                $response->headers->setCookie(new Cookie(AdminReturn::COOKIE, rawurlencode($uri), 0, '/admin', null, $request->isSecure(), true, false, Cookie::SAMESITE_LAX));
            }
        }
    }

    /**
     * Une réponse sans type explicite est du HTML : Symfony ne lui ajoute son
     * « text/html » qu'à l'envoi, après cet événement.
     */
    private function isHtml(Response $response): bool
    {
        $type = (string) $response->headers->get('Content-Type');

        return '' === $type || str_contains($type, 'text/html');
    }
}
