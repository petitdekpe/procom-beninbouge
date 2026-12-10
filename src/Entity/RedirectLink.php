<?php

namespace App\Entity;

use App\Repository\RedirectLinkRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Un lien court du site (/liens/{slug}) qui redirige vers une adresse
 * choisie : page du site ou site externe. Comme pour les documents, le slug
 * est fixé à la création et ne change plus : l'adresse déjà partagée reste
 * valable même si la destination est modifiée par la suite.
 */
#[ORM\Entity(repositoryClass: RedirectLinkRepository::class)]
#[ORM\Table(options: ['engine' => 'InnoDB'])]
class RedirectLink
{
    /** Adresse web complète (http/https) ou chemin du site commençant par « / ». */
    public const TARGET_PATTERN = '#^(https?://[^\s/]+\S*|/(?!/)\S*)$#i';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank(message: 'Donnez un nom au lien.')]
    #[Assert\Length(max: 255)]
    private ?string $name = null;

    #[ORM\Column(length: 180, unique: true)]
    private ?string $slug = null;

    #[ORM\Column(length: 500)]
    #[Assert\NotBlank(message: 'Indiquez l’adresse de destination.')]
    #[Assert\Length(max: 500)]
    #[Assert\Regex(pattern: self::TARGET_PATTERN, message: 'Saisissez une adresse commençant par http://, https:// ou « / » (page du site).')]
    private ?string $targetUrl = null;

    #[ORM\Column]
    private int $clickCount = 0;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function __toString(): string
    {
        return (string) $this->name;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): static
    {
        $this->name = null !== $name ? trim($name) : null;

        return $this;
    }

    public function getSlug(): ?string
    {
        return $this->slug;
    }

    public function setSlug(string $slug): static
    {
        $this->slug = $slug;

        return $this;
    }

    public function getTargetUrl(): ?string
    {
        return $this->targetUrl;
    }

    public function setTargetUrl(?string $targetUrl): static
    {
        $this->targetUrl = null !== $targetUrl ? trim($targetUrl) : null;
        $this->updatedAt = new \DateTimeImmutable();

        return $this;
    }

    public function getClickCount(): int
    {
        return $this->clickCount;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }
}
