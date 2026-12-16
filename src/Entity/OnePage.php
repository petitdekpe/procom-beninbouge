<?php

namespace App\Entity;

use App\Entity\Enum\LogoEffect;
use App\Repository\OnePageRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Une one-page : page autonome écrite en HTML, CSS et JavaScript dans l'admin
 * (/i/{slug}), sans l'en-tête ni les styles du site. Deux d'entre
 * elles, au plus, ont leur logo à côté du menu (headerSlot 1 ou 2).
 *
 * Le HTML n'est pas nettoyé, contrairement à App\Entity\Page : voir
 * App\Security\Permission::OnePagesManage.
 */
#[ORM\Entity(repositoryClass: OnePageRepository::class)]
#[ORM\Table(name: 'one_page', options: ['engine' => 'InnoDB'])]
#[ORM\HasLifecycleCallbacks]
class OnePage
{
    /** Emplacements de logo à côté du menu. */
    public const HEADER_SLOTS = [1, 2];

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Sert aussi de nom accessible et d'infobulle au logo de l'en-tête. */
    #[ORM\Column(length: 120)]
    #[Assert\NotBlank(message: 'Donnez un titre à la one-page.')]
    #[Assert\Length(max: 120)]
    private ?string $title = null;

    #[ORM\Column(length: 160, unique: true)]
    #[Assert\Length(max: 160)]
    private ?string $slug = null;

    #[ORM\Column(length: 200, nullable: true)]
    #[Assert\Length(max: 200)]
    private ?string $metaDescription = null;

    #[ORM\Column(type: Types::TEXT, length: 16777215)]
    #[Assert\NotBlank(message: 'Le code HTML est vide.')]
    private ?string $html = null;

    #[ORM\Column(type: Types::TEXT, length: 16777215, nullable: true)]
    private ?string $css = null;

    /** URL publique du logo (WebP, SVG, ou GIF gardé animé), voir ImageUploader::uploadLogo(). */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $logo = null;

    #[ORM\Column(length: 20, enumType: LogoEffect::class)]
    private LogoEffect $logoEffect = LogoEffect::Grow;

    /** 1 ou 2 : place du logo à côté du menu ; null : pas dans l'en-tête. */
    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    #[Assert\Choice(choices: self::HEADER_SLOTS)]
    private ?int $headerSlot = null;

    #[ORM\Column]
    private bool $published = false;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
    }

    #[ORM\PreUpdate]
    public function touchUpdatedAt(): void
    {
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(?string $title): static
    {
        $this->title = $title;

        return $this;
    }

    public function getSlug(): ?string
    {
        return $this->slug;
    }

    public function setSlug(?string $slug): static
    {
        $this->slug = $slug;

        return $this;
    }

    public function getMetaDescription(): ?string
    {
        return $this->metaDescription;
    }

    public function setMetaDescription(?string $metaDescription): static
    {
        $this->metaDescription = $metaDescription;

        return $this;
    }

    public function getHtml(): ?string
    {
        return $this->html;
    }

    public function setHtml(?string $html): static
    {
        $this->html = $html;

        return $this;
    }

    public function getCss(): ?string
    {
        return $this->css;
    }

    public function setCss(?string $css): static
    {
        $this->css = $css;

        return $this;
    }

    public function getLogo(): ?string
    {
        return $this->logo;
    }

    public function setLogo(?string $logo): static
    {
        $this->logo = $logo;

        return $this;
    }

    /**
     * Image fixe d'un logo GIF (sa première image, enregistrée à côté de lui
     * par ImageUploader::uploadLogo()), pour les lecteurs qui ont demandé à
     * leur appareil de réduire les animations. Null si le logo est déjà fixe.
     */
    public function getLogoStill(): ?string
    {
        return null !== $this->logo && str_ends_with($this->logo, '.gif')
            ? substr($this->logo, 0, -4).'.webp'
            : null;
    }

    public function getLogoEffect(): LogoEffect
    {
        return $this->logoEffect;
    }

    public function setLogoEffect(LogoEffect $logoEffect): static
    {
        $this->logoEffect = $logoEffect;

        return $this;
    }

    public function getHeaderSlot(): ?int
    {
        return $this->headerSlot;
    }

    public function setHeaderSlot(?int $headerSlot): static
    {
        $this->headerSlot = $headerSlot;

        return $this;
    }

    public function isPublished(): bool
    {
        return $this->published;
    }

    public function setPublished(bool $published): static
    {
        $this->published = $published;

        return $this;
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
