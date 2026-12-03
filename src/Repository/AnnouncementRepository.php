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
     * @return list<Announcement> one page of online announcements, highest priority first then newest
     */
    public function findOnlinePage(?AnnouncementCategory $category, int $page, int $perPage): array
    {
        return $this->online($category)
            ->orderBy('a.priority', 'DESC')
            ->addOrderBy('a.startsAt', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->setFirstResult(($page - 1) * $perPage)
            ->setMaxResults($perPage)
            ->getQuery()
            ->getResult();
    }

    public function countOnline(?AnnouncementCategory $category = null): int
    {
        return (int) $this->online($category)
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

    /**
     * @return list<Announcement> online announcements that bought the homepage card, newest first
     */
    /** Dernière annonce en ligne avec un visuel : illustre la tuile « Focus emploi » de la une. */
    public function findLatestOnlineWithImage(): ?Announcement
    {
        return $this->online(null)
            ->andWhere('a.image IS NOT NULL')
            ->orderBy('a.priority', 'DESC')
            ->addOrderBy('a.startsAt', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    public function findOnlineForHomeCard(int $limit): array
    {
        return $this->online(null)
            ->andWhere('a.withHomeCard = true')
            ->orderBy('a.priority', 'DESC')
            ->addOrderBy('a.startsAt', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Online announcements that bought the homepage pop-up, shown as a slider.
     * The order is drawn at random on every request, weighted by priority
     * (AnnouncementPriority::weight()): every advertiser gets the first slide
     * in turn, a higher priority just comes first more often. Capped so the
     * slider stays short.
     *
     * @return list<Announcement>
     */
    public function findOnlinePopups(int $limit = 5): array
    {
        $announcements = $this->online(null)
            ->andWhere('a.withPopup = true')
            ->getQuery()
            ->getResult();

        return \array_slice(self::weightedShuffle($announcements), 0, $limit);
    }

    /**
     * Weighted random order (Efraimidis-Spirakis): each item gets the key
     * u^(1/weight), u uniform in ]0, 1], and items are sorted by decreasing key.
     * $random returns a float in ]0, 1]; injectable so tests are deterministic.
     *
     * @param list<Announcement>       $announcements
     * @param (callable(): float)|null $random
     *
     * @return list<Announcement>
     */
    public static function weightedShuffle(array $announcements, ?callable $random = null): array
    {
        $random ??= static fn (): float => mt_rand(1, mt_getrandmax()) / mt_getrandmax();

        $keyed = [];
        foreach ($announcements as $announcement) {
            $keyed[] = [$random() ** (1 / $announcement->getPriority()->weight()), $announcement];
        }
        usort($keyed, static fn (array $a, array $b): int => $b[0] <=> $a[0]);

        return array_column($keyed, 1);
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
     *
     * @return list<Announcement>
     */
    public function findForAdmin(string $tab): array
    {
        $now = new \DateTimeImmutable();
        $qb = $this->createQueryBuilder('a');

        match ($tab) {
            'online' => $qb->andWhere('a.status = :approved AND a.endsAt > :now')
                ->setParameter('approved', AnnouncementStatus::Approved)->setParameter('now', $now)
                ->orderBy('a.priority', 'DESC')->addOrderBy('a.endsAt', 'ASC'),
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

    public function countPendingReview(): int
    {
        return $this->count(['status' => AnnouncementStatus::PendingReview]);
    }

    private function online(?AnnouncementCategory $category): QueryBuilder
    {
        $qb = $this->createQueryBuilder('a')
            ->andWhere('a.status = :approved')
            ->andWhere('a.startsAt <= :now AND a.endsAt > :now')
            ->setParameter('approved', AnnouncementStatus::Approved)
            ->setParameter('now', new \DateTimeImmutable());

        if (null !== $category) {
            $qb->andWhere('a.category = :category')->setParameter('category', $category);
        }

        return $qb;
    }
}
