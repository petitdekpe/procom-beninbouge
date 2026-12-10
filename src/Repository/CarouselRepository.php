<?php

namespace App\Repository;

use App\Entity\Carousel;
use App\Entity\Enum\ArticleStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Carousel>
 */
class CarouselRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Carousel::class);
    }

    /**
     * Latest published carousels, most recent first — feeds the homepage
     * "Carrousels" section and the "Autres carrousels" rail of a carousel page.
     *
     * @return list<Carousel>
     */
    public function findLatestPublished(int $limit, ?Carousel $except = null): array
    {
        $qb = $this->publishedQuery()->setMaxResults($limit);

        if (null !== $except) {
            $qb->andWhere('c.id != :except')->setParameter('except', $except->getId());
        }

        return $qb->getQuery()->getResult();
    }

    public function countPublished(): int
    {
        return (int) $this->publishedQuery()
            ->select('COUNT(c.id)')
            ->resetDQLPart('orderBy')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * One page of published carousels, most recent first — for the public
     * "Carrousels" listing (App\Controller\CarouselController::index).
     *
     * @return list<Carousel>
     */
    public function findPublishedPage(int $page, int $perPage): array
    {
        return $this->publishedQuery()
            ->setFirstResult(($page - 1) * $perPage)
            ->setMaxResults($perPage)
            ->getQuery()
            ->getResult();
    }

    /**
     * Published carousels that have at least one image, most recent first.
     * A carousel without any image has nothing to show, so it stays hidden.
     */
    private function publishedQuery(): QueryBuilder
    {
        return $this->createQueryBuilder('c')
            ->andWhere('c.status = :status')
            ->andWhere('EXISTS (SELECT 1 FROM App\Entity\CarouselSlide s WHERE s.carousel = c)')
            ->setParameter('status', ArticleStatus::Published)
            ->orderBy('c.publishedAt', 'DESC')
            ->addOrderBy('c.id', 'DESC');
    }
}
