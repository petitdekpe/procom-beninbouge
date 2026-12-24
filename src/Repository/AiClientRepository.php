<?php

namespace App\Repository;

use App\Entity\AiClient;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AiClient>
 */
class AiClientRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AiClient::class);
    }

    public function findOneByClientId(string $clientId): ?AiClient
    {
        return '' === $clientId ? null : $this->findOneBy(['clientId' => $clientId]);
    }
}
