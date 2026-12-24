<?php

namespace App\Repository;

use App\Entity\AiClient;
use App\Entity\AiGrant;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AiGrant>
 */
class AiGrantRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AiGrant::class);
    }

    public function findOneByAccessToken(string $plainToken): ?AiGrant
    {
        return $this->findOneBy(['accessTokenHash' => AiGrant::hash($plainToken)]);
    }

    public function findOneByRefreshToken(string $plainToken): ?AiGrant
    {
        return $this->findOneBy(['refreshTokenHash' => AiGrant::hash($plainToken)]);
    }

    /**
     * @return list<AiGrant> les autorisations encore utilisables, d'un compte ou de tous
     */
    public function findActive(?User $user = null): array
    {
        $qb = $this->createQueryBuilder('g')
            ->addSelect('c', 'u')
            ->join('g.client', 'c')
            ->join('g.user', 'u')
            ->andWhere('g.refreshExpiresAt > :now')
            ->setParameter('now', new \DateTimeImmutable())
            ->orderBy('g.lastUsedAt', 'DESC');
        if (null !== $user) {
            $qb->andWhere('g.user = :user')->setParameter('user', $user);
        }

        return array_values(array_filter($qb->getQuery()->getResult(), static fn (AiGrant $grant): bool => $grant->isRefreshUsable()));
    }

    /** Une nouvelle autorisation du même compte pour la même application remplace les précédentes. */
    public function removeFor(User $user, AiClient $client): void
    {
        $this->createQueryBuilder('g')
            ->delete()
            ->andWhere('g.user = :user')
            ->andWhere('g.client = :client')
            ->setParameter('user', $user)
            ->setParameter('client', $client)
            ->getQuery()
            ->execute();
    }
}
