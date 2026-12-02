<?php

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Une nomination décidée en Conseil des ministres : la personne nommée, son
 * poste et, facultativement, une courte biographie. Gérée depuis l'étape
 * « Nominations » du formulaire du conseil ; affichée sur sa page publique,
 * dans l'ordre de saisie (position).
 */
#[ORM\Entity]
#[ORM\Table(options: ['engine' => 'InnoDB'])]
class CouncilAppointment
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'appointments')]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?CouncilMeeting $councilMeeting = null;

    #[ORM\Column(length: 160)]
    #[Assert\NotBlank(message: 'Indiquez le nom de la personne nommée.')]
    #[Assert\Length(max: 160)]
    private ?string $name = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank(message: 'Indiquez le poste.')]
    #[Assert\Length(max: 255)]
    private ?string $position = null;

    #[ORM\Column(type: 'text', nullable: true)]
    #[Assert\Length(max: 3000)]
    private ?string $bio = null;

    /** Photo facultative (URL d'une image téléversée, affichée en entier). */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $photo = null;

    /** Rang d'affichage (0 en premier), renseigné par le formulaire selon l'ordre des lignes. */
    #[ORM\Column(options: ['default' => 0])]
    private int $sortOrder = 0;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCouncilMeeting(): ?CouncilMeeting
    {
        return $this->councilMeeting;
    }

    public function setCouncilMeeting(?CouncilMeeting $councilMeeting): static
    {
        $this->councilMeeting = $councilMeeting;

        return $this;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): static
    {
        $this->name = null === $name ? null : trim($name);

        return $this;
    }

    public function getPosition(): ?string
    {
        return $this->position;
    }

    public function setPosition(?string $position): static
    {
        $this->position = null === $position ? null : trim($position);

        return $this;
    }

    public function getBio(): ?string
    {
        return $this->bio;
    }

    public function setBio(?string $bio): static
    {
        $bio = null === $bio ? null : trim($bio);
        $this->bio = '' === $bio ? null : $bio;

        return $this;
    }

    public function getPhoto(): ?string
    {
        return $this->photo;
    }

    public function setPhoto(?string $photo): static
    {
        $this->photo = '' === $photo ? null : $photo;

        return $this;
    }

    /**
     * Identifiant d'adresse : « 12-awa-koffi » (l'identifiant garantit l'unicité,
     * le nom rend l'adresse lisible). Voir CouncilMeetingController::appointment().
     */
    public function getRef(): string
    {
        $slug = (string) (new AsciiSlugger('fr'))->slug((string) $this->name)->lower();

        return $this->id.('' !== $slug ? '-'.mb_substr($slug, 0, 80) : '');
    }

    /** Initiales affichées à la place de la photo. */
    public function getInitials(): string
    {
        $words = preg_split('/\s+/u', trim((string) $this->name), -1, \PREG_SPLIT_NO_EMPTY) ?: [];
        $initials = '';
        foreach (\array_slice($words, 0, 2) as $word) {
            $initials .= mb_strtoupper(mb_substr($word, 0, 1));
        }

        return $initials;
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
