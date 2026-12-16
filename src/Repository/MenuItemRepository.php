<?php

namespace App\Repository;

use App\Entity\MenuItem;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<MenuItem>
 */
class MenuItemRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MenuItem::class);
    }

    /**
     * Les entrées d'un même niveau, dans l'ordre : le menu (null) ou le sous-menu de $parent.
     *
     * @return list<MenuItem>
     */
    public function findLevel(?MenuItem $parent): array
    {
        return $this->findBy(['parent' => $parent], ['position' => 'ASC', 'id' => 'ASC']);
    }
}
