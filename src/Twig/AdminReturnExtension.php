<?php

namespace App\Twig;

use App\Admin\AdminReturn;
use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * admin_back() : l'adresse de la page précédente de l'administration (voir
 * App\Admin\AdminReturn), pour les liens « Annuler » et « Fermer » des
 * formulaires. Chaîne vide si aucune n'est connue.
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

        return $request ? ($this->adminReturn->read($request) ?? '') : '';
    }
}
