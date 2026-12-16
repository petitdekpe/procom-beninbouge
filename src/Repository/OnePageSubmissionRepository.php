<?php

namespace App\Repository;

use App\Entity\Enum\ContactStatus;
use App\Entity\OnePage;
use App\Entity\OnePageSubmission;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<OnePageSubmission>
 */
class OnePageSubmissionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OnePageSubmission::class);
    }

    /** @return list<OnePageSubmission> les plus récentes d'abord ; sans statut : toutes, hors spam */
    public function findForPage(OnePage $page, ?ContactStatus $status): array
    {
        return $this->createQueryBuilder('s')
            ->where('s.onePage = :page')
            ->andWhere(null === $status ? 's.status != :status' : 's.status = :status')
            ->setParameter('page', $page)
            ->setParameter('status', $status ?? ContactStatus::Spam)
            ->orderBy('s.createdAt', 'DESC')
            ->addOrderBy('s.id', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /** @return array<int, array<string, int>> id de one-page => [statut => nombre] */
    public function countByPageAndStatus(): array
    {
        $rows = $this->createQueryBuilder('s')
            ->select('IDENTITY(s.onePage) AS page, s.status AS status, COUNT(s.id) AS total')
            ->groupBy('s.onePage, s.status')
            ->getQuery()
            ->getResult();

        $counts = [];
        foreach ($rows as $row) {
            $status = $row['status'] instanceof ContactStatus ? $row['status']->value : $row['status'];
            $counts[(int) $row['page']][$status] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * La même réponse est-elle arrivée sur cette page ces 7 derniers jours ?
     *
     * @param array<string, string> $answers
     */
    public function hasRecentDuplicate(OnePage $page, array $answers): bool
    {
        $recent = $this->createQueryBuilder('s')
            ->select('s.answers')
            ->where('s.onePage = :page')
            ->andWhere('s.createdAt >= :since')
            ->setParameter('page', $page)
            ->setParameter('since', new \DateTimeImmutable('-7 days'))
            ->getQuery()
            ->getArrayResult();

        ksort($answers);
        foreach ($recent as $row) {
            // MySQL ne garde pas l'ordre des clés d'un JSON.
            ksort($row['answers']);
            if ($row['answers'] === $answers) {
                return true;
            }
        }

        return false;
    }
}
