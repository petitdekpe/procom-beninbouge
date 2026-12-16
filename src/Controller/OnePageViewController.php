<?php

namespace App\Controller;

use App\Entity\OnePageView;
use App\Repository\OnePageRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Compte l'affichage d'une one-page publiée (templates/onepage/_tracker.html.twig).
 * Public et sans jeton CSRF, comme le suivi des articles et de la régie ;
 * plafonné par App\EventSubscriber\PublicPostThrottleSubscriber. Répond
 * toujours 204 : le navigateur n'a rien à faire d'un refus.
 */
final class OnePageViewController
{
    #[Route('/{slug}/vue', name: 'app_onepage_view', requirements: ['slug' => '[a-z0-9]+(?:-[a-z0-9]+)*'], methods: ['POST'], priority: -100)]
    public function __invoke(string $slug, Request $request, OnePageRepository $onePageRepository, EntityManagerInterface $entityManager): Response
    {
        $response = new Response(null, Response::HTTP_NO_CONTENT);

        // Un vrai navigateur envoie toujours un User-Agent.
        $userAgent = trim((string) $request->headers->get('User-Agent', ''));
        if ('' === $userAgent || preg_match(AdTrackingController::BOT_PATTERN, $userAgent)) {
            return $response;
        }

        $page = $onePageRepository->findOneBy(['slug' => $slug, 'published' => true]);
        if (null === $page) {
            return $response;
        }

        $clean = static fn (string $name, int $max): string => mb_substr(trim(mb_scrub($request->request->getString($name), 'UTF-8')), 0, $max);
        $source = mb_strtolower($clean('source', 100));
        $visitorId = $clean('visitorId', 64);

        $entityManager->persist(new OnePageView($page, '' !== $source ? $source : 'direct', '' !== $visitorId ? $visitorId : null));
        $entityManager->flush();

        return $response;
    }
}
