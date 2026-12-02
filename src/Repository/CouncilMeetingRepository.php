<?php

namespace App\Repository;

use App\Entity\CouncilMeeting;
use App\Entity\Enum\ArticleStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Un conseil n'est public que publié ET avec son compte rendu.
 *
 * @extends ServiceEntityRepository<CouncilMeeting>
 */
class CouncilMeetingRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, CouncilMeeting::class);
    }

    /**
     * Le dernier conseil publié (par date de publication : un conseil ajouté
     * en rattrapage reste « le dernier ajouté ») — celui que l'accueil met en avant.
     */
    public function findLatestPublished(): ?CouncilMeeting
    {
        return $this->publishedQuery()
            ->orderBy('c.publishedAt', 'DESC')
            ->addOrderBy('c.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @return list<CouncilMeeting>
     */
    public function findPublishedPage(int $page, int $perPage): array
    {
        return $this->publishedQuery()
            ->orderBy('c.meetingDate', 'DESC')
            ->addOrderBy('c.id', 'DESC')
            ->setFirstResult(($page - 1) * $perPage)
            ->setMaxResults($perPage)
            ->getQuery()
            ->getResult();
    }

    public function countPublished(): int
    {
        return (int) $this->createQueryBuilder('c')
            ->select('COUNT(c.id)')
            ->andWhere('c.status = :status')
            ->andWhere('c.report IS NOT NULL')
            ->setParameter('status', ArticleStatus::Published)
            ->getQuery()
            ->getSingleScalarResult();
    }

    private function publishedQuery(): QueryBuilder
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.status = :status')
            ->andWhere('c.report IS NOT NULL')
            ->setParameter('status', ArticleStatus::Published);
    }
}
