<?php

namespace App\Repository;

use App\Entity\RedirectLink;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<RedirectLink>
 */
class RedirectLinkRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RedirectLink::class);
    }

    /**
     * Incrémente le compteur en une seule requête UPDATE, sans charger ni
     * flusher l'entité (appelé à chaque clic public).
     */
    public function incrementClickCount(RedirectLink $link): void
    {
        $this->createQueryBuilder('l')
            ->update()
            ->set('l.clickCount', 'l.clickCount + 1')
            ->where('l.id = :id')
            ->setParameter('id', $link->getId())
            ->getQuery()
            ->execute();
    }
}
