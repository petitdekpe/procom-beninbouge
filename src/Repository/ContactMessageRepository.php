<?php

namespace App\Repository;

use App\Entity\ContactMessage;
use App\Entity\Enum\ContactStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ContactMessage>
 */
class ContactMessageRepository extends ServiceEntityRepository
{
    public const VIEW_UNREAD = 'unread';
    public const VIEW_ALL = 'all';
    public const VIEW_SPAM = 'spam';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ContactMessage::class);
    }

    /**
     * @param self::VIEW_* $view non lus (hors spam), tous (hors spam) ou spam
     *
     * @return list<ContactMessage> newest first
     */
    public function findForAdmin(string $view): array
    {
        $qb = $this->createQueryBuilder('m')->orderBy('m.createdAt', 'DESC');

        if (self::VIEW_SPAM === $view) {
            $qb->andWhere('m.status = :spam');
        } else {
            $qb->andWhere('m.status != :spam');
            if (self::VIEW_UNREAD === $view) {
                $qb->andWhere('m.isRead = false');
            }
        }

        return $qb->setParameter('spam', ContactStatus::Spam)->getQuery()->getResult();
    }

    /** Messages non lus, spam exclu (pastille du menu et du tableau de bord). */
    public function countUnread(): int
    {
        return (int) $this->createQueryBuilder('m')
            ->select('COUNT(m.id)')
            ->where('m.isRead = false')
            ->andWhere('m.status != :spam')
            ->setParameter('spam', ContactStatus::Spam)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function countSpam(): int
    {
        return $this->count(['status' => ContactStatus::Spam]);
    }

    /** Un message identique (à la casse et aux espaces près) est-il arrivé ces 7 derniers jours ? */
    public function hasRecentDuplicate(string $message): bool
    {
        $needle = mb_strtolower(preg_replace('/\s+/u', ' ', trim($message)) ?? $message);

        $candidates = $this->createQueryBuilder('m')
            ->select('m.message')
            ->where('m.createdAt >= :since')
            ->setParameter('since', new \DateTimeImmutable('-7 days'))
            ->getQuery()
            ->getSingleColumnResult();

        foreach ($candidates as $candidate) {
            if (mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $candidate)) ?? '') === $needle) {
                return true;
            }
        }

        return false;
    }
}
