<?php

namespace App\Mcp;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * Appelle l'API de l'application mobile (App\Controller\Api\Mobile) en
 * sous-requête, avec la personne déjà authentifiée par le serveur MCP. Les
 * outils d'articles de l'IA passent ainsi par exactement les mêmes contrôles
 * que l'application : droits par étape du circuit (ArticleAccess), HTML
 * autorisé, versions anti-conflit, journal d'activité.
 *
 * Le pare-feu « mobile » ne s'applique qu'aux requêtes principales : en
 * sous-requête, c'est le jeton de la personne connectée par le pare-feu
 * « mcp » qui fait foi.
 */
final class MobileApiBridge
{
    public function __construct(
        private HttpKernelInterface $httpKernel,
        private RequestStack $requestStack,
    ) {
    }

    /**
     * @param array<string, mixed>      $query
     * @param array<string, mixed>|null $body
     *
     * @return array{status: int, data: array<string, mixed>}
     */
    public function call(string $method, string $path, array $query = [], ?array $body = null): array
    {
        $main = $this->requestStack->getMainRequest();
        $server = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'REMOTE_ADDR' => $main?->server->get('REMOTE_ADDR') ?? '127.0.0.1',
        ];
        if (null !== $main) {
            $server['HTTP_HOST'] = $main->getHttpHost();
            $server['HTTPS'] = $main->isSecure() ? 'on' : 'off';
        }

        $request = Request::create(
            '/api/mobile/v1'.$path,
            $method,
            $query,
            server: $server,
            content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
        );

        $response = $this->httpKernel->handle($request, HttpKernelInterface::SUB_REQUEST);
        $data = json_decode((string) $response->getContent(), true);

        return ['status' => $response->getStatusCode(), 'data' => \is_array($data) ? $data : []];
    }
}
