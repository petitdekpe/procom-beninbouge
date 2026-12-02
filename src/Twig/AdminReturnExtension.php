<?php

namespace App\Twig;

use App\Admin\AdminReturn;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * admin_back() : la page d'où l'on est arrivé sur le formulaire affiché (voir
 * App\Admin\AdminReturn), pour ses liens « Annuler » et « Fermer » et son
 * champ caché de retour. Chaîne vide si elle n'est pas connue.
 */
final class AdminReturnExtension extends AbstractExtension
{
    public function __construct(
        private AdminReturn $adminReturn,
        private RequestStack $requestStack,
    ) {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('admin_back', $this->back(...))];
    }

    public function back(): string
    {
        $request = $this->requestStack->getCurrentRequest();

        return $request ? ($this->adminReturn->origin($request) ?? '') : '';
    }
}
