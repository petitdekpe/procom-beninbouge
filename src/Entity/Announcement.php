<?php

namespace App\Entity;

use App\Entity\Enum\AnnouncementCategory;
use App\Entity\Enum\AnnouncementStatus;
use App\Repository\AnnouncementRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Annonce ou opportunité payante (page « Annonces & Opportunités »).
 *
 * Parcours : dépôt via le formulaire public (App\Controller\AnnouncementController::submit)
 * → paiement FedaPay → validation par la rédaction en 48 h au plus
 * (App\Controller\Admin\AnnouncementController) → mise en ligne pour
 * durationDays jours à compter de la validation, pour que le temps de
 * relecture ne soit pas décompté de la durée payée.
 *
 * Toujours visible sur la page Annonces une fois en ligne ; en option, une
 * carte sur l'accueil (withHomeCard) et un pop-up sur l'accueil (withPopup).
 * Le prix est calculé côté serveur (App\Service\AnnouncementPricing) et figé
 * dans amount au moment du dépôt.
 *
 * Pas de compte annonceur : trackingToken sert de lien secret de suivi.
 * Volontairement absent de l'API (coordonnées personnelles, paiement).
 */
#[ORM\Entity(repositoryClass: AnnouncementRepository::class)]
#[ORM\Table(options: ['engine' => 'InnoDB'])]
#[ORM\Index(columns: ['status', 'ends_at'], name: 'idx_announcement_status_ends')]#[UniqueEntity(fields: ['slug'], message: 'Ce lien est déjà utilisé par une autre annonce.', ignoreNull: true)]
class Announcement
{
    /** Délai de validation promis à l'annonceur. */
    public const REVIEW_DELAY_HOURS = 48;
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Référence lisible communiquée à l'annonceur (ex. « ANN-7K3Q9D »). */
    #[ORM\Column(length: 12, unique: true)]
    private string $reference;

    /**
     * Lien personnalisé facultatif, saisi par la rédaction : /annonces/{slug}
     * au lieu de /annonces/{reference}. L'adresse par référence reste valable
     * et redirige vers celle-ci (App\Controller\AnnouncementController::show).
     */
    #[ORM\Column(length: 120, nullable: true, unique: true)]
    #[Assert\Length(min: 3, max: 120, minMessage: 'Le lien doit contenir au moins 3 caractères.', maxMessage: 'Le lien ne peut pas dépasser 120 caractères.')]
    #[Assert\Regex(pattern: '/^[a-z0-9]+(?:-[a-z0-9]+)*$/', message: 'Le lien ne peut contenir que des lettres minuscules sans accent, des chiffres et des tirets.')]
    // Segments déjà pris par d'autres pages sous /annonces/.
    #[Assert\Regex(pattern: '/^(?:publier|paiement|suivi)$/', match: false, message: 'Ce lien est réservé par le site, choisissez-en un autre.')]
    private ?string $slug = null;

    /** Jeton secret du lien de suivi /annonces/suivi/{token}. */
    #[ORM\Column(length: 64, unique: true)]
    private string $trackingToken;

    #[ORM\Column(length: 30, enumType: AnnouncementCategory::class)]
    #[Assert\NotNull(message: 'Choisissez une catégorie.')]
    private ?AnnouncementCategory $category = null;

    #[ORM\Column(length: 120)]
    #[Assert\NotBlank(message: 'Le titre est requis.')]
    #[Assert\Length(min: 5, max: 120, minMessage: 'Le titre doit contenir au moins 5 caractères.', maxMessage: 'Le titre ne peut pas dépasser 120 caractères.')]
    private ?string $title = null;

    #[ORM\Column(length: 120)]
    #[Assert\NotBlank(message: "Le nom de l'organisation ou de l'annonceur est requis.")]
    #[Assert\Length(max: 120)]
    private ?string $organization = null;

    #[ORM\Column(type: 'text')]
    #[Assert\NotBlank(message: 'La description est requise.')]
    // Texte brut (dépôt public) ou HTML de l'éditeur riche (admin), toujours
    // nettoyé à l'affichage par le filtre rich_text. La limite haute laisse
    // de la place au balisage ; le formulaire public garde sa limite de 3000.
    #[Assert\Length(min: 30, max: 12000, minMessage: 'La description doit contenir au moins 30 caractères.', maxMessage: 'La description est trop longue.')]
    private ?string $description = null;

    #[ORM\Column(length: 120, nullable: true)]
    #[Assert\Length(max: 120)]
    private ?string $location = null;

    /** Date limite de candidature / de l'événement, affichée à titre indicatif. */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $deadline = null;

    #[ORM\Column(length: 255, nullable: true)]
    #[Assert\Url(message: 'Le lien doit être une adresse web valide.', requireTld: true)]
    #[Assert\Length(max: 255)]
    private ?string $externalUrl = null;

