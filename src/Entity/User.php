<?php

namespace App\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use App\Repository\UserRepository;
use App\Security\Permission;
use App\State\UserRegisterProcessor;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Scheb\TwoFactorBundle\Model\BackupCodeInterface;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfiguration;
use Scheb\TwoFactorBundle\Model\Totp\TotpConfigurationInterface;
use Scheb\TwoFactorBundle\Model\Totp\TwoFactorInterface;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Serializer\Annotation\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Every registered user is at least ROLE_READER (can comment, react,
 * vote). ROLE_EDITOR (journaliste), ROLE_EDITOR_IN_CHIEF (rédacteur en
 * chef), ROLE_PROOFREADER (correcteur), ROLE_ADMIN and any custom role
 * (App\Entity\Role) are granted explicitly by an admin, from /admin/users
 * or through the dedicated /users/{id}/roles endpoint. What a role may do
 * in the back-office is defined by its permissions (App\Security\Permission).
 */
#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(options: ['engine' => 'InnoDB'])]
#[UniqueEntity(fields: ['email'], message: 'Cette adresse e-mail est déjà utilisée.')]
#[ApiResource(
    operations: [
        new GetCollection(security: "is_granted('ROLE_ADMIN')"),
        new Get(security: "is_granted('ROLE_ADMIN') or object == user"),
        new Post(
            processor: UserRegisterProcessor::class,
            validationContext: ['groups' => ['Default', 'user:write']],
        ),
        new Patch(
            uriTemplate: '/users/{id}/roles',
            security: "is_granted('ROLE_ADMIN')",
            denormalizationContext: ['groups' => ['user:manage_roles']],
        ),
    ],
    normalizationContext: ['groups' => ['user:read']],
    denormalizationContext: ['groups' => ['user:write']],
)]
class User implements UserInterface, PasswordAuthenticatedUserInterface, EquatableInterface, TwoFactorInterface, BackupCodeInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    #[Groups(['user:read'])]
    private ?int $id = null;

    #[ORM\Column(length: 180, unique: true)]
    #[Assert\NotBlank]
    #[Assert\Email]
    #[Groups(['user:read', 'user:write'])]
    private ?string $email = null;

    #[ORM\Column(length: 100)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 100)]
    #[Groups(['user:read', 'user:write'])]
    private ?string $displayName = null;

    /**
     * @var list<string>
     */
    #[ORM\Column]
    // Les rôles viennent de la table app_role (App\Entity\Role), y compris les
    // rôles personnalisés : on contrôle seulement la forme du code.
    #[Assert\All([new Assert\Regex(pattern: '/^ROLE_[A-Z0-9_]+$/')])]
    #[Groups(['user:read', 'user:manage_roles'])]
    private array $roles = [];

    /**
     * Permissions accordées à ce compte en plus de celles de ses rôles.
     * Réglées depuis /admin/users ; sans effet sur un administrateur (qui a
     * déjà tout). Lues par App\Security\PermissionChecker.
     *
     * @var list<string>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $extraPermissions = null;

    /**
     * Permissions retirées à ce compte, même si l'un de ses rôles les donne.
     * Prime sur les permissions accordées en plus.
     *
     * @var list<string>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $deniedPermissions = null;

    #[ORM\Column]
    private ?string $password = null;

    #[Assert\NotBlank(groups: ['user:write'])]
    #[Assert\Length(min: 8, groups: ['user:write'])]
    #[Groups(['user:write'])]
    private ?string $plainPassword = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    /**
     * Compte désactivé depuis /admin/users : connexion refusée
     * (App\Security\UserChecker), sans supprimer l'historique du compte.
     */
    #[ORM\Column(options: ['default' => true])]
    private bool $enabled = true;

    /**
     * Vrai tant que le mot de passe est un mot de passe temporaire envoyé par
     * e-mail : l'administration redirige alors vers le changement de mot de
     * passe (App\EventSubscriber\PasswordChangeSubscriber).
     */
    #[ORM\Column(options: ['default' => false])]
    private bool $mustChangePassword = false;

    /**
     * The editor's own "byline" identity (see Author::$user). Most users
     * never have one; it is created the first time ROLE_EDITOR is granted.
     */
    #[Groups(['user:read'])]
    #[ORM\OneToOne(mappedBy: 'user', targetEntity: Author::class)]
    private ?Author $author = null;

    /**
     * Secret de la double authentification par application (TOTP), ou null
     * tant que le compte ne l'a pas activée (App\Controller\Admin\TwoFactorController).
     */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $totpSecret = null;

    /**
     * Codes de secours de la double authentification, à usage unique : seules
     * leurs empreintes (SHA-256) sont conservées.
     *
     * @var list<string>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $backupCodes = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    /**
     * Ce qui est gardé dans la session : l'identité, jamais le mot de passe
     * (seulement son empreinte, pour couper la session quand il change) ni le
     * secret de la double authentification.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        return [
            'id' => $this->id,
            'email' => $this->email,
            'password' => hash('crc32c', (string) $this->password),
            'roles' => $this->roles,
            'enabled' => $this->enabled,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $this->id = $data['id'] ?? null;
        $this->email = $data['email'] ?? null;
        $this->password = $data['password'] ?? null;
        $this->roles = $data['roles'] ?? [];
        $this->enabled = $data['enabled'] ?? true;
    }

    /**
     * Une session ouverte est coupée dès que le compte change : mot de passe
     * modifié, rôles retirés, compte désactivé. ($this est l'utilisateur de la
     * session, $user celui qui vient d'être relu en base.)
     */
    public function isEqualTo(UserInterface $user): bool
    {
        if (!$user instanceof self) {
            return false;
        }

        $roles = $this->roles;
        $currentRoles = $user->roles;
        sort($roles);
        sort($currentRoles);

        return $this->id === $user->id
            && $this->email === $user->email
            && ($this->password === $user->password || $this->password === hash('crc32c', (string) $user->password))
            && $roles === $currentRoles
            && $this->enabled === $user->enabled
            && $user->enabled;
    }

    // --- Double authentification (TOTP) ----------------------------------------

    public function isTotpAuthenticationEnabled(): bool
    {
        return null !== $this->totpSecret && '' !== $this->totpSecret;
    }

    public function getTotpAuthenticationUsername(): string
    {
        return (string) $this->email;
    }

    public function getTotpAuthenticationConfiguration(): ?TotpConfigurationInterface
    {
        return $this->isTotpAuthenticationEnabled()
            ? new TotpConfiguration((string) $this->totpSecret, TotpConfiguration::ALGORITHM_SHA1, 30, 6)
            : null;
    }

    public function setTotpSecret(?string $totpSecret): static
    {
        $this->totpSecret = $totpSecret;
        if (null === $totpSecret) {
            $this->backupCodes = null;
        }

        return $this;
    }

    /**
     * Remplace les codes de secours par ceux-ci (en clair : seules leurs
     * empreintes sont gardées, l'appelant les montre une seule fois).
     *
     * @param list<string> $codes
     */
    public function replaceBackupCodes(array $codes): static
    {
        $this->backupCodes = array_map(self::hashBackupCode(...), $codes);

        return $this;
    }

    public function countBackupCodes(): int
    {
        return \count($this->backupCodes ?? []);
    }

    public function isBackupCode(string $code): bool
    {
        $hash = self::hashBackupCode($code);
        foreach ($this->backupCodes ?? [] as $stored) {
            if (hash_equals($stored, $hash)) {
                return true;
            }
        }

        return false;
    }

    public function invalidateBackupCode(string $code): void
    {
        $hash = self::hashBackupCode($code);
        $this->backupCodes = array_values(array_filter(
            $this->backupCodes ?? [],
            static fn (string $stored) => !hash_equals($stored, $hash),
        ));
    }

    /** Sans tirets, espaces ni casse : « abcde-fghij » vaut « ABCDEFGHIJ ». */
    private static function hashBackupCode(string $code): string
    {
        return hash('sha256', strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', $code)));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(string $email): static
    {
        $this->email = $email;

        return $this;
    }

    public function getDisplayName(): ?string
    {
        return $this->displayName;
    }

    public function setDisplayName(string $displayName): static
    {
        $this->displayName = $displayName;

        return $this;
    }

    public function getUserIdentifier(): string
    {
        return (string) $this->email;
    }

    /**
     * @return list<string>
     */
    public function getRoles(): array
    {
        $roles = $this->roles;
        $roles[] = 'ROLE_READER';

        return array_values(array_unique($roles));
    }

    /**
     * @param list<string> $roles
     */
    public function setRoles(array $roles): static
    {
        $this->roles = $roles;

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getExtraPermissions(): array
    {
        return $this->extraPermissions ?? [];
    }

    /**
     * @param list<string> $permissions
     */
    public function setExtraPermissions(array $permissions): static
    {
        $this->extraPermissions = self::cleanPermissions($permissions);

        return $this;
    }

    /**
     * @return list<string>
     */
    public function getDeniedPermissions(): array
    {
        return $this->deniedPermissions ?? [];
    }

    /**
     * @param list<string> $permissions
     */
    public function setDeniedPermissions(array $permissions): static
    {
        $this->deniedPermissions = self::cleanPermissions($permissions);

        return $this;
    }

    public function hasPermissionOverrides(): bool
    {
        return [] !== $this->getExtraPermissions() || [] !== $this->getDeniedPermissions();
    }

    /**
     * Ne garde que des permissions qui existent (Permission), sans doublon.
     *
     * @param list<string> $permissions
     *
     * @return list<string>
     */
    private static function cleanPermissions(array $permissions): array
    {
        return array_values(array_intersect(Permission::values(), $permissions));
    }

    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(string $password): static
    {
        $this->password = $password;

        return $this;
    }

    public function getPlainPassword(): ?string
    {
        return $this->plainPassword;
    }

    public function setPlainPassword(?string $plainPassword): static
    {
        $this->plainPassword = $plainPassword;

        return $this;
    }

    public function eraseCredentials(): void
    {
        $this->plainPassword = null;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): static
    {
        $this->enabled = $enabled;

        return $this;
    }

    public function isMustChangePassword(): bool
    {
        return $this->mustChangePassword;
    }

    public function setMustChangePassword(bool $mustChangePassword): static
    {
        $this->mustChangePassword = $mustChangePassword;

        return $this;
    }

    public function getAuthor(): ?Author
    {
        return $this->author;
    }
}
