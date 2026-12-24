<?php

namespace App\Security\Ai;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

/**
 * Réponse 401 du serveur MCP, sans jeton ou avec un jeton refusé. L'en-tête
 * WWW-Authenticate indique où se trouve la description OAuth du site
 * (RFC 9728) : c'est par là que Claude découvre qu'il doit faire connecter
 * quelqu'un de la rédaction.
 */
final class AiAuthenticationResponder implements AuthenticationEntryPointInterface, AuthenticationFailureHandlerInterface
{
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return $this->unauthorized(null);
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return $this->unauthorized('invalid_token');
    }

    private function unauthorized(?string $error): Response
    {
        $metadata = $this->urlGenerator->generate('ai_oauth_protected_resource', [], UrlGeneratorInterface::ABSOLUTE_URL);
        $header = sprintf('Bearer resource_metadata="%s"', $metadata);
        if (null !== $error) {
            $header .= sprintf(', error="%s", error_description="Jeton invalide ou expiré."', $error);
        }

        return new JsonResponse(
            ['error' => $error ?? 'unauthorized', 'error_description' => 'Connexion requise : autorisez cette application depuis votre compte Bénin Bouge.'],
            Response::HTTP_UNAUTHORIZED,
            ['WWW-Authenticate' => $header],
        );
    }
}