    /** Image téléversée (App\Service\ImageUploader). */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $image = null;

    /** Document joint, PDF ou Word (App\Service\DocumentUploader). */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $document = null;

    // Coordonnées obligatoires pour le dépôt public (contrainte NotBlank
    // ajoutée par AnnouncementSubmissionType), facultatives pour la rédaction.
    #[ORM\Column(length: 100, nullable: true)]
    #[Assert\Length(max: 100)]
    private ?string $contactName = null;

    #[ORM\Column(length: 180, nullable: true)]
    #[Assert\Email(message: "L'adresse e-mail est invalide.")]
    #[Assert\Length(max: 180)]
    private ?string $contactEmail = null;

    #[ORM\Column(length: 20, nullable: true)]
    #[Assert\Regex(pattern: '/^\+?[0-9 ]{8,20}$/', message: 'Le numéro de téléphone est invalide.')]
    private ?string $contactPhone = null;

    /** Afficher les coordonnées du contact sur l'annonce publiée. */
    #[ORM\Column]
    private bool $showContact = true;

    #[ORM\Column]
    #[Assert\Positive]
    private int $durationDays = 3;

    #[ORM\Column]
    private bool $withHomeCard = false;

    #[ORM\Column]
    private bool $withPopup = false;

    /**
     * Priorité d'affichage de la carte d'accueil : passe avant les autres
     * cartes. Réservée à la rédaction, n'a d'effet que si withHomeCard.
     */
    #[ORM\Column(options: ['default' => false])]
    private bool $priorityCard = false;

    /**
     * Priorité d'affichage dans le pop-up : toujours dans le slider et en
     * première position. Réservée à la rédaction, n'a d'effet que si withPopup.
     */
    #[ORM\Column(options: ['default' => false])]
    private bool $priorityPopup = false;

    /** Montant payé (FCFA), figé au dépôt. */
    #[ORM\Column]
    private int $amount = 0;

    #[ORM\Column(length: 3)]
    private string $currency = 'XOF';

    #[ORM\Column(length: 20, enumType: AnnouncementStatus::class)]
    private AnnouncementStatus $status = AnnouncementStatus::PendingPayment;

    /** Identifiant de la transaction FedaPay en cours. */
    #[ORM\Column(length: 64, nullable: true, unique: true)]
    private ?string $transactionReference = null;

    /**
     * Identifiants des transactions FedaPay précédentes, entre virgules
     * (« ,123,124, ») : chaque relance du paiement en ouvre une nouvelle. Si
     * l'annonceur règle finalement l'une des anciennes, le webhook doit
     * encore retrouver son annonce (voir AnnouncementRepository::findOneByTransaction()).
     */
    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $transactionHistory = null;

    /** Date d'envoi de l'e-mail « votre annonce se termine bientôt » (une seule fois). */
    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $expiryNoticeSentAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $paidAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $reviewedAt = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?User $reviewedBy = null;

    #[ORM\Column(type: 'text', nullable: true)]
    private ?string $rejectionReason = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $startsAt = null;

    #[ORM\Column(nullable: true)]
    private ?\DateTimeImmutable $endsAt = null;

