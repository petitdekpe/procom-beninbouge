<?php

namespace App\Service\Mobile;

use App\Entity\Article;
use App\Entity\ArticleShare;
use App\Entity\ArticleView;
use App\Entity\Author;
use App\Entity\Comment;
use App\Entity\Enum\CommentStatus;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Lectures, partages et commentaires montrés par l'application mobile.
 */
final class ArticleStats
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Les trois compteurs de plusieurs articles, en trois requêtes.
     *
     * @param list<Article> $articles
     *
     * @return array<int, array{views: int, shares: int, comments: int}>
     */
    public function counts(array $articles): array
    {
        $ids = array_map(static fn (Article $a): int => (int) $a->getId(), $articles);
        $counts = array_fill_keys($ids, ['views' => 0, 'shares' => 0, 'comments' => 0]);
        if ([] === $ids) {
            return $counts;
        }

        foreach (['views' => ArticleView::class, 'shares' => ArticleShare::class, 'comments' => Comment::class] as $key => $class) {
            $qb = $this->entityManager->createQueryBuilder()
                ->select('IDENTITY(e.article) AS id, COUNT(e.id) AS total')
                ->from($class, 'e')
                ->andWhere('e.article IN (:ids)')
                ->setParameter('ids', $ids)
                ->groupBy('e.article');
            if (Comment::class === $class) {
                $qb->andWhere('e.status = :approved')->setParameter('approved', CommentStatus::Approved);
            }

            foreach ($qb->getQuery()->getArrayResult() as $row) {
                $counts[(int) $row['id']][$key] = (int) $row['total'];
            }
        }

        return $counts;
    }

    /** Lectures de tout le site, ou des seuls articles d'un auteur. */
    public function totalViews(?Author $author = null): int
    {
        $qb = $this->entityManager->createQueryBuilder()
            ->select('COUNT(v.id)')
            ->from(ArticleView::class, 'v');
        if (null !== $author) {
            $qb->join('v.article', 'a')->andWhere('a.author = :author')->setParameter('author', $author);
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }
}
