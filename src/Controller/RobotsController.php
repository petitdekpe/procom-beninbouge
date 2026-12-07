<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class RobotsController extends AbstractController
{
    /**
     * Robots qui fabriquent l'aperçu d'un lien partagé (carte X, Facebook, LinkedIn,
     * WhatsApp…). Ils respectent robots.txt, y compris pour l'image : avec « Disallow: /uploads »
     * pour tous, X n'affichait aucune image (les aperçus sont dans /uploads/social). Un robot
     * n'applique que le groupe qui le nomme : « Disallow: /admin » y est donc répété.
     */
    private const LINK_PREVIEW_BOTS = [
        'Twitterbot',
        'facebookexternalhit',
        'Facebot',
        'LinkedInBot',
        'WhatsApp',
        'Slackbot',
        'TelegramBot',
        'Discordbot',
    ];

    #[Route('/robots.txt', name: 'app_robots', methods: ['GET'])]
    public function index(): Response
    {
        $lines = [];
        foreach (self::LINK_PREVIEW_BOTS as $bot) {
            $lines[] = 'User-agent: '.$bot;
        }
        array_push($lines,
            'Allow: /uploads/',
            'Disallow: /admin',
            '',
            'User-agent: *',
            'Disallow: /admin',
            'Disallow: /uploads',
            '',
            'Sitemap: '.$this->generateUrl('app_sitemap', [], UrlGeneratorInterface::ABSOLUTE_URL),
        );

        return new Response(implode("\n", $lines), 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
