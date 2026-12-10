<?php

namespace App\Entity;

use App\Billing\TariffCatalog;
use App\Contact\SpamDetector;
use App\Entity\Enum\ContactStatus;
use App\Repository\BillingRequestRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Demande envoyée depuis la page « Facturation »
 * (App\Controller\BillingController) : les prestations choisies par le
 * client, le tarif pratiqué pour chacune et, s'il en a proposé un, son prix.
 * Consultable uniquement dans l'admin
 * (App\Controller\Admin\BillingRequestController), les coordonnées étant des
 * données personnelles.
 *
 * Chaque ligne de $items est une photographie du catalogue au moment de la
 * demande (titre, tarif, base), pour que changer la grille plus tard ne
 * réécrive pas l'historique.
 */
#[ORM\Entity(repositoryClass: BillingRequestRepository::class)]
#[ORM\Table(options: ['engine' => 'InnoDB'])]
class BillingRequest
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 100)]
    #[Assert\NotBlank(message: 'Le nom complet est requis.')]
    #[Assert\Length(min: 2, max: 100, minMessage: 'Le nom complet doit contenir au moins 2 caractères.', maxMessage: 'Le nom complet ne peut pas dépasser 100 caractères.')]
    private ?string $fullName = null;

    /** Numéro complet, indicatif compris (ex. « +22901XXXXXXXX »). */
    #[ORM\Column(length: 20)]
    #[Assert\NotBlank(message: 'Le numéro de téléphone est requis.')]
    #[Assert\Regex(pattern: '/^\+\d{1,4}\d{8,15}$/', message: 'Le numéro de téléphone doit contenir entre 8 et 15 chiffres.')]
    private ?string $phone = null;

    #[ORM\Column(length: 180, nullable: true)]
    #[Assert\Email(message: "L'adresse e-mail est invalide.")]
    #[Assert\Length(max: 180)]
    private ?string $email = null;

    #[ORM\Column(length: 150, nullable: true)]
    #[Assert\Length(max: 150, maxMessage: "Le nom de l'organisation ne peut pas dépasser 150 caractères.")]
    private ?string $organization = null;

    /** Précisions du client sur son projet (date, lieu, objectif…). */
    #[ORM\Column(type: 'text', nullable: true)]
    #[Assert\Length(max: 1000, maxMessage: 'Le message ne peut pas dépasser 1000 caractères.')]
    private ?string $message = null;

    /**
     * @var list<array{key: string, title: string, listPrice: int|null, basis: string, from: bool, offer: int|null}>
     */
    #[ORM\Column(type: 'json')]
    private array $items = [];

    /** Total des tarifs pratiqués, en FCFA TTC (les prestations sur devis ne comptent pas). */
    #[ORM\Column(options: ['default' => 0])]
    private int $listTotalTtc = 0;

    /**
     * Total si les propositions du client étaient acceptées, en FCFA TTC :
     * son prix quand il en a proposé un, le tarif pratiqué sinon (prestations
     * sur devis exclues, comme pour le total pratiqué).
     */
    #[ORM\Column(options: ['default' => 0])]
    private int $offerTotalTtc = 0;

    /** Le client a-t-il proposé au moins un prix (à négocier) ? */
    #[ORM\Column(options: ['default' => false])]
    private bool $hasOffer = false;

    #[ORM\Column]
    private bool $isRead = false;

    /** Qualification de la demande ; « spam » est posé automatiquement à la réception. */
    #[ORM\Column(length: 20, enumType: ContactStatus::class, options: ['default' => 'new'])]
    private ContactStatus $status = ContactStatus::New;

    #[ORM\Column(options: ['default' => 0])]
    private int $spamScore = 0;

    /** @var list<string>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $spamReasons = null;

    #[ORM\Column]
    private ?\DateTimeImmutable $createdAt = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getFullName(): ?string
    {
        return $this->fullName;
    }

    public function setFullName(?string $fullName): static
    {
        $this->fullName = $fullName;

        return $this;
    }

    public function getPhone(): ?string
    {
        return $this->phone;
    }

    public function setPhone(?string $phone): static
    {
        $this->phone = $phone;

        return $this;
    }

    /** Numéro pour un lien wa.me : chiffres seuls, sans le « + ». */
    public function getWhatsappNumber(): string
    {
        return ltrim((string) $this->phone, '+');
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(?string $email): static
    {
        $this->email = $email;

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

    public function getMessage(): ?string
    {
        return $this->message;
    }

    public function setMessage(?string $message): static
    {
        $this->message = $message;

        return $this;
    }

    /**
     * @return list<array{key: string, title: string, listPrice: int|null, basis: string, from: bool, offer: int|null}>
     */
    public function getItems(): array
    {
        return $this->items;
    }

    /**
     * Fixe les lignes et recalcule les totaux et l'indicateur de proposition.
     *
     * @param list<array{key: string, title: string, listPrice: int|null, basis: string, from: bool, offer: int|null}> $items
     */
    public function setItems(array $items): static
    {
        $this->items = $items;
        $this->listTotalTtc = 0;
        $this->offerTotalTtc = 0;
        $this->hasOffer = false;

        foreach ($items as $item) {
            $this->hasOffer = $this->hasOffer || null !== $item['offer'];
            // Une prestation sur devis n'a pas de tarif : son budget éventuel se lit
            // sur sa ligne, mais n'entre dans aucun total, pour que les deux restent comparables.
            if (null === $item['listPrice']) {
                continue;
            }
            $this->listTotalTtc += self::ttc($item['listPrice'], $item['basis']);
            $this->offerTotalTtc += self::ttc($item['offer'] ?? $item['listPrice'], $item['basis']);
        }

        return $this;
    }

    public function getListTotalTtc(): int
    {
        return $this->listTotalTtc;
    }

    public function getOfferTotalTtc(): int
    {
        return $this->offerTotalTtc;
    }

    public function hasOffer(): bool
    {
        return $this->hasOffer;
    }

    /** Écart de la proposition par rapport au tarif pratiqué, en % (négatif : le client demande une baisse). */
    public function getOfferGapPercent(): ?int
    {
        if (!$this->hasOffer || $this->listTotalTtc <= 0) {
            return null;
        }

        return (int) round(($this->offerTotalTtc - $this->listTotalTtc) / $this->listTotalTtc * 100);
    }

    public function isRead(): bool
    {
        return $this->isRead;
    }

    public function setIsRead(bool $isRead): static
    {
        $this->isRead = $isRead;

        return $this;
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

    public function getSpamScore(): int
    {
        return $this->spamScore;
    }

    /** @return list<string> */
    public function getSpamReasons(): array
    {
        return $this->spamReasons ?? [];
    }

    public function isSuspect(): bool
    {
        return !$this->isSpam() && $this->spamScore >= SpamDetector::SUSPECT_THRESHOLD;
    }

    /**
     * @param list<string> $reasons
     */
    public function setSpamAnalysis(int $score, array $reasons): static
    {
        $this->spamScore = $score;
        $this->spamReasons = [] === $reasons ? null : $reasons;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeImmutable
    {
        return $this->createdAt;
    }

    private static function ttc(int $amount, string $basis): int
    {
        return TariffCatalog::toTtc($amount, $basis);
    }
}
