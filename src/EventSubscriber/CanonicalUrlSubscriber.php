<?php

namespace App\EventSubscriber;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\RequestContext;

/**
 * Fixe le protocole et l'hôte des URL absolues générées par le routeur (url(),
 * generateUrl(..., ABSOLUTE_URL)) sur l'adresse canonique du site, quelle que soit
 * l'adresse par laquelle la page a été demandée.
 *
 * Sans ça, une page servie sur http:// ou sur www. se déclarait elle-même canonique
 * (balise canonical, og:url, JSON-LD, sitemap) et Google voyait plusieurs copies de
 * chaque page (Search Console : « Google n'a pas choisi la même URL canonique que
 * l'utilisateur »).
 *
 * Adresse : variable CANONICAL_URL, sinon le paramètre app.canonical_url_default
 * (https://beninbouge.bj en prod, vide ailleurs). Vide : rien n'est modifié.
 */
final class CanonicalUrlSubscriber implements EventSubscriberInterface
{
    private ?string $scheme = null;
    private ?string $host = null;
    private ?int $port = null;

    public function __construct(
        #[Autowire(service: 'router.request_context')]
        private readonly RequestContext $requestContext,
        #[Autowire('%env(default:app.canonical_url_default:CANONICAL_URL)%')]
        ?string $canonicalUrl,
    ) {
        $parts = $canonicalUrl ? parse_url($canonicalUrl) : false;
        if (!\is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            return;
        }

        $this->scheme = strtolower($parts['scheme']);
        $this->host = strtolower($parts['host']);
        $this->port = $parts['port'] ?? null;
    }

    public static function getSubscribedEvents(): array
    {
        // Après le RouterListener (32), qui recopie l'hôte de la requête dans le
        // contexte, y compris quand une sous-requête se termine (finish_request, 0).
        return [
            KernelEvents::REQUEST => ['apply', 30],
            KernelEvents::FINISH_REQUEST => ['apply', -10],
        ];
    }

    public function apply(): void
    {
        if (null === $this->host) {
            return;
        }

        $this->requestContext->setScheme($this->scheme);
        $this->requestContext->setHost($this->host);
        if ('https' === $this->scheme) {
            $this->requestContext->setHttpsPort($this->port ?? 443);
        } else {
            $this->requestContext->setHttpPort($this->port ?? 80);
        }
    }
}
