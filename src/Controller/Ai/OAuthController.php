<?php

namespace App\Controller\Ai;

use App\Entity\AiClient;
use App\Entity\AiGrant;
use App\Entity\User;
use App\Repository\AiClientRepository;
use App\Repository\AiGrantRepository;
use App\Repository\UserRepository;
use App\Security\Ai\AuthorizationCodes;
use App\Security\Ai\RedirectUriPolicy;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Serveur OAuth 2.1 des applications d'IA (connecteur personnalisé de
 * claude.ai, Claude Desktop, Claude Code…), tel que l'attend le protocole MCP :
 * - découverte : /.well-known/oauth-protected-resource (RFC 9728) et
 *   /.well-known/oauth-authorization-server (RFC 8414) ;
 * - inscription dynamique de l'application (RFC 7591), limitée aux adresses
 *   de retour de RedirectUriPolicy ;
 * - accord d'une personne connectée à l'administration
 *   (App\Controller\Admin\AiAccessController) ;
 * - échange du code contre des jetons, PKCE (S256) obligatoire ;
 * - renouvellement et révocation (RFC 7009).
 *
 * Pare-feu « ai_oauth » sans authentification (security.yaml) : chaque
 * requête est vérifiée ici.
 */
final class OAuthController extends AbstractController
{
    public const SCOPE = 'redaction';

    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private AiClientRepository $clientRepository,
        private AiGrantRepository $grantRepository,
        private EntityManagerInterface $entityManager,
        #[Autowire(service: 'limiter.ai_oauth_register')]
        private RateLimiterFactory $registerLimiter,
        #[Autowire(service: 'limiter.ai_oauth_token')]
        private RateLimiterFactory $tokenLimiter,
    ) {
    }

    #[Route('/.well-known/oauth-protected-resource/mcp', name: 'ai_oauth_protected_resource', methods: ['GET'])]
    #[Route('/.well-known/oauth-protected-resource', name: 'ai_oauth_protected_resource_root', methods: ['GET'])]
    public function protectedResource(): JsonResponse
    {
        return $this->metadata([
            'resource' => $this->url('ai_mcp'),
            'authorization_servers' => [$this->issuer()],
            'scopes_supported' => [self::SCOPE],
            'bearer_methods_supported' => ['header'],
            'resource_name' => 'Bénin Bouge, espace rédaction',
        ]);
    }

    #[Route('/.well-known/oauth-authorization-server', name: 'ai_oauth_metadata', methods: ['GET'])]
    public function authorizationServer(): JsonResponse
    {
        return $this->metadata([
            'issuer' => $this->issuer(),
            'authorization_endpoint' => $this->url('admin_ai_authorize'),
            'token_endpoint' => $this->url('ai_oauth_token'),
            'registration_endpoint' => $this->url('ai_oauth_register'),
            'revocation_endpoint' => $this->url('ai_oauth_revoke'),
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
            'revocation_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
            'scopes_supported' => [self::SCOPE],
            'authorization_response_iss_parameter_supported' => true,
        ]);
    }

    #[Route('/oauth/register', name: 'ai_oauth_register', methods: ['POST'])]
    public function register(Request $request, RedirectUriPolicy $redirectPolicy): JsonResponse
    {
        if (!$this->registerLimiter->create((string) $request->getClientIp())->consume()->isAccepted()) {
            return $this->error('slow_down', 'Trop d\'inscriptions. Réessayez plus tard.', 429);
        }

        $data = json_decode($request->getContent(), true);
        if (!\is_array($data)) {
            return $this->error('invalid_client_metadata', 'Corps JSON attendu.');
        }

        $redirectUris = $data['redirect_uris'] ?? null;
        if (!\is_array($redirectUris) || [] === $redirectUris || \count($redirectUris) > 10 || !array_is_list($redirectUris)) {
            return $this->error('invalid_redirect_uri', 'redirect_uris : une liste d\'adresses est attendue.');
        }
        foreach ($redirectUris as $uri) {
            if (!$redirectPolicy->allows($uri)) {
                return $this->error('invalid_redirect_uri', sprintf('Adresse de retour non autorisée : %s', \is_string($uri) ? $uri : '?'));
            }
        }

        $method = $data['token_endpoint_auth_method'] ?? 'none';
        if (!\in_array($method, ['none', 'client_secret_post', 'client_secret_basic'], true)) {
            return $this->error('invalid_client_metadata', 'token_endpoint_auth_method non pris en charge.');
        }
        $grantTypes = $data['grant_types'] ?? ['authorization_code'];
        if (!\is_array($grantTypes) || [] !== array_diff($grantTypes, ['authorization_code', 'refresh_token'])) {
            return $this->error('invalid_client_metadata', 'Seuls authorization_code et refresh_token sont pris en charge.');
        }
        $responseTypes = $data['response_types'] ?? ['code'];
        if (!\is_array($responseTypes) || [] !== array_diff($responseTypes, ['code'])) {
            return $this->error('invalid_client_metadata', 'Seul response_type « code » est pris en charge.');
        }

        $clientId = 'bbk_'.bin2hex(random_bytes(16));
        $secret = 'none' === $method ? null : 'bbs_'.bin2hex(random_bytes(32));
        $client = new AiClient($clientId, \is_string($data['client_name'] ?? null) ? $data['client_name'] : '', $redirectUris, $secret);
        $this->entityManager->persist($client);
        $this->entityManager->flush();

        return new JsonResponse([
            'client_id' => $clientId,
            'client_id_issued_at' => $client->getCreatedAt()->getTimestamp(),
            'client_name' => $client->getName(),
            'redirect_uris' => $client->getRedirectUris(),
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => $method,
            'scope' => self::SCOPE,
        ] + (null === $secret ? [] : ['client_secret' => $secret, 'client_secret_expires_at' => 0]), 201, ['Cache-Control' => 'no-store']);
    }

    #[Route('/oauth/token', name: 'ai_oauth_token', methods: ['POST'])]
    public function token(Request $request, AuthorizationCodes $codes, UserRepository $userRepository): JsonResponse
    {
        if (!$this->tokenLimiter->create((string) $request->getClientIp())->consume()->isAccepted()) {
            return $this->error('slow_down', 'Trop de demandes. Réessayez dans quelques minutes.', 429);
        }

        $params = $this->params($request);
        $client = $this->authenticateClient($request, $params);
        if (null === $client) {
            return $this->error('invalid_client', 'Application inconnue ou secret incorrect.', 401);
        }

        $grantType = $params['grant_type'] ?? '';

        if ('authorization_code' === $grantType) {
            $data = $codes->consume($params['code'] ?? '');
            if (null === $data || $data['client'] !== $client->getClientId()) {
                return $this->error('invalid_grant', 'Code d\'autorisation invalide, expiré ou déjà utilisé.');
            }
            if (($params['redirect_uri'] ?? $data['redirectUri']) !== $data['redirectUri']) {
                return $this->error('invalid_grant', 'Adresse de retour différente de celle de la demande.');
            }
            if (!$this->verifierMatches($params['code_verifier'] ?? '', $data['challenge'])) {
                return $this->error('invalid_grant', 'Vérification PKCE échouée.');
            }

            $user = $userRepository->find($data['user']);
            if (!$user instanceof User || !$user->isEnabled()) {
                return $this->error('invalid_grant', 'Ce compte n\'est plus actif.');
            }

            $this->grantRepository->removeFor($user, $client);
            $grant = new AiGrant($user, $client);
            $tokens = $grant->issueTokens();
            $this->entityManager->persist($grant);
            $this->entityManager->flush();

            return $this->tokens($tokens);
        }

        if ('refresh_token' === $grantType) {
            $grant = $this->grantRepository->findOneByRefreshToken($params['refresh_token'] ?? '');
            if (null === $grant || $grant->getClient() !== $client || !$grant->isRefreshUsable()) {
                return $this->error('invalid_grant', 'Autorisation expirée ou révoquée : reconnectez l\'application.');
            }

            $tokens = $grant->issueTokens();
            $this->entityManager->flush();

            return $this->tokens($tokens);
        }

        return $this->error('unsupported_grant_type', 'grant_type non pris en charge.');
    }

    #[Route('/oauth/revoke', name: 'ai_oauth_revoke', methods: ['POST'])]
    public function revoke(Request $request): Response
    {
        $params = $this->params($request);
        $client = $this->authenticateClient($request, $params);
        if (null === $client) {
            return $this->error('invalid_client', 'Application inconnue ou secret incorrect.', 401);
        }

        $token = $params['token'] ?? '';
        $grant = $this->grantRepository->findOneByAccessToken($token) ?? $this->grantRepository->findOneByRefreshToken($token);
        if (null !== $grant && $grant->getClient() === $client) {
            $this->entityManager->remove($grant);
            $this->entityManager->flush();
        }

        // RFC 7009 : même réponse, que le jeton ait existé ou non.
        return new Response('', 200, ['Cache-Control' => 'no-store']);
    }

    /** @return array<string, string> */
    private function params(Request $request): array
    {
        $params = 'json' === $request->getContentTypeFormat()
            ? (json_decode($request->getContent(), true) ?: [])
            : $request->request->all();

        return array_map(static fn (mixed $value): string => \is_scalar($value) ? (string) $value : '', \is_array($params) ? $params : []);
    }

    /** @param array<string, string> $params */
    private function authenticateClient(Request $request, array $params): ?AiClient
    {
        $clientId = $params['client_id'] ?? '';
        $secret = $params['client_secret'] ?? null;

        // client_secret_basic : identifiants dans l'en-tête Authorization.
        $header = (string) $request->headers->get('Authorization');
        if (str_starts_with($header, 'Basic ')) {
            $decoded = base64_decode(substr($header, 6), true);
            if (false !== $decoded && str_contains($decoded, ':')) {
                [$basicId, $basicSecret] = explode(':', $decoded, 2);
                $clientId = urldecode($basicId);
                $secret = urldecode($basicSecret);
            }
        }

        $client = $this->clientRepository->findOneByClientId($clientId);

        return null !== $client && $client->checkSecret($secret) ? $client : null;
    }

    private function verifierMatches(string $verifier, string $challenge): bool
    {
        if (1 !== preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $verifier)) {
            return false;
        }

        $computed = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return hash_equals($challenge, $computed);
    }

    /** @param array{access: string, refresh: string} $tokens */
    private function tokens(array $tokens): JsonResponse
    {
        return new JsonResponse([
            'access_token' => $tokens['access'],
            'token_type' => 'Bearer',
            'expires_in' => AiGrant::ACCESS_TTL,
            'refresh_token' => $tokens['refresh'],
            'scope' => self::SCOPE,
        ], 200, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }

    private function error(string $error, string $description, int $status = 400): JsonResponse
    {
        return new JsonResponse(['error' => $error, 'error_description' => $description], $status, ['Cache-Control' => 'no-store']);
    }

    /** @param array<string, mixed> $data */
    private function metadata(array $data): JsonResponse
    {
        return new JsonResponse($data, 200, ['Access-Control-Allow-Origin' => '*', 'Cache-Control' => 'public, max-age=3600']);
    }

    private function issuer(): string
    {
        $metadata = $this->url('ai_oauth_metadata');

        return substr($metadata, 0, -\strlen('/.well-known/oauth-authorization-server'));
    }

    private function url(string $route): string
    {
        return $this->urlGenerator->generate($route, [], UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
