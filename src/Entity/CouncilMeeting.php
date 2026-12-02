<?php

namespace App\Entity;

use App\Entity\Enum\ArticleStatus;
use App\Repository\CouncilMeetingRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Un Conseil des ministres : sa date, une présentation (texte enrichi), deux
 * documents facultatifs (« Les grandes décisions » et « Le compte rendu »,
 * des App\Entity\Document de la documenthèque, donc téléchargeables via
 * /documents/{slug}) et les articles que la rédaction y rattache. Contenu à
 * part entière, géré uniquement depuis /admin/conseils-des-ministres ; sa
 * page publique est /conseil-des-ministres/{slug}.
 *
 * Sur l'accueil, le dernier conseil publié s'affiche juste après le bandeau « En continu » pendant FRESH_DAYS jours après sa
 * publication, puis passe au-dessus de la section « Récap » (voir isFresh()).
 */
#[ORM\Entity(repositoryClass: CouncilMeetingRepository::class)]
#[ORM\Table(options: ['engine' => 'InnoDB'])]
#[ORM\HasLifecycleCallbacks]
class CouncilMeeting
{
    /** Durée pendant laquelle un conseil tout juste publié reste en tête d'accueil. */
    public const FRESH_DAYS = 7;

    /** Vignette des conseils et couverture par défaut de leurs articles (fichier dans public/images/). */
    public const DEFAULT_COVER = '/images/conseil-des-ministres-defaut.jpg';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank(message: 'Donnez un titre au conseil.')]
    #[Assert\Length(max: 255)]
    private ?string $title = null;

    #[ORM\Column(length: 280, unique: true)]
    #[Assert\Length(max: 280)]
    private ?string $slug = null;

    #[ORM\Column(type: 'date_immutable')]
    #[Assert\NotNull(message: 'Indiquez la date du conseil.')]
    private ?\DateTimeImmutable $meetingDate = null;

    /** Présentation (HTML de l'éditeur riche, affichée avec le filtre rich_text). */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $summary = null;

    /** Case « Afficher la présentation sur le site » : décochée, la présentation reste saisie mais n'est pas publiée. */
    #[ORM\Column(options: ['default' => true])]
    private bool $showSummary = true;

    /** « Les grandes décisions » à télécharger (facultatif). */
    #[ORM\ManyToOne(targetEntity: Document::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Document $decisions = null;

    /** « Le compte rendu » à télécharger (facultatif). */
    #[ORM\ManyToOne(targetEntity: Document::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Document $report = null;

    #[ORM\Column(length: 70, nullable: true)]
    private ?string $metaTitle = null;

    #[ORM\Column(length: 200, nullable: true)]
    private ?string $metaDescription = null;

    /** Seuls Draft et Published sont proposés dans l'admin. */
    #[ORM\Column(length: 20, enumType: ArticleStatus::class)]
    private ArticleStatus $status = ArticleStatus::Draft;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $publishedAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column]
    private \DateTimeImmutable $updatedAt;

    /**
     * Articles rattachés (côté propriétaire : Article::$councilMeeting).
     *
     * @var Collection<int, Article>
     */
    #[ORM\OneToMany(targetEntity: Article::class, mappedBy: 'councilMeeting')]
    #[ORM\OrderBy(['publishedAt' => 'DESC', 'id' => 'DESC'])]
    private Collection $articles;

    /**
     * Nominations décidées en conseil (nom, poste, bio facultative), dans l'ordre de saisie.
     *
     * @var Collection<int, CouncilAppointment>
     */
    #[ORM\OneToMany(targetEntity: CouncilAppointment::class, mappedBy: 'councilMeeting', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['sortOrder' => 'ASC', 'id' => 'ASC'])]
    private Collection $appointments;

    public function __construct()
    {
        $this->articles = new ArrayCollection();
        $this->appointments = new ArrayCollection();
        $this->createdAt = new \DateTimeImmutable();
        $this->updatedAt = new \DateTimeImmutable();
    }

    public function __toString(): string
    {
        return (string) $this->title;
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
        $this->title = null !== $title ? trim($title) : null;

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

    public function getMeetingDate(): ?\DateTimeImmutable
    {
        return $this->meetingDate;
    }

    /**
     * Le titre d'un conseil est sa date : il est (re)généré ici, jamais saisi.
     */
    public function setMeetingDate(?\DateTimeImmutable $meetingDate): static
    {
        $this->meetingDate = $meetingDate;
        if (null !== $meetingDate) {
            $this->title = self::titleFor($meetingDate);
        }

        return $this;
    }

    /**
     * « Conseil des ministres du mercredi 2 décembre 2026 ».
     */
    public static function titleFor(\DateTimeInterface $date): string
    {
        return 'Conseil des ministres '.self::dateLabelFor($date);
    }

    /**
     * « du mercredi 2 décembre 2026 » : la seconde ligne du titre sur la page publique.
     */
    public static function dateLabelFor(\DateTimeInterface $date): string
    {
        $days = [1 => 'lundi', 2 => 'mardi', 3 => 'mercredi', 4 => 'jeudi', 5 => 'vendredi', 6 => 'samedi', 7 => 'dimanche'];
        $months = [1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

        return sprintf(
            'du %s %d %s %d',
            $days[(int) $date->format('N')],
            (int) $date->format('j'),
            $months[(int) $date->format('n')],
            (int) $date->format('Y'),
        );
    }

    public function getDateLabel(): string
    {
        return $this->meetingDate ? self::dateLabelFor($this->meetingDate) : '';
    }

    public function getSummary(): ?string
    {
        return $this->summary;
    }

    public function setSummary(?string $summary): static
    {
        $summary = null === $summary ? null : trim($summary);
        $this->summary = '' === $summary ? null : $summary;

        return $this;
    }

    public function getDecisions(): ?Document
    {
        return $this->decisions;
    }

    public function setDecisions(?Document $decisions): static
    {
        $this->decisions = $decisions;

        return $this;
    }

    public function isShowSummary(): bool
    {
        return $this->showSummary;
    }

    public function setShowSummary(bool $showSummary): static
    {
        $this->showSummary = $showSummary;

        return $this;
    }

    /**
     * La présentation telle qu'on peut l'afficher sur le site : null si elle
     * est vide ou si l'équipe a décoché « Afficher la présentation ».
     */
    public function getVisibleSummary(): ?string
    {
        return $this->showSummary ? $this->summary : null;
    }

    public function getReport(): ?Document
    {
        return $this->report;
    }

    public function setReport(?Document $report): static
    {
        $this->report = $report;

        return $this;
    }

    public function getMetaTitle(): ?string
    {
        return $this->metaTitle;
    }

    public function setMetaTitle(?string $metaTitle): static
    {
        $this->metaTitle = $metaTitle;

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

    public function getStatus(): ArticleStatus
    {
        return $this->status;
    }

    public function setStatus(ArticleStatus $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function isPublished(): bool
    {
        return ArticleStatus::Published === $this->status;
    }

    public function getPublishedAt(): ?\DateTimeImmutable
    {
        return $this->publishedAt;
    }

    public function setPublishedAt(?\DateTimeImmutable $publishedAt): static
    {
        $this->publishedAt = $publishedAt;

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

    /**
     * @return Collection<int, Article>
     */
    public function getArticles(): Collection
    {
        return $this->articles;
    }

    /**
     * @return Collection<int, CouncilAppointment>
     */
    public function getAppointments(): Collection
    {
        return $this->appointments;
    }

    public function addAppointment(CouncilAppointment $appointment): static
    {
        if (!$this->appointments->contains($appointment)) {
            $this->appointments->add($appointment);
            $appointment->setCouncilMeeting($this);
        }

        return $this;
    }

    public function removeAppointment(CouncilAppointment $appointment): static
    {
        $this->appointments->removeElement($appointment);

        return $this;
    }

    /**
     * Articles publiés, du plus récent au plus ancien (page publique).
     *
     * @return list<Article>
     */
    public function getPublishedArticles(): array
    {
        return array_values($this->articles->filter(
            static fn (Article $article): bool => ArticleStatus::Published === $article->getStatus(),
        )->toArray());
    }

    /**
     * Les documents à télécharger, dans l'ordre d'affichage (grandes décisions,
     * puis compte rendu) ; ceux qui n'existent pas sont omis. Liste vide : le
     * conseil n'affiche alors que son bouton « Voir plus ».
     *
     * @return list<array{label: string, document: Document}>
     */
    public function getDownloads(): array
    {
        $downloads = [];
        if (null !== $this->decisions) {
            $downloads[] = ['label' => 'Les grandes décisions', 'document' => $this->decisions];
        }
        if (null !== $this->report) {
            $downloads[] = ['label' => 'Le compte rendu', 'document' => $this->report];
        }

        return $downloads;
    }

    /**
     * Vrai pendant FRESH_DAYS jours après la publication : le conseil
     * s'affiche alors juste après le bandeau « En continu » de l'accueil.
     */
    public function isFresh(?\DateTimeImmutable $now = null): bool
    {
        if (!$this->isPublished() || null === $this->publishedAt) {
            return false;
        }

        $now ??= new \DateTimeImmutable();

        return $this->publishedAt > $now->modify('-'.self::FRESH_DAYS.' days');
    }

    /**
     * Fin de la période « en tête d'accueil » (pour l'affichage en admin).
     */
    public function getFreshUntil(): ?\DateTimeImmutable
    {
        return $this->publishedAt?->modify('+'.self::FRESH_DAYS.' days');
    }

    /**
     * schema.org structured data for the public page.
     *
     * @return array<string, mixed>
     */
    public function getStructuredData(): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'Event',
            'name' => $this->title,
            'description' => $this->metaDescription ?: $this->title,
            'startDate' => $this->meetingDate?->format('Y-m-d'),
            'eventStatus' => 'https://schema.org/EventScheduled',
        ];
    }
}
