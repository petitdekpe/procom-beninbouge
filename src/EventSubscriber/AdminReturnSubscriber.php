<?php

namespace App\EventSubscriber;

use App\Admin\AdminReturn;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Après l'enregistrement d'un formulaire de création ou de modification
 * (routes *_new et *_edit), renvoie à la page d'où l'on était parti (voir
 * App\Admin\AdminReturn). Sans origine connue, ou si le contrôleur renvoie
 * volontairement ailleurs (paramètres du site, article d'un conseil…), la
 * redirection d'origine du contrôleur est conservée.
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

        if (
            !$request->isMethod('POST')
            || !$response instanceof RedirectResponse
            || !str_starts_with($route, 'admin_')
            || !AdminReturn::isFormRoute($route)
            || $request->attributes->getBoolean(AdminReturn::KEEP_REDIRECT)
        ) {
            return;
        }

        $back = $this->adminReturn->origin($request);
        $here = parse_url($request->getRequestUri(), \PHP_URL_PATH);
        $target = parse_url($response->getTargetUrl(), \PHP_URL_PATH);

        if (null !== $back && parse_url($back, \PHP_URL_PATH) !== $here && $target !== $here) {
            $response->setTargetUrl($back);
        }
    }
}
