<?php

namespace App\Repository;

use App\Entity\Announcement;
use App\Entity\Enum\AnnouncementCategory;
use App\Entity\Enum\AnnouncementStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Announcement>
 */
class AnnouncementRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Announcement::class);
    }

    /**
     * $focusEmploi, ici et plus bas : null = toutes les annonces, true = la
     * rubrique « Focus emploi » seule (offres d'emploi et de stage), false =
     * tout sauf elle (page « Annonces & Opportunités »).
     *
     * @return list<Announcement> one page of online announcements, newest first
     */
    public function findOnlinePage(?AnnouncementCategory $category, int $page, int $perPage, ?bool $focusEmploi = null): array
    {
        return $this->online($category, $focusEmploi)
            ->orderBy('a.startsAt', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->setFirstResult(($page - 1) * $perPage)
            ->setMaxResults($perPage)
            ->getQuery()
            ->getResult();
    }

    public function countOnline(?AnnouncementCategory $category = null, ?bool $focusEmploi = null): int
    {
        return (int) $this->online($category, $focusEmploi)
            ->select('COUNT(a.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return array<string, int> online announcement count per category value
     */
    public function countOnlineByCategory(): array
    {
        $rows = $this->online(null)
            ->select('a.category AS category, COUNT(a.id) AS total')
            ->groupBy('a.category')
            ->getQuery()
            ->getResult();

        $counts = [];
        foreach ($rows as $row) {
            $category = $row['category'] instanceof AnnouncementCategory ? $row['category']->value : (string) $row['category'];
            $counts[$category] = (int) $row['total'];
        }

        return $counts;
    }

    /** Dernière annonce en ligne avec un visuel : illustre la tuile « Focus emploi » de la une. */
    public function findLatestOnlineWithImage(?bool $focusEmploi = null): ?Announcement
    {
        return $this->online(null, $focusEmploi)
            ->andWhere('a.image IS NOT NULL')
            ->orderBy('a.startsAt', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Cartes de l'accueil : les annonces marquées « prioritaire en carte » en
     * premier (donc toujours dans les $limit cartes), puis les plus récentes.
     *
     * @return list<Announcement>
     */
    public function findOnlineForHomeCard(int $limit): array
    {
        $announcements = $this->online(null)
            ->andWhere('a.withHomeCard = true')
            ->orderBy('a.priorityCard', 'DESC')
            ->addOrderBy('a.startsAt', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->getQuery()
            ->getResult();

        $priority = array_values(array_filter($announcements, static fn (Announcement $a): bool => $a->isPriorityCard()));
        $others = array_values(array_filter($announcements, static fn (Announcement $a): bool => !$a->isPriorityCard()));

        // Plus de cartes vendues que de places : les annonces sans priorité tirent leur tour au sort à chaque
        // visite, pour qu'aucune annonceuse payante ne reste invisible parce qu'elle est moins récente.
        // Tant qu'il y a de la place pour tout le monde, l'ordre reste du plus récent au plus ancien.
        if (\count($priority) + \count($others) > $limit) {
            $others = $this->pick($others, max(0, $limit - \count($priority)));
        }

        return \array_slice([...$priority, ...$others], 0, $limit);
    }

    /**
     * @template T
     *
     * @param list<T> $items
     *
     * @return list<T> $count éléments tirés au hasard, remis du plus récent au plus ancien (ordre d'origine)
     */
    private function pick(array $items, int $count): array
    {
        if ($count <= 0) {
            return [];
        }

        $keys = (array) array_rand($items, min($count, \count($items)));
        sort($keys);

        return array_map(static fn (int $key) => $items[$key], $keys);
    }

    /**
     * Online announcements that bought the homepage pop-up, shown as a slider.
     * The order is shuffled on every request so that each paying advertiser
     * gets the first slide in turn, except that the announcements marked
     * « prioritaire en pop-up » always come first (shuffled among themselves)
     * and so always fit in the slider; capped so it stays short.
     *
     * @return list<Announcement>
     */
    public function findOnlinePopups(int $limit = 5): array
    {
        $announcements = $this->online(null)
            ->andWhere('a.withPopup = true')
            ->getQuery()
            ->getResult();

        $priority = array_values(array_filter($announcements, static fn (Announcement $a): bool => $a->isPriorityPopup()));
        $others = array_values(array_filter($announcements, static fn (Announcement $a): bool => !$a->isPriorityPopup()));
        shuffle($priority);
        shuffle($others);

        return \array_slice([...$priority, ...$others], 0, $limit);
    }

    /**
     * Annonces en ligne qui se terminent avant $before et dont l'annonceur n'a
     * pas encore été prévenu (une seule fois, voir Announcement::$expiryNoticeSentAt).
     *
     * @return list<Announcement>
     */
    public function findExpiringSoon(\DateTimeImmutable $before): array
    {
        return $this->online(null)
            ->andWhere('a.endsAt <= :before')
            ->andWhere('a.expiryNoticeSentAt IS NULL')
            ->andWhere('a.contactEmail IS NOT NULL')
            ->setParameter('before', $before)
            ->orderBy('a.endsAt', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Annonces déposées mais jamais payées depuis $before : paiement abandonné
     * ou refusé, que personne ne relancera.
     *
     * @return list<Announcement>
     */
    public function findAbandonedUnpaid(\DateTimeImmutable $before): array
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.status IN (:statuses)')
            ->andWhere('a.paidAt IS NULL')
            ->andWhere('a.createdAt < :before')
            ->setParameter('statuses', [AnnouncementStatus::PendingPayment, AnnouncementStatus::PaymentFailed])
            ->setParameter('before', $before)
            ->getQuery()
            ->getResult();
    }

    /**
     * Annonces qui détiennent une option d'accueil (« withHomeCard » ou
     * « withPopup ») : en ligne, payées en attente de validation, ou en cours
     * de paiement depuis moins de 2 h (une place réservée par un paiement
     * ouvert ne doit pas être vendue une seconde fois, mais un paiement
     * abandonné ne la bloque pas plus longtemps).
     */
    public function countHoldingOption(string $option): int
    {
        if (!\in_array($option, ['withHomeCard', 'withPopup'], true)) {
            throw new \InvalidArgumentException('Option inconnue : '.$option);
        }

        $now = new \DateTimeImmutable();

        return (int) $this->createQueryBuilder('a')
            ->select('COUNT(a.id)')
            ->andWhere('a.'.$option.' = true')
            ->andWhere('(a.status = :approved AND a.startsAt <= :now AND a.endsAt > :now) OR a.status = :review OR (a.status = :pending AND a.createdAt > :recent)')
            ->setParameter('approved', AnnouncementStatus::Approved)
            ->setParameter('review', AnnouncementStatus::PendingReview)
            ->setParameter('pending', AnnouncementStatus::PendingPayment)
            ->setParameter('now', $now)
            ->setParameter('recent', $now->modify('-2 hours'))
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * L'annonce d'une transaction FedaPay, en cours ou ancienne (chaque
     * relance du paiement en ouvre une nouvelle, voir Announcement::$transactionHistory).
     */
    public function findOneByTransaction(string $transactionId): ?Announcement
    {
        return $this->findOneBy(['transactionReference' => $transactionId])
            ?? $this->createQueryBuilder('a')
                ->andWhere('a.transactionHistory LIKE :needle')
                ->setParameter('needle', '%,'.$transactionId.',%')
                ->setMaxResults(1)
                ->getQuery()
                ->getOneOrNullResult();
    }

    /** Annonce en ligne d'après le segment de son adresse : sa référence (ANN-…) ou son lien personnalisé. */
    public function findOnlineOneByKey(string $key): ?Announcement
    {
        return $this->online(null)
            ->andWhere(str_starts_with($key, 'ANN-') ? 'a.reference = :key' : 'a.slug = :key')
            ->setParameter('key', $key)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Admin tabs. "online" and "expired" are both Approved, split on endsAt.
     * $focusEmploi : voir findOnlinePage().
     *
     * @return list<Announcement>
     */
    public function findForAdmin(string $tab, ?bool $focusEmploi = null): array
    {
        $now = new \DateTimeImmutable();
        $qb = $this->createQueryBuilder('a');
        $this->filterFocusEmploi($qb, $focusEmploi);

        match ($tab) {
            'online' => $qb->andWhere('a.status = :approved AND a.endsAt > :now')
                ->setParameter('approved', AnnouncementStatus::Approved)->setParameter('now', $now)
                ->orderBy('a.endsAt', 'ASC'),
            'expired' => $qb->andWhere('a.status = :approved AND a.endsAt <= :now')
                ->setParameter('approved', AnnouncementStatus::Approved)->setParameter('now', $now)
                ->orderBy('a.endsAt', 'DESC'),
            'rejected' => $qb->andWhere('a.status = :status')->setParameter('status', AnnouncementStatus::Rejected)
                ->orderBy('a.reviewedAt', 'DESC'),
            'unpaid' => $qb->andWhere('a.status IN (:statuses)')
                ->setParameter('statuses', [AnnouncementStatus::PendingPayment, AnnouncementStatus::PaymentFailed])
                ->orderBy('a.createdAt', 'DESC'),
            // À valider : les plus anciennes d'abord (échéance de 48 h la plus proche).
            default => $qb->andWhere('a.status = :status')->setParameter('status', AnnouncementStatus::PendingReview)
                ->orderBy('a.paidAt', 'ASC'),
        };

        return $qb->getQuery()->getResult();
    }

    public function countPendingReview(?bool $focusEmploi = null): int
    {
        $qb = $this->createQueryBuilder('a')
            ->select('COUNT(a.id)')
            ->andWhere('a.status = :status')
            ->setParameter('status', AnnouncementStatus::PendingReview);
        $this->filterFocusEmploi($qb, $focusEmploi);

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Les annonces en ligne qui ont un document joint, pour la page « Documenthèque ».
     *
     * @return list<Announcement>
     */
    public function findOnlineWithDocument(): array
    {
        return $this->online(null)
            ->andWhere('a.document IS NOT NULL')
            ->orderBy('a.startsAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    private function online(?AnnouncementCategory $category, ?bool $focusEmploi = null): QueryBuilder
    {
        $qb = $this->createQueryBuilder('a')
            ->andWhere('a.status = :approved')
            ->andWhere('a.startsAt <= :now AND a.endsAt > :now')
            ->setParameter('approved', AnnouncementStatus::Approved)
            ->setParameter('now', new \DateTimeImmutable());

        if (null !== $category) {
            $qb->andWhere('a.category = :category')->setParameter('category', $category);
        }
        $this->filterFocusEmploi($qb, $focusEmploi);

        return $qb;
    }

    private function filterFocusEmploi(QueryBuilder $qb, ?bool $focusEmploi): void
    {
        if (null === $focusEmploi) {
            return;
        }

        $qb->andWhere($focusEmploi ? 'a.category = :focusEmploi' : 'a.category <> :focusEmploi')
            ->setParameter('focusEmploi', AnnouncementCategory::Job);
    }
}
