<?php

namespace App\Entity;

use App\Repository\AiClientRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Application d'IA (Claude…) inscrite d'elle-même auprès du serveur OAuth
 * du site (inscription dynamique, RFC 7591 : App\Controller\Ai\OAuthController).
 * S'inscrire ne donne aucun droit : il faut encore qu'une personne de la
 * rédaction l'autorise en se connectant (App\Entity\AiGrant).
 */
#[ORM\Entity(repositoryClass: AiClientRepository::class)]
#[ORM\Table(options: ['engine' => 'InnoDB'])]
class AiClient
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 64, unique: true)]
    private string $clientId;

    /** Empreinte SHA-256 du secret ; nulle pour un client « public » (PKCE seul). */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $secretHash = null;

    #[ORM\Column(length: 120)]
    private string $name;

    /** @var list<string> */
    #[ORM\Column(type: 'json')]
    private array $redirectUris;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @param list<string> $redirectUris */
    public function __construct(string $clientId, string $name, array $redirectUris, ?string $plainSecret = null)
    {
        $this->clientId = $clientId;
        $this->name = mb_substr('' === trim($name) ? 'Application d\'IA' : trim($name), 0, 120);
        $this->redirectUris = array_values($redirectUris);
        $this->secretHash = null === $plainSecret ? null : hash('sha256', $plainSecret);
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getClientId(): string
    {
        return $this->clientId;
    }

    public function getName(): string
    {
        return $this->name;
    }

    /** @return list<string> */
    public function getRedirectUris(): array
    {
        return $this->redirectUris;
    }

    public function hasRedirectUri(string $uri): bool
    {
        return \in_array($uri, $this->redirectUris, true);
    }

    public function isConfidential(): bool
    {
        return null !== $this->secretHash;
    }

    public function checkSecret(#[\SensitiveParameter] ?string $plainSecret): bool
    {
        if (null === $this->secretHash) {
            return true;
        }

        return null !== $plainSecret && hash_equals($this->secretHash, hash('sha256', $plainSecret));
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
