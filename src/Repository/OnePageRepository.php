<?php

namespace App\Repository;

use App\Entity\OnePage;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<OnePage>
 */
class OnePageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OnePage::class);
    }

    /**
     * Les one-pages dont le logo est à côté du menu, dans l'ordre des places
     * (voir App\Twig\AppExtension::headerOnePages()).
     *
     * @return list<OnePage>
     */
    public function findForHeader(): array
    {
        return $this->createQueryBuilder('o')
            ->andWhere('o.published = true')
            ->andWhere('o.headerSlot IS NOT NULL')
            ->andWhere('o.logo IS NOT NULL')
            ->orderBy('o.headerSlot', 'ASC')
            ->addOrderBy('o.id', 'DESC')
            ->setMaxResults(\count(OnePage::HEADER_SLOTS))
            ->getQuery()
            ->getResult();
    }

    /**
     * @return list<OnePage>
     */
    public function findPublished(): array
    {
        return $this->findBy(['published' => true], ['title' => 'ASC']);
    }
}
