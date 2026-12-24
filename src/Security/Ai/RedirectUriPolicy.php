<?php

namespace App\Security\Ai;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Adresses de retour qu'une application d'IA peut déclarer en s'inscrivant :
 * celles de Claude (https://claude.ai, https://claude.com, liste réglable par
 * AI_OAUTH_REDIRECT_HOSTS) et celles de l'ordinateur lui-même (http://localhost,
 * pour Claude Code et Claude Desktop). Sans cette liste, n'importe quel site
 * pourrait se faire passer pour une IA et récupérer un accès par hameçonnage.
 */
final class RedirectUriPolicy
{
    private const LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]'];

    /** @var list<string> */
    private array $hosts;

    public function __construct(
        #[Autowire('%env(default:app.ai_redirect_hosts_default:AI_OAUTH_REDIRECT_HOSTS)%')]
        string $hosts,
    ) {
        $this->hosts = array_values(array_filter(array_map(static fn (string $host): string => strtolower(trim($host)), explode(',', $hosts))));
    }

    public function allows(mixed $uri): bool
    {
        if (!\is_string($uri) || \strlen($uri) > 500 || str_contains($uri, '#')) {
            return false;
        }

        $parts = parse_url($uri);
        if (!\is_array($parts) || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);

        if (\in_array($host, self::LOOPBACK_HOSTS, true)) {
            return \in_array($scheme, ['http', 'https'], true);
        }

        return 'https' === $scheme && \in_array($host, $this->hosts, true) && !isset($parts['port']);
    }
}
