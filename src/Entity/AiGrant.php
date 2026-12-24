<?php

namespace App\Entity;

use App\Repository\AiGrantRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Autorisation donnée par une personne de la rédaction à une application
 * d'IA (App\Entity\AiClient) : l'IA agit alors en son nom, avec ses
 * permissions, sur le serveur MCP du site (App\Controller\Ai\McpController).
 *
 * Seules les empreintes SHA-256 des jetons sont conservées. Le jeton d'accès
 * vit ACCESS_TTL secondes ; le jeton de renouvellement, REFRESH_DAYS jours
 * après son dernier usage, et change à chaque usage. Comme pour l'application
 * mobile, tout tombe dès que le compte est désactivé ou que son mot de passe
 * change. Révocable depuis « Accès IA » dans l'administration.
 */
#[ORM\Entity(repositoryClass: AiGrantRepository::class)]
#[ORM\Table(options: ['engine' => 'InnoDB'])]
class AiGrant
{
    public const ACCESS_TTL = 3600;
    public const REFRESH_DAYS = 30;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    #[ORM\ManyToOne(targetEntity: AiClient::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private AiClient $client;

    #[ORM\Column(length: 64, unique: true)]
    private string $accessTokenHash;

    #[ORM\Column]
    private \DateTimeImmutable $accessExpiresAt;

    #[ORM\Column(length: 64, unique: true)]
    private string $refreshTokenHash;

    #[ORM\Column]
    private \DateTimeImmutable $refreshExpiresAt;

    #[ORM\Column(length: 64)]
    private string $passwordFingerprint;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $lastUsedAt;

    public function __construct(User $user, AiClient $client)
    {
        $this->user = $user;
        $this->client = $client;
        $this->passwordFingerprint = self::fingerprint($user);
        $this->createdAt = new \DateTimeImmutable();
        $this->lastUsedAt = $this->createdAt;
    }

    public static function hash(string $plainToken): string
    {
        return hash('sha256', $plainToken);
    }

    private static function fingerprint(User $user): string
    {
        return hash('sha256', (string) $user->getPassword());
    }

    /**
     * Émet une nouvelle paire de jetons ; les précédents cessent aussitôt de servir.
     *
     * @return array{access: string, refresh: string}
     */
    public function issueTokens(?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $access = 'bba_'.bin2hex(random_bytes(32));
        $refresh = 'bbr_'.bin2hex(random_bytes(32));

        $this->accessTokenHash = self::hash($access);
        $this->accessExpiresAt = $now->modify(sprintf('+%d seconds', self::ACCESS_TTL));
        $this->refreshTokenHash = self::hash($refresh);
        $this->refreshExpiresAt = $now->modify(sprintf('+%d days', self::REFRESH_DAYS));
        $this->lastUsedAt = $now;

        return ['access' => $access, 'refresh' => $refresh];
    }

    /** Le compte peut-il encore agir par cette autorisation ? */
    private function accountAllows(): bool
    {
        return $this->user->isEnabled()
            && !$this->user->isMustChangePassword()
            && hash_equals($this->passwordFingerprint, self::fingerprint($this->user));
    }

    public function isAccessUsable(?\DateTimeImmutable $now = null): bool
    {
        return $this->accountAllows() && $this->accessExpiresAt > ($now ?? new \DateTimeImmutable());
    }

    public function isRefreshUsable(?\DateTimeImmutable $now = null): bool
    {
        return $this->accountAllows() && $this->refreshExpiresAt > ($now ?? new \DateTimeImmutable());
    }

    /** Rafraîchit la date d'usage au plus toutes les 10 minutes. Vrai s'il faut enregistrer. */
    public function touch(?\DateTimeImmutable $now = null): bool
    {
        $now ??= new \DateTimeImmutable();
        if ($this->lastUsedAt > $now->modify('-10 minutes')) {
            return false;
        }
        $this->lastUsedAt = $now;

        return true;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getClient(): AiClient
    {
        return $this->client;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getLastUsedAt(): \DateTimeImmutable
    {
        return $this->lastUsedAt;
    }

    public function getRefreshExpiresAt(): \DateTimeImmutable
    {
        return $this->refreshExpiresAt;
    }
}
