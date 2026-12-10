<?php

namespace App\Service;

use App\Entity\RedirectLink;
use App\Repository\RedirectLinkRepository;
use Symfony\Component\String\Slugger\SluggerInterface;

/**
 * Attribue le slug d'un lien redirigé : celui choisi dans le formulaire, ou à
 * défaut un slug tiré du nom, rendu unique par un suffixe numérique.
 */
final class RedirectLinkSlugger
{
    public function __construct(
        private SluggerInterface $slugger,
        private RedirectLinkRepository $repository,
    ) {
    }

    /** Met un slug au format d'URL (minuscules, sans accents ni espaces). */
    public function normalize(string $value): string
    {
        return $this->slugger->slug($value)->lower()->truncate(160, '', false)->toString();
    }

    public function isTaken(string $slug): bool
    {
        return null !== $this->repository->findOneBy(['slug' => $slug]);
    }

    /**
     * Sans effet sur un lien qui a déjà un slug : l'adresse ne change jamais.
     * Un slug demandé explicitement n'est jamais modifié (le contrôleur
     * vérifie avant qu'il est libre) ; seul celui tiré du nom reçoit un suffixe.
     */
    public function assign(RedirectLink $link, ?string $requested = null): void
    {
        if ($link->getSlug()) {
            return;
        }

        $requested = $this->normalize(trim((string) $requested));
        if ('' !== $requested) {
            $link->setSlug($requested);

            return;
        }

        $base = $this->normalize((string) $link->getName());
        if ('' === $base) {
            $base = 'lien';
        }

        $slug = $base;
        $i = 2;
        while ($this->isTaken($slug)) {
            $slug = $base.'-'.$i++;
        }

        $link->setSlug($slug);
    }
}
