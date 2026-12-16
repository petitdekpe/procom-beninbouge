<?php

namespace App\Repository;

use App\Entity\OnePageView;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<OnePageView>
 */
class OnePageViewRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OnePageView::class);
    }

    /**
     * Chiffres de chaque one-page depuis $since (null : depuis le début).
     * « measured » : les réponses reçues depuis la première vue mesurée, seules
     * comparables aux visiteurs. Spam exclu.
     *
     * @return array<int, array{views: int, visitors: int, responses: int, measured: int, sources: array<string, int>}>
     */
    public function statsByPage(?\DateTimeImmutable $since): array
    {
        $connection = $this->getEntityManager()->getConnection();
        $params = ['since' => ($since ?? new \DateTimeImmutable('2000-01-01'))->format('Y-m-d H:i:s')];
        $empty = ['views' => 0, 'visitors' => 0, 'responses' => 0, 'measured' => 0, 'sources' => []];
        $stats = [];

        foreach ($connection->fetchAllAssociative('SELECT one_page_id, COUNT(*) AS views, COUNT(DISTINCT visitor_id) AS visitors FROM one_page_view WHERE created_at >= :since GROUP BY one_page_id', $params) as $row) {
            $stats[(int) $row['one_page_id']] = ['views' => (int) $row['views'], 'visitors' => (int) $row['visitors']] + $empty;
        }
        foreach ($connection->fetchAllAssociative('SELECT one_page_id, source, COUNT(*) AS views FROM one_page_view WHERE created_at >= :since GROUP BY one_page_id, source ORDER BY views DESC, source', $params) as $row) {
            $stats[(int) $row['one_page_id']]['sources'][$row['source']] = (int) $row['views'];
        }

        $responses = $connection->fetchAllAssociative(
            "SELECT s.one_page_id, COUNT(*) AS responses, COALESCE(SUM(s.created_at >= v.first_view), 0) AS measured
            FROM one_page_submission s
            LEFT JOIN (SELECT one_page_id, MIN(created_at) AS first_view FROM one_page_view GROUP BY one_page_id) v ON v.one_page_id = s.one_page_id
            WHERE s.status <> 'spam' AND s.created_at >= :since
            GROUP BY s.one_page_id",
            $params,
        );
        foreach ($responses as $row) {
            $id = (int) $row['one_page_id'];
            $stats[$id] = ['responses' => (int) $row['responses'], 'measured' => (int) $row['measured']] + ($stats[$id] ?? $empty);
        }

        return $stats;
    }
}
