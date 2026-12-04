<?php

namespace App\Controller;

use App\Entity\Enum\DonationStatus;
use App\Repository\AnnouncementRepository;
use App\Repository\DonationRepository;
use App\Service\AnnouncementPayment;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Webhook FedaPay de confirmation de paiement. La charge utile ne
 * correspond pas à la forme de la ressource Donation (FedaPay envoie un
 * évènement avec une "entity" imbriquée) : c'est volontairement un
 * contrôleur Symfony classique plutôt qu'une opération API Platform.
 *
 * Référence FedaPay : l'en-tête de signature a la forme
 * "t=<timestamp>,s=<hmac>", où <hmac> = HMAC-SHA256("<timestamp>.<payload>")
 * calculé avec le secret de webhook.
 *
 * Une seule URL de webhook sert les deux paiements du site : les dons et
 * les annonces payantes (App\Entity\Announcement). La transaction est
 * cherchée d'abord parmi les dons, puis parmi les annonces.
 */
final class FedaPayWebhookController
{
    public function __construct(
        private DonationRepository $donationRepository,
        private AnnouncementRepository $announcementRepository,
        private AnnouncementPayment $announcementPayment,
        private EntityManagerInterface $entityManager,
        #[Autowire(env: 'FEDAPAY_WEBHOOK_SECRET')]
        private string $webhookSecret,
    ) {
    }

    #[Route('/api/donations/webhook', name: 'fedapay_donation_webhook', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        $payload = $request->getContent();
        $signatureHeader = $request->headers->get('X-FEDAPAY-SIGNATURE', '');

        if (!$this->isSignatureValid($payload, $signatureHeader)) {
            return new JsonResponse(['error' => 'Signature invalide.'], Response::HTTP_UNAUTHORIZED);
        }

        $event = json_decode($payload, true);
        if (!\is_array($event)) {
            return new JsonResponse(['error' => 'Payload JSON invalide.'], Response::HTTP_BAD_REQUEST);
        }

        $entity = $event['entity'] ?? null;
        $transactionId = $entity['id'] ?? null;
        $fedaPayStatus = $entity['status'] ?? null;

        if (null === $transactionId) {
            return new JsonResponse(['error' => 'Identifiant de transaction manquant.'], Response::HTTP_BAD_REQUEST);
        }

        $donation = $this->donationRepository->findOneBy(['transactionReference' => (string) $transactionId]);

        if (null === $donation) {
            // Transaction en cours ou ancienne : chaque relance du paiement en ouvre une nouvelle,
            // et l'annonceur peut régler l'une des précédentes.
            $announcement = $this->announcementRepository->findOneByTransaction((string) $transactionId);
            if (null === $announcement) {
                return new JsonResponse(['error' => 'Aucun don ni aucune annonce pour cette transaction.'], Response::HTTP_NOT_FOUND);
            }

            $fedaPayStatus = \is_string($fedaPayStatus) ? $fedaPayStatus : null;
            // Une ancienne transaction refusée ou annulée ne doit pas défaire un nouvel essai en cours :
            // seul son paiement abouti compte.
            $isCurrent = $announcement->getTransactionReference() === (string) $transactionId;
            if ($isCurrent || \in_array($fedaPayStatus, ['approved', 'transferred'], true)) {
                $this->announcementPayment->applyFedaPayStatus($announcement, $fedaPayStatus);
            }

            return new JsonResponse(['ok' => true]);
        }

        $newStatus = match ($fedaPayStatus) {
            'approved' => DonationStatus::Completed,
            'declined' => DonationStatus::Failed,
            'canceled' => DonationStatus::Cancelled,
            default => null,
        };

        if (null !== $newStatus) {
            $donation->setStatus($newStatus);
            $this->entityManager->flush();
        }

        return new JsonResponse(['ok' => true]);
    }

    /**
     * Valeur de .env : elle est dans le dépôt, donc publique. Tant que la
     * production ne la remplace pas, aucune signature n'est acceptée (sinon
     * n'importe qui pourrait forger un « paiement approuvé »).
     */
    private const PLACEHOLDER_SECRET = 'whsec_replace_me';

    /** Écart maximal (secondes) entre l'horodatage signé et l'heure du serveur : limite le rejeu d'un ancien webhook. */
    private const TIMESTAMP_TOLERANCE = 3600;

    private function isSignatureValid(string $payload, string $signatureHeader): bool
    {
        if ('' === $this->webhookSecret || self::PLACEHOLDER_SECRET === $this->webhookSecret || '' === $signatureHeader) {
            return false;
        }

        $parts = [];
        foreach (explode(',', $signatureHeader) as $chunk) {
            [$key, $value] = array_pad(explode('=', $chunk, 2), 2, null);
            if (null !== $key && null !== $value) {
                $parts[$key] = $value;
            }
        }

        $timestamp = $parts['t'] ?? null;
        $signature = $parts['s'] ?? null;

        if (null === $timestamp || null === $signature || !ctype_digit($timestamp)) {
            return false;
        }

        // Horodatage en secondes (ou en millisecondes, selon l'émetteur).
        $seconds = (int) $timestamp > 100_000_000_000 ? intdiv((int) $timestamp, 1000) : (int) $timestamp;
        if (abs(time() - $seconds) > self::TIMESTAMP_TOLERANCE) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$payload, $this->webhookSecret);

        return hash_equals($expected, $signature);
    }
}
