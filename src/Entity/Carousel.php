<?php

namespace App\Entity;

use App\Entity\Enum\ArticleStatus;
use App\Entity\Enum\CarouselFormat;
use App\Repository\CarouselRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Un « Carrousel » : une série d'images à faire défiler, comme un post à
 * images multiples sur Instagram, accompagnée d'une légende. Contenu à part
 * entière, sur le modèle de Recap : sa propre table, son espace d'admin
 * (/admin/carrousels) et sa page publique (/carrousel/{slug}). Il alimente
 * la section « Carrousels » de l'accueil. Pas de workflow éditorial :
 * brouillon ou publié.
 */
#[ORM\Entity(repositoryClass: CarouselRepository::class)]
#[ORM\Table(options: ['engine' => 'InnoDB'])]
#[ORM\HasLifecycleCallbacks]
class Carousel
{
    /** Nombre d'images maximal, comme sur Instagram. */
    public const MAX_SLIDES = 20;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    private ?string $title = null;

    #[ORM\Column(length: 280, unique: true)]
    #[Assert\Length(max: 280)]
    private ?string $slug = null;

    /** Légende (HTML produit par l'éditeur de texte), facultative. */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $content = null;

    #[ORM\Column(length: 20, enumType: CarouselFormat::class, options: ['default' => 'portrait'])]
    private CarouselFormat $format = CarouselFormat::Portrait;

    /**
     * @var Collection<int, CarouselSlide>
     */
    #[ORM\OneToMany(targetEntity: CarouselSlide::class, mappedBy: 'carousel', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['sortOrder' => 'ASC', 'id' => 'ASC'])]
    private Collection $slides;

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
    private ?\DateTimeImmutable $createdAt = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $updatedAt = null;

    #[ORM\ManyToOne(targetEntity: Category::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Category $category = null;

    #[ORM\ManyToOne(targetEntity: Author::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Author $author = null;

    public function __construct()
    {
        $this->slides = new ArrayCollection();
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

    public function setTitle(string $title): static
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

    public function getContent(): ?string
    {
        return $this->content;
    }

    public function setContent(?string $content): static
    {
        $this->content = $content;

        return $this;
    }

    public function getFormat(): CarouselFormat
    {
        return $this->format;
    }

    public function setFormat(CarouselFormat $format): static
    {
        $this->format = $format;

        return $this;
    }

    /**
     * @return Collection<int, CarouselSlide>
     */
    public function getSlides(): Collection
    {
        return $this->slides;
    }

    public function addSlide(CarouselSlide $slide): static
    {
        if (!$this->slides->contains($slide)) {
            $this->slides->add($slide);
            $slide->setCarousel($this);
        }

        return $this;
    }

    public function removeSlide(CarouselSlide $slide): static
    {
        $this->slides->removeElement($slide);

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

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUpdatedAt(): ?\DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function getCategory(): ?Category
    {
        return $this->category;
    }

    public function setCategory(?Category $category): static
    {
        $this->category = $category;

        return $this;
    }

    public function getAuthor(): ?Author
    {
        return $this->author;
    }

    public function setAuthor(?Author $author): static
    {
        $this->author = $author;

        return $this;
    }

    /**
     * Visuel de la carte : la première image du carrousel.
     */
    public function getThumbnail(): ?string
    {
        $first = $this->slides->first();

        return false === $first ? null : $first->getImage();
    }

    /**
     * URLs des images, dans l'ordre d'affichage.
     *
     * @return list<string>
     */
    public function getImageUrls(): array
    {
        return array_values(array_map(
            static fn (CarouselSlide $slide): string => (string) $slide->getImage(),
            $this->slides->toArray(),
        ));
    }

    /**
     * schema.org "ImageGallery" structured data, ready to be embedded as JSON-LD.
     *
     * @return array<string, mixed>
     */
    public function getStructuredData(): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'ImageGallery',
            'name' => $this->title,
            'description' => $this->metaDescription ?: $this->title,
            'datePublished' => $this->publishedAt?->format(\DateTimeInterface::ATOM),
            'image' => $this->getImageUrls(),
        ];
    }
}
