<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Une image d'un carrousel (App\Entity\Carousel). Gérée depuis le formulaire
 * du carrousel ; affichée dans l'ordre de sortOrder.
 */
#[ORM\Entity]
#[ORM\Table(options: ['engine' => 'InnoDB'])]
class CarouselSlide
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'slides')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Carousel $carousel = null;

    /** URL d'une image téléversée (/uploads/images/…). */
    #[ORM\Column(length: 255)]
    private ?string $image = null;

    /** Description de l'image pour les lecteurs d'écran. */
    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    private ?string $alt = null;

    /** Rang d'affichage (0 en premier). */
    #[ORM\Column(options: ['default' => 0])]
    private int $sortOrder = 0;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCarousel(): ?Carousel
    {
        return $this->carousel;
    }

    public function setCarousel(?Carousel $carousel): static
    {
        $this->carousel = $carousel;

        return $this;
    }

    public function getImage(): ?string
    {
        return $this->image;
    }

    public function setImage(string $image): static
    {
        $this->image = $image;

        return $this;
    }

    public function getAlt(): ?string
    {
        return $this->alt;
    }

    public function setAlt(?string $alt): static
    {
        $alt = null === $alt ? null : trim($alt);
        $this->alt = '' === $alt ? null : $alt;

        return $this;
    }

    public function getSortOrder(): int
    {
        return $this->sortOrder;
    }

    public function setSortOrder(int $sortOrder): static
    {
        $this->sortOrder = $sortOrder;

        return $this;
    }
}
