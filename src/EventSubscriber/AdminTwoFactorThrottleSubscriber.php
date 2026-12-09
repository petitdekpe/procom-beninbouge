<?php

namespace App\EventSubscriber;

use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvent;
use Scheb\TwoFactorBundle\Security\TwoFactor\Event\TwoFactorAuthenticationEvents;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Frein aux essais de codes de la double authentification : sans lui, quelqu'un
 * qui connaît le mot de passe pourrait tester les codes à 6 chiffres en série.
 *
 * Seuls les codes FAUX comptent (limiteur « admin_two_factor », par adresse IP) :
 * toute une rédaction derrière la même connexion peut se connecter le matin
 * sans se bloquer. Une fois le plafond atteint, la saisie est refusée, même
 * avec le bon code, jusqu'à la fin de la fenêtre.
 */
final class AdminTwoFactorThrottleSubscriber implements EventSubscriberInterface
{
    private const CHECK_ROUTE = '2fa_login_check';
    private const FORM_ROUTE = '2fa_login';

    public function __construct(
        #[Autowire(service: 'limiter.admin_two_factor')]
        private RateLimiterFactory $limiter,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Après le routeur (priorité 32, fixe « _route »), avant le pare-feu (8).
            KernelEvents::REQUEST => ['onRequest', 16],
            TwoFactorAuthenticationEvents::FAILURE => 'onFailure',
        ];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$request->isMethod('POST') || self::CHECK_ROUTE !== $request->attributes->get('_route')) {
            return;
        }

        // consume(0) : lecture seule, rien n'est décompté ici.
        if ($this->limiter->create($this->key($request))->consume(0)->getRemainingTokens() < 1) {
            if ($request->hasSession()) {
                $request->getSession()->getFlashBag()->add('error', 'Trop de codes erronés. Réessayez dans quelques minutes.');
            }
            $event->setResponse(new RedirectResponse($this->urlGenerator->generate(self::FORM_ROUTE)));
        }
    }

    public function onFailure(TwoFactorAuthenticationEvent $event): void
    {
        $this->limiter->create($this->key($event->getRequest()))->consume();
    }

    private function key(Request $request): string
    {
        return hash('sha256', 'admin_two_factor|'.$request->getClientIp());
    }
}
