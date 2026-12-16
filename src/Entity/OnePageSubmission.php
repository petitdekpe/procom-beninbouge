<?php

namespace App\Entity;

use App\Contact\SpamDetector;
use App\Entity\Enum\ContactStatus;
use App\Repository\OnePageSubmissionRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Une réponse au formulaire d'une one-page (App\Controller\OnePageFormController).
 * Consultable uniquement dans l'admin (App\Controller\Admin\FormResponseController),
 * absente de l'API : les réponses contiennent des données personnelles.
 */
#[ORM\Entity(repositoryClass: OnePageSubmissionRepository::class)]
#[ORM\Table(name: 'one_page_submission', options: ['engine' => 'InnoDB'])]
class OnePageSubmission
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private OnePage $onePage;

    /** @var array<string, string> nom du champ => réponse ; un champ laissé vide est absent */
    #[ORM\Column(type: 'json')]
    private array $answers;

    #[ORM\Column(length: 20, enumType: ContactStatus::class, options: ['default' => 'new'])]
    private ContactStatus $status = ContactStatus::New;

    /** Score de spam de 0 à 100 (App\Contact\SpamDetector). */
    #[ORM\Column(options: ['default' => 0])]
    private int $spamScore = 0;

    /** @var list<string>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $spamReasons = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    /** @param array<string, string> $answers */
    public function __construct(OnePage $onePage, array $answers)
    {
        $this->onePage = $onePage;
        $this->answers = $answers;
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

    /** @return array<string, string> */
    public function getAnswers(): array
    {
        return $this->answers;
    }

    public function getStatus(): ContactStatus
    {
        return $this->status;
    }

    public function setStatus(ContactStatus $status): static
    {
        $this->status = $status;

        return $this;
    }

    public function isSpam(): bool
    {
        return ContactStatus::Spam === $this->status;
    }

    /** Réponse gardée parmi les autres, mais au score douteux. */
    public function isSuspect(): bool
    {
        return !$this->isSpam() && $this->spamScore >= SpamDetector::SUSPECT_THRESHOLD;
    }

    public function getSpamScore(): int
    {
        return $this->spamScore;
    }

    /** @return list<string> */
    public function getSpamReasons(): array
    {
        return $this->spamReasons ?? [];
    }

    /** @param list<string> $reasons */
    public function setSpamAnalysis(int $score, array $reasons): static
    {
        $this->spamScore = $score;
        $this->spamReasons = [] === $reasons ? null : $reasons;

        return $this;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
