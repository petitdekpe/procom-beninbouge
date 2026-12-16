<?php

namespace App\Controller;

use App\Entity\AdEvent;
use App\Entity\Announcement;
use App\Entity\Enum\AdEventKind;
use App\Entity\Enum\AdPlacement;
use App\Repository\AnnouncementRepository;
use App\Repository\HomeBannerRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * Reçoit les affichages et clics de la régie envoyés par
 * assets/controllers/ad_tracker_controller.js (sendBeacon, même origine).
 *
 * Public et sans jeton CSRF, comme le suivi des articles : l'écriture est
 * bornée (cible existante et réellement en ligne, emplacement connu,
 * identifiant tronqué) et ignore les robots. Un événement refusé répond
 * 204 aussi : le navigateur n'a rien à en faire.
 *
 * Ces chiffres servent à facturer des annonceurs, donc deux garde-fous
 * contre le gonflage : un plafond d'envois par adresse IP
 * (App\EventSubscriber\PublicPostThrottleSubscriber) et un dédoublonnage
 * (voir DEDUPE_TTL) qui ne dépend pas du visitorId, choisi par le client et
 * donc falsifiable : il repose sur l'adresse IP et le navigateur.
 */
final class AdTrackingController extends AbstractController
{
    /**
     * Durée (secondes) pendant laquelle un même navigateur ne compte qu'une
     * fois pour un même événement : un affichage par tranche de 10 minutes,
     * un clic par tranche de 2 minutes.
     */
    private const DEDUPE_TTL = [
        'impression' => 600,
        'click' => 120,
    ];

    /** Sert aussi à App\Controller\OnePageViewController. */
    public const BOT_PATTERN = '/bot|crawl|spider|slurp|preview|headless|lighthouse|facebookexternalhit|curl|wget|python|httpclient|okhttp|postman/i';

    public function __construct(
        private HomeBannerRepository $bannerRepository,
        private AnnouncementRepository $announcementRepository,
        private EntityManagerInterface $entityManager,
        private CacheInterface $cache,
    ) {
    }

    #[Route('/regie/evenement', name: 'app_ad_event', methods: ['POST'])]
    public function event(Request $request): Response
    {
        $content = $request->getContent();
        if (\strlen($content) > 1024) {
            return new JsonResponse(null, Response::HTTP_REQUEST_ENTITY_TOO_LARGE);
        }

        $data = json_decode($content, true);
        if (!\is_array($data)) {
            return new JsonResponse(null, Response::HTTP_BAD_REQUEST);
        }

        // Un vrai navigateur envoie toujours un User-Agent : l'absence en est un signe d'outil.
        $userAgent = trim((string) $request->headers->get('User-Agent', ''));
        if ('' === $userAgent || preg_match(self::BOT_PATTERN, $userAgent)) {
            return new Response(null, Response::HTTP_NO_CONTENT);
        }

        $kind = AdEventKind::tryFrom((string) ($data['kind'] ?? ''));
        $target = (string) ($data['target'] ?? '');
        $placement = AdPlacement::tryFrom((string) ($data['placement'] ?? ''));
        $id = filter_var($data['id'] ?? null, \FILTER_VALIDATE_INT);

        if (null === $kind || false === $id || null === $placement || !\in_array($placement, AdPlacement::forTarget($target), true)) {
            return new JsonResponse(null, Response::HTTP_BAD_REQUEST);
        }

        if ($this->isDuplicate($request, $userAgent, $kind, $target, $id, $placement)) {
            return new Response(null, Response::HTTP_NO_CONTENT);
        }

        $visitorId = isset($data['visitorId']) && \is_string($data['visitorId']) && '' !== $data['visitorId']
            ? mb_substr($data['visitorId'], 0, 64)
            : null;

        $event = new AdEvent($kind, $placement->value, $visitorId);

        if (AdPlacement::TARGET_BANNER === $target) {
            $banner = $this->bannerRepository->find($id);
            // Une publicité n'est vue qu'à l'emplacement où elle est diffusée.
            if (null === $banner || !$banner->isLive() || $banner->getPlacement() !== $placement->value) {
                return new Response(null, Response::HTTP_NO_CONTENT);
            }
            $event->setBanner($banner);
        } else {
            $announcement = $this->announcementRepository->find($id);
            if (null === $announcement || !$announcement->isOnline() || !$this->isShownAt($announcement, $placement)) {
                return new Response(null, Response::HTTP_NO_CONTENT);
            }
            $event->setAnnouncement($announcement);
        }

        $this->entityManager->persist($event);
        $this->entityManager->flush();

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /** Une annonce n'a de carte ou de pop-up sur l'accueil que si l'option a été achetée. */
    private function isShownAt(Announcement $announcement, AdPlacement $placement): bool
    {
        return match ($placement) {
            AdPlacement::HomeCard => $announcement->isWithHomeCard(),
            AdPlacement::Popup => $announcement->isWithPopup(),
            default => true,
        };
    }

    /**
     * Vrai si ce navigateur (adresse IP + User-Agent) a déjà envoyé ce même
     * événement récemment. Le premier appel pose le marqueur, les suivants
     * le trouvent jusqu'à son expiration.
     */
    private function isDuplicate(Request $request, string $userAgent, AdEventKind $kind, string $target, int $id, AdPlacement $placement): bool
    {
        $key = 'ad_event_'.hash('sha256', implode('|', [$request->getClientIp(), $userAgent, $kind->value, $target, $id, $placement->value]));
        $isNew = false;

        $this->cache->get($key, function (ItemInterface $item) use ($kind, &$isNew): int {
            $item->expiresAfter(self::DEDUPE_TTL[$kind->value]);
            $isNew = true;

            return 1;
        });

        return !$isNew;
    }
}
