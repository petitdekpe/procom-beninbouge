<?php

namespace App\Repository;

use App\Entity\BillingRequest;
use App\Entity\Enum\ContactStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<BillingRequest>
 */
class BillingRequestRepository extends ServiceEntityRepository
{
    public const VIEW_UNREAD = 'unread';
    public const VIEW_ALL = 'all';
    public const VIEW_SPAM = 'spam';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, BillingRequest::class);
    }

    /**
     * @param self::VIEW_* $view non lues (hors spam), toutes (hors spam) ou spam
     *
     * @return list<BillingRequest> les plus récentes d'abord
     */
    public function findForAdmin(string $view): array
    {
        $qb = $this->createQueryBuilder('r')->orderBy('r.createdAt', 'DESC');

        if (self::VIEW_SPAM === $view) {
            $qb->andWhere('r.status = :spam');
        } else {
            $qb->andWhere('r.status != :spam');
            if (self::VIEW_UNREAD === $view) {
                $qb->andWhere('r.isRead = false');
            }
        }

        return $qb->setParameter('spam', ContactStatus::Spam)->getQuery()->getResult();
    }

    /** Demandes non lues, spam exclu (pastille du menu et du tableau de bord). */
    public function countUnread(): int
    {
        return (int) $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->where('r.isRead = false')
            ->andWhere('r.status != :spam')
            ->setParameter('spam', ContactStatus::Spam)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function countSpam(): int
    {
        return $this->count(['status' => ContactStatus::Spam]);
    }

    /** Une demande du même numéro est-elle déjà arrivée ces 10 dernières minutes ? (double envoi) */
    public function hasVeryRecentFromPhone(string $phone): bool
    {
        return (int) $this->createQueryBuilder('r')
            ->select('COUNT(r.id)')
            ->where('r.phone = :phone')
            ->andWhere('r.createdAt >= :since')
            ->setParameter('phone', $phone)
            ->setParameter('since', new \DateTimeImmutable('-10 minutes'))
            ->getQuery()
            ->getSingleScalarResult() > 0;
    }
}