    #[ORM\Column]
    private \DateTimeImmutable $createdAt;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->trackingToken = bin2hex(random_bytes(24));
        // Sans 0/O ni 1/I pour pouvoir être dictée sans ambiguïté.
        $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        $code = '';
        for ($i = 0; $i < 6; ++$i) {
            $code .= $alphabet[random_int(0, \strlen($alphabet) - 1)];
        }
        $this->reference = 'ANN-'.$code;
    }

    public function isOnline(?\DateTimeImmutable $now = null): bool
    {
        $now ??= new \DateTimeImmutable();

        return AnnouncementStatus::Approved === $this->status
            && null !== $this->startsAt && $this->startsAt <= $now
            && null !== $this->endsAt && $this->endsAt > $now;
    }

    public function isExpired(?\DateTimeImmutable $now = null): bool
    {
        return AnnouncementStatus::Approved === $this->status
            && null !== $this->endsAt && $this->endsAt <= ($now ?? new \DateTimeImmutable());
    }

    /** Échéance de validation promise (paiement + 48 h). */
    public function getReviewDeadline(): ?\DateTimeImmutable
    {
        return $this->paidAt?->modify(sprintf('+%d hours', self::REVIEW_DELAY_HOURS));
    }

    public function isReviewOverdue(?\DateTimeImmutable $now = null): bool
    {
        return AnnouncementStatus::PendingReview === $this->status
            && null !== $this->getReviewDeadline()
            && $this->getReviewDeadline() < ($now ?? new \DateTimeImmutable());
    }

    public function markPaid(\DateTimeImmutable $at): void
    {
        if (AnnouncementStatus::PendingPayment === $this->status || AnnouncementStatus::PaymentFailed === $this->status) {
            $this->status = AnnouncementStatus::PendingReview;
            $this->paidAt = $at;
        }
    }

    public function markPaymentFailed(): void
    {
        if (AnnouncementStatus::PendingPayment === $this->status) {
            $this->status = AnnouncementStatus::PaymentFailed;
        }
    }

    public function approve(User $reviewer, \DateTimeImmutable $at): void
    {
        $this->status = AnnouncementStatus::Approved;
        $this->reviewedAt = $at;
        $this->reviewedBy = $reviewer;
        $this->rejectionReason = null;
        $this->startsAt = $at;
        $this->endsAt = $at->modify(sprintf('+%d days', $this->durationDays));
        $this->expiryNoticeSentAt = null;
    }

    /**
     * Annonce déposée par la rédaction depuis l'admin : gratuite et en ligne
     * tout de suite, sans passer par le paiement ni la file de validation.
     */
    public function publishByStaff(User $author, \DateTimeImmutable $at): void
    {
        $this->amount = 0;
        $this->approve($author, $at);
    }

    /**
     * Seules les annonces de la rédaction quittent l'attente de paiement
     * sans date de paiement (markPaid() la renseigne toujours).
     */
    public function isPublishedByStaff(): bool
    {
        return null === $this->paidAt
            && !\in_array($this->status, [AnnouncementStatus::PendingPayment, AnnouncementStatus::PaymentFailed], true);
    }

    public function reject(User $reviewer, \DateTimeImmutable $at, string $reason): void
    {
        $this->status = AnnouncementStatus::Rejected;
        $this->reviewedAt = $at;
        $this->reviewedBy = $reviewer;
        $this->rejectionReason = $reason;
        $this->startsAt = null;
        $this->endsAt = null;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getReference(): string
    {
        return $this->reference;
    }

    public function getTrackingToken(): string
    {
        return $this->trackingToken;
    }

    public function getCategory(): ?AnnouncementCategory
    {
        return $this->category;
    }

    public function setCategory(?AnnouncementCategory $category): static
    {
        $this->category = $category;

        return $this;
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

    public function getOrganization(): ?string
    {
        return $this->organization;
    }

    public function setOrganization(?string $organization): static
    {
        $this->organization = $organization;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $this->description = $description;

        return $this;
    }

    public function getLocation(): ?string
    {
        return $this->location;
    }

    public function setLocation(?string $location): static
    {
        $this->location = $location;

        return $this;
    }

    public function getDeadline(): ?\DateTimeImmutable
    {
        return $this->deadline;
    }

    public function setDeadline(?\DateTimeImmutable $deadline): static
    {
        $this->deadline = $deadline;

        return $this;
    }

    public function getExternalUrl(): ?string
    {
        return $this->externalUrl;
    }

    public function setExternalUrl(?string $externalUrl): static
    {
        $this->externalUrl = $externalUrl;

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

    public function getSlug(): ?string
    {
        return $this->slug;
    }

    public function setSlug(?string $slug): static
    {
        $this->slug = '' === $slug ? null : $slug;

        return $this;
    }

    /** Segment de l'adresse publique : le lien personnalisé s'il existe, sinon la référence. */
    public function getPublicKey(): string
    {
        return $this->slug ?? $this->reference;
    }

    public function getDocument(): ?string
    {
        return $this->document;
    }

    public function setDocument(?string $document): static
    {
        $this->document = $document;

        return $this;
    }

    /** Extension du document joint en majuscules (PDF, DOCX…), pour le bouton de téléchargement. */
    public function getDocumentType(): ?string
    {
        $extension = null === $this->document ? '' : strtoupper(pathinfo($this->document, \PATHINFO_EXTENSION));

        return '' === $extension ? null : $extension;
    }

    public function hasContactDetails(): bool
    {
        return null !== $this->contactName || null !== $this->contactEmail || null !== $this->contactPhone;
    }

    public function getContactName(): ?string
    {
        return $this->contactName;
    }

    public function setContactName(?string $contactName): static
    {
        $this->contactName = $contactName;

        return $this;
    }

    public function getContactEmail(): ?string
    {
        return $this->contactEmail;
    }

    public function setContactEmail(?string $contactEmail): static
    {
        $this->contactEmail = $contactEmail;

        return $this;
    }

    public function getContactPhone(): ?string
    {
        return $this->contactPhone;
    }

    public function setContactPhone(?string $contactPhone): static
    {
        $this->contactPhone = $contactPhone;

        return $this;
    }

    public function isShowContact(): bool
    {
        return $this->showContact;
    }

    public function setShowContact(bool $showContact): static
    {
        $this->showContact = $showContact;

        return $this;
    }

    public function getDurationDays(): int
    {
        return $this->durationDays;
    }

    /**
     * Sur une annonce déjà publiée (modification dans l'admin), la fin de
     * diffusion suit la nouvelle durée, toujours comptée depuis la mise en
     * ligne : allonger une annonce expirée la remet en ligne.
     */
    public function setDurationDays(int $durationDays): static
    {
        $this->durationDays = $durationDays;
        if (null !== $this->startsAt) {
            $newEnd = $this->startsAt->modify(sprintf('+%d days', $durationDays));
            // Une fin de diffusion repoussée mérite un nouveau rappel d'expiration.
            if ($newEnd != $this->endsAt) {
                $this->expiryNoticeSentAt = null;
            }
            $this->endsAt = $newEnd;
        }

        return $this;
    }

    public function isWithHomeCard(): bool
    {
        return $this->withHomeCard;
    }

    public function setWithHomeCard(bool $withHomeCard): static
    {
        $this->withHomeCard = $withHomeCard;

        return $this;
    }

    public function isWithPopup(): bool
    {
        return $this->withPopup;
    }

    public function setWithPopup(bool $withPopup): static
    {
        $this->withPopup = $withPopup;

        return $this;
    }

    public function isPriorityCard(): bool
    {
        return $this->priorityCard;
    }

    public function setPriorityCard(bool $priorityCard): static
    {
        $this->priorityCard = $priorityCard;

        return $this;
    }

    public function isPriorityPopup(): bool
    {
        return $this->priorityPopup;
    }

    public function setPriorityPopup(bool $priorityPopup): static
    {
        $this->priorityPopup = $priorityPopup;

        return $this;
    }

    #[Assert\Callback]
    public function validatePriorities(ExecutionContextInterface $context): void
    {
        if ($this->priorityCard && !$this->withHomeCard) {
            $context->buildViolation('Cochez d\'abord « Carte sur la page d\'accueil » : la priorité ne s\'applique qu\'à une annonce affichée en carte.')
                ->atPath('priorityCard')->addViolation();
        }
        if ($this->priorityPopup && !$this->withPopup) {
            $context->buildViolation('Cochez d\'abord « Pop-up sur la page d\'accueil » : la priorité ne s\'applique qu\'à une annonce affichée en pop-up.')
                ->atPath('priorityPopup')->addViolation();
        }
    }

    public function getAmount(): int
    {
        return $this->amount;
    }

    public function setAmount(int $amount): static
    {
        $this->amount = $amount;

        return $this;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function getStatus(): AnnouncementStatus
    {
        return $this->status;
    }

    public function getTransactionReference(): ?string
    {
        return $this->transactionReference;
    }

    /**
     * Remplacer une transaction n'efface pas la précédente : elle passe dans
     * l'historique, pour que son paiement tardif soit encore reconnu.
     */
    public function setTransactionReference(?string $transactionReference): static
    {
        if (null !== $this->transactionReference && $this->transactionReference !== $transactionReference) {
            $history = $this->transactionHistory ?? ',';
            if (!str_contains($history, ','.$this->transactionReference.',')) {
                $this->transactionHistory = $history.$this->transactionReference.',';
            }
        }
        $this->transactionReference = $transactionReference;

        return $this;
    }

    /** Vrai si $transactionId est la transaction en cours ou l'une des précédentes. */
    public function hasTransaction(string $transactionId): bool
    {
        return $this->transactionReference === $transactionId
            || str_contains($this->transactionHistory ?? '', ','.$transactionId.',');
    }

    /**
     * Identifiants des transactions FedaPay précédentes, de la plus ancienne à la plus récente.
     *
     * @return list<string>
     */
    public function getPreviousTransactions(): array
    {
        return array_values(array_filter(explode(',', $this->transactionHistory ?? '')));
    }

    public function getExpiryNoticeSentAt(): ?\DateTimeImmutable
    {
        return $this->expiryNoticeSentAt;
    }

    public function markExpiryNoticeSent(\DateTimeImmutable $at): void
    {
        $this->expiryNoticeSentAt = $at;
    }

    public function getPaidAt(): ?\DateTimeImmutable
    {
        return $this->paidAt;
    }

    public function getReviewedAt(): ?\DateTimeImmutable
    {
        return $this->reviewedAt;
    }

    public function getReviewedBy(): ?User
    {
        return $this->reviewedBy;
    }

    public function getRejectionReason(): ?string
    {
        return $this->rejectionReason;
    }

    public function getStartsAt(): ?\DateTimeImmutable
    {
        return $this->startsAt;
    }

    public function getEndsAt(): ?\DateTimeImmutable
    {
        return $this->endsAt;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}
