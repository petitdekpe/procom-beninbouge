<?php

namespace App\Entity;

use App\Repository\OnePageViewRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Un affichage d'une one-page publiée, envoyé par le script que
 * App\Service\OnePageRenderer ajoute à la page (templates/onepage/_tracker.html.twig).
 */
#[ORM\Entity(repositoryClass: OnePageViewRepository::class)]
#[ORM\Table(name: 'one_page_view', options: ['engine' => 'InnoDB'])]
#[ORM\Index(name: 'idx_one_page_view_page', columns: ['one_page_id', 'created_at'])]
class OnePageView
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private OnePage $onePage;

    /** « direct », « internal », un réseau (« facebook »…), un nom de domaine, ou l'utm_source du lien. */
    #[ORM\Column(length: 100)]
    private string $source;

    /** Cookie anonyme de assets/visitor.js ; null si les cookies sont bloqués. */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $visitorId;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct(OnePage $onePage, string $source, ?string $visitorId)
    {
        $this->onePage = $onePage;
        $this->source = $source;
        $this->visitorId = $visitorId;
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getOnePage(): OnePage
    {
        return $this->onePage;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getVisitorId(): ?string
    {
        return $this->visitorId;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
