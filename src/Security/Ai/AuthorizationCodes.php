<?php

namespace App\Security\Ai;

use App\Entity\AiClient;
use App\Entity\User;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Codes d'autorisation OAuth : remis à l'application d'IA quand une personne
 * clique « Autoriser » (App\Controller\Admin\AiAccessController), échangés
 * contre des jetons par App\Controller\Ai\OAuthController. Usage unique,
 * valables TTL secondes, liés au client, à l'adresse de retour et au défi
 * PKCE. Seule leur empreinte sert de clé.
 */
final class AuthorizationCodes
{
    private const TTL = 300;

    public function __construct(
        #[Autowire(service: 'cache.app')]
        private CacheItemPoolInterface $cache,
    ) {
    }

    public function issue(AiClient $client, User $user, string $redirectUri, string $codeChallenge): string
    {
        $code = 'bbc_'.bin2hex(random_bytes(32));
        $item = $this->cache->getItem($this->key($code));
        $this->cache->save($item->set([
            'client' => $client->getClientId(),
            'user' => $user->getId(),
            'redirectUri' => $redirectUri,
            'challenge' => $codeChallenge,
        ])->expiresAfter(self::TTL));

        return $code;
    }

    /**
     * Retire le code (il ne resservira pas, même en cas d'échec) et rend ce qui y était attaché.
     *
     * @return array{client: string, user: int, redirectUri: string, challenge: string}|null
     */
    public function consume(#[\SensitiveParameter] string $code): ?array
    {
        if (!str_starts_with($code, 'bbc_')) {
            return null;
        }

        $item = $this->cache->getItem($this->key($code));
        if (!$item->isHit()) {
            return null;
        }
        $this->cache->deleteItem($item->getKey());

        $data = $item->get();

        return \is_array($data) ? $data : null;
    }

    private function key(string $code): string
    {
        return 'ai_oauth_code.'.hash('sha256', $code);
    }
}
