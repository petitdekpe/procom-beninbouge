<?php

namespace App\Controller;

use App\Entity\RedirectLink;
use App\Repository\RedirectLinkRepository;
use App\Service\HumanRequestDetector;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Lien court /liens/{slug} : redirige vers la destination choisie dans
 * l'administration et compte les clics. La redirection est temporaire (302)
 * pour que la destination puisse être modifiée sans que les navigateurs
 * gardent l'ancienne en mémoire.
 */
final class RedirectLinkController extends AbstractController
{
    #[Route('/liens/{slug}', name: 'app_redirect_link', methods: ['GET', 'HEAD'])]
    public function redirectToTarget(
        Request $request,
        #[MapEntity(mapping: ['slug' => 'slug'])] RedirectLink $link,
        RedirectLinkRepository $repository,
        HumanRequestDetector $humanRequest,
    ): Response {
        if ($humanRequest->isHuman($request)) {
            $repository->incrementClickCount($link);
        }

        $response = new RedirectResponse((string) $link->getTargetUrl(), Response::HTTP_FOUND);
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
