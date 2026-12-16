<?php

namespace App\EventSubscriber;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * Plafonne les envois (POST) des formulaires et points d'entrée publics, par
 * adresse IP : spam du formulaire de contact et des commentaires, comptes
 * créés en série, annonces (et fichiers) déposées en rafale.
 * Les limites sont dans config/packages/rate_limiter.yaml ; ici, quelle
 * route relève de quel limiteur.
 *
 * Si le site est derrière un proxy, l'adresse vue doit être celle du visiteur
 * (framework.trusted_proxies), faute de quoi tous les visiteurs partagent un compteur.
 */
final class PublicPostThrottleSubscriber implements EventSubscriberInterface
{
    /** Nom de route => limiteur : 'form', 'comment', 'upload' ou 'tracking'. */
    private const ROUTES = [
        'app_ad_event' => 'tracking',
        'app_onepage_view' => 'tracking',
        'app_contact_submit' => 'form',
        'app_newsletter_subscribe' => 'form',
        'app_onepage_form' => 'comment',
        '_api_/users{._format}_post' => 'form',
        '_api_/submissions{._format}_post' => 'form',
        'app_comment_create' => 'comment',
        '_api_/comments{._format}_post' => 'comment',
        'app_announcement_retry_payment' => 'comment',
        'app_announcement_submit' => 'upload',
        '_api_/donations/initiate_post' => 'upload',
    ];

    public function __construct(
        #[Autowire(service: 'limiter.public_form')]
        private RateLimiterFactory $formLimiter,
        #[Autowire(service: 'limiter.public_comment')]
        private RateLimiterFactory $commentLimiter,
        #[Autowire(service: 'limiter.public_upload')]
        private RateLimiterFactory $uploadLimiter,
        #[Autowire(service: 'limiter.public_tracking')]
        private RateLimiterFactory $trackingLimiter,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Après le routeur (priorité 32), qui fixe « _route ».
        return [KernelEvents::REQUEST => ['onRequest', 16]];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$request->isMethod('POST')) {
            return;
        }

        $route = (string) $request->attributes->get('_route');
        $factory = match (self::ROUTES[$route] ?? null) {
            'form' => $this->formLimiter,
            'comment' => $this->commentLimiter,
            'upload' => $this->uploadLimiter,
            'tracking' => $this->trackingLimiter,
            default => null,
        };
        if (null === $factory) {
            return;
        }

        // Un compteur par route et par IP (clé hachée : les noms de route API contiennent « { } / »).
        // Les one-pages partagent une route : chacune garde son propre compteur.
        $form = 'app_onepage_form' === $route ? '|'.$request->attributes->get('slug') : '';
        $limit = $factory->create(hash('sha256', $route.$form.'|'.$request->getClientIp()))->consume();
        if (!$limit->isAccepted()) {
            $event->setResponse(new JsonResponse(
                ['error' => 'Trop de demandes. Réessayez dans quelques minutes.'],
                429,
                ['Retry-After' => (string) max(1, $limit->getRetryAfter()->getTimestamp() - time())],
            ));
        }
    }
}
