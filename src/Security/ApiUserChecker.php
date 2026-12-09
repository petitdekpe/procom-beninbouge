<?php

namespace App\Security;

use App\Entity\User;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Pare-feu « api » (identifiants HTTP Basic, sans étape de code) : un compte qui a
 * activé la double authentification n'y entre pas. Sans cela, le mot de passe
 * seul ouvrirait l'API et rendrait le code inutile.
 */
final class ApiUserChecker implements UserCheckerInterface
{
    public function __construct(private UserChecker $inner)
    {
    }

    public function checkPreAuth(UserInterface $user): void
    {
        $this->inner->checkPreAuth($user);

        if ($user instanceof User && $user->isTotpAuthenticationEnabled()) {
            throw new CustomUserMessageAccountStatusException('Ce compte est protégé par la double authentification : utilisez l\'administration ou l\'application mobile.');
        }
    }

    public function checkPostAuth(UserInterface $user): void
    {
        $this->inner->checkPostAuth($user);
    }
}
