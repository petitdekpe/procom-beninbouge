<?php

namespace App\Security\Ai;

use App\Repository\AiGrantRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

/**
 * Vérifie l'en-tête « Authorization: Bearer bba_… » des applications d'IA
 * (pare-feu « mcp » dans security.yaml). Le jeton est délivré par
 * App\Controller\Ai\OAuthController après accord d'une personne de la rédaction.
 */
final class AiTokenHandler implements AccessTokenHandlerInterface
{
    public function __construct(
        private AiGrantRepository $grantRepository,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
    {
        $grant = str_starts_with($accessToken, 'bba_') ? $this->grantRepository->findOneByAccessToken($accessToken) : null;
        if (null === $grant || !$grant->isAccessUsable()) {
            throw new BadCredentialsException('Jeton invalide ou expiré.');
        }

        if ($grant->touch()) {
            $this->entityManager->flush();
        }

        return new UserBadge($grant->getUser()->getUserIdentifier());
    }
}
