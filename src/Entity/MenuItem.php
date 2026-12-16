<?php

namespace App\Entity;

use App\Entity\Enum\MenuIcon;
use App\Repository\MenuItemRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Une entrée du menu principal du site, gérée dans /admin/menu. Deux niveaux
 * au plus : une entrée et son sous-menu. L'affichage est préparé par
 * App\Service\MenuBuilder.
 */
#[ORM\Entity(repositoryClass: MenuItemRepository::class)]
#[ORM\Table(name: 'menu_item', options: ['engine' => 'InnoDB'])]
class MenuItem
{
    /** Destination « autre adresse » : c'est $url qui compte. */
    public const TARGET_URL = 'url';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Reste lu par les lecteurs d'écran et affiché au survol quand une image remplace le texte. */
    #[ORM\Column(length: 60)]
    #[Assert\NotBlank(message: 'Donnez un nom à cette entrée.')]
    #[Assert\Length(max: 60)]
    private ?string $label = null;

    /**
     * Où mène l'entrée : une page du site (« app_videos »), un contenu
     * (« category:3 », « page:2 », « onepage:1 »), « url », ou null pour un
     * simple titre de sous-menu. Voir App\Service\MenuBuilder.
     */
    #[ORM\Column(length: 60, nullable: true)]
    private ?string $target = null;

    #[ORM\Column(length: 500, nullable: true)]
    #[Assert\Length(max: 500)]
    private ?string $url = null;

    #[ORM\Column(length: 20, nullable: true, enumType: MenuIcon::class)]
    private ?MenuIcon $icon = null;

    /** Logo : adresse publique (/uploads/images/…) ou image du site (images/…). Passe avant $icon. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $image = null;

    /** Version du logo pour un fond sombre ; sans elle, $image sert partout. */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $imageDark = null;

    /** Faux : l'icône ou le logo remplace le texte. */
    #[ORM\Column]
    private bool $showLabel = true;

    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?self $parent = null;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $position = 0;

    #[ORM\Column]
    private bool $enabled = true;

    #[Assert\Callback]
    public function validateUrl(ExecutionContextInterface $context): void
    {
        // « / » suivi d'autre chose que « / » (//exemple.com est un autre site) ; pas de javascript:.
        if (self::TARGET_URL === $this->target && 1 !== preg_match('~^(?:https?://[^\s]+|/(?![/\\\\])[^\s]*)$~i', (string) $this->url)) {
            $context->buildViolation('Indiquez une adresse complète (https://…) ou une page du site (/ma-page).')->atPath('url')->addViolation();
        }
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getLabel(): ?string
    {
        return $this->label;
    }

    public function setLabel(?string $label): static
    {
        $this->label = $label;

        return $this;
    }

    public function getTarget(): ?string
    {
        return $this->target;
    }

    public function setTarget(?string $target): static
    {
        $this->target = $target;

        return $this;
    }

    public function getUrl(): ?string
    {
        return $this->url;
    }

    public function setUrl(?string $url): static
    {
        $this->url = $url;

        return $this;
    }

    public function getIcon(): ?MenuIcon
    {
        return $this->icon;
    }

    public function setIcon(?MenuIcon $icon): static
    {
        $this->icon = $icon;

        return $this;
    }

    public function getImage(): ?string
    {
        return $this->image;
    }

    public function setImage(?string $image): static
    {
        $this->image = $image;

        return $this;
    }

    public function getImageDark(): ?string
    {
        return $this->imageDark;
    }

    public function setImageDark(?string $imageDark): static
    {
        $this->imageDark = $imageDark;

        return $this;
    }

    public function isShowLabel(): bool
    {
        return $this->showLabel;
    }

    public function setShowLabel(bool $showLabel): static
    {
        $this->showLabel = $showLabel;

        return $this;
    }

    /** Le texte est affiché si on le demande, ou si rien ne le remplace. */
    public function isLabelVisible(): bool
    {
        return $this->showLabel || (null === $this->image && null === $this->icon);
    }

    public function getParent(): ?self
    {
        return $this->parent;
    }

    public function setParent(?self $parent): static
    {
        $this->parent = $parent;

        return $this;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): static
    {
        $this->position = $position;

        return $this;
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
}
