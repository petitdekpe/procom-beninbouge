<?php

namespace App\Service;

use App\Entity\Announcement;
use App\Entity\Enum\AnnouncementStatus;
use Doctrine\ORM\EntityManagerInterface;

/**
 * FedaPay side of the announcement flow: opens the transaction (checkout
 * URL) and turns a FedaPay transaction status into an announcement status.
 * The status can arrive two ways, both routed through applyFedaPayStatus():
 * the customer coming back to the callback page (confirmed by reading the
 * transaction from FedaPay, see refresh()) and the signed webhook
 * (App\Controller\FedaPayWebhookController). Both are idempotent, so
 * whichever arrives second is a no-op.
 */
final class AnnouncementPayment
{
    public function __construct(
        private FedaPayClient $fedaPay,
        private EntityManagerInterface $entityManager,
        private AnnouncementNotifier $notifier,
    ) {
    }

    /**
     * Opens the checkout. A retry reuses the transaction FedaPay still holds
     * as pending, so an advertiser who retries doesn't pile up transactions;
     * when it can't be reused (declined, cancelled, expired, unreachable) a
     * new one is opened. The replaced identifier is kept in the announcement's
     * history (Announcement::setTransactionReference()), so a late payment of
     * the old transaction is still recognised by the webhook.
     *
     * @return string the FedaPay checkout URL to redirect the advertiser to
     *
     * @throws \RuntimeException when FedaPay can't be reached or answers unexpectedly
     */
    public function initiate(Announcement $announcement, string $callbackUrl): string
    {
        $transactionId = $this->reusableTransactionId($announcement);

        if (null === $transactionId) {
            $transaction = $this->fedaPay->createTransaction(
                $announcement->getAmount(),
                $announcement->getCurrency(),
                sprintf('Annonce %s | %s', $announcement->getReference(), mb_strimwidth((string) $announcement->getTitle(), 0, 80, '…')),
                array_filter([
                    'firstname' => $announcement->getContactName(),
                    'email' => $announcement->getContactEmail(),
                ]),
                $callbackUrl,
            );

            $transactionId = self::unwrap($transaction)['id'] ?? null;
            if (null === $transactionId) {
                throw new \RuntimeException('Réponse FedaPay inattendue : identifiant de transaction manquant.');
            }

            $announcement->setTransactionReference((string) $transactionId);
            $this->entityManager->flush();
        }

        $token = $this->fedaPay->generateToken((int) $transactionId);
        $url = $token['url'] ?? $token['token']['url'] ?? null;
        if (!\is_string($url) || '' === $url) {
            throw new \RuntimeException('Réponse FedaPay inattendue : lien de paiement manquant.');
        }

        return $url;
    }

    /**
     * Re-reads the transaction from FedaPay and applies its status. Used on
     * the callback page, where the query string can't be trusted.
     */
    public function refresh(Announcement $announcement): void
    {
        // Un paiement refusé peut aboutir ensuite (nouvel essai sur la même transaction) : on relit aussi dans ce cas.
        if (null === $announcement->getTransactionReference() || !\in_array($announcement->getStatus(), [AnnouncementStatus::PendingPayment, AnnouncementStatus::PaymentFailed], true)) {
            return;
        }

        $transaction = self::unwrap($this->fedaPay->getTransaction((int) $announcement->getTransactionReference()));
        $this->applyFedaPayStatus($announcement, $transaction['status'] ?? null);
    }

    public function applyFedaPayStatus(Announcement $announcement, ?string $fedaPayStatus): void
    {
        $before = $announcement->getStatus();

        match ($fedaPayStatus) {
            'approved', 'transferred' => $announcement->markPaid(new \DateTimeImmutable()),
            'declined', 'canceled' => $announcement->markPaymentFailed(),
            default => null,
        };

        $this->entityManager->flush();

        // Une seule fois : la confirmation arrive par le retour client et par le webhook, le second est sans effet.
        if (AnnouncementStatus::PendingReview !== $before && AnnouncementStatus::PendingReview === $announcement->getStatus()) {
            $this->notifier->paymentReceived($announcement);
        }
    }

    /** La transaction en cours, si FedaPay l'attend encore (statut « pending »). */
    private function reusableTransactionId(Announcement $announcement): ?int
    {
        $reference = $announcement->getTransactionReference();
        if (null === $reference) {
            return null;
        }

        try {
            $status = self::unwrap($this->fedaPay->getTransaction((int) $reference))['status'] ?? null;
        } catch (\Throwable) {
            return null;
        }

        return 'pending' === $status ? (int) $reference : null;
    }

    /**
     * FedaPay wraps single resources as {"v1/transaction": {...}}.
     *
     * @param array<string, mixed> $response
     *
     * @return array<string, mixed>
     */
    private static function unwrap(array $response): array
    {
        return $response['v1/transaction'] ?? $response;
    }
}
