<?php

namespace App\Controller;

use App\Billing\TariffCatalog;
use App\Contact\CountryCallingCodes;
use App\Contact\SpamDetector;
use App\Entity\BillingRequest;
use App\Entity\Enum\ContactStatus;
use App\Repository\BillingRequestRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Page « Facturation » : le parcours vers lequel sont renvoyés les clients
 * qui nous écrivent sur WhatsApp, avant l'appel de l'équipe.
 *
 *  1. le client choisit : création et couverture, ou simple diffusion ;
 *     puis il coche les prestations qui l'intéressent ;
 *  2. pour chacune, il voit le tarif pratiqué et choisit : « ce tarif me
 *     convient » ou « je propose mon prix » ;
 *  3. il laisse ses coordonnées, et l'équipe l'appelle en connaissant déjà
 *     son besoin et son budget.
 *
 * La demande est enregistrée (App\Entity\BillingRequest) et se lit dans
 * l'admin (App\Controller\Admin\BillingRequestController). Les tarifs
 * viennent de App\Billing\TariffCatalog : on ne fait jamais confiance à un
 * prix envoyé par le navigateur, seule la clé de la prestation compte.
 *
 * Page de travail commerciale : ni indexée (noindex), ni dans le sitemap, ni
 * dans les menus. On la partage par lien. Formulaire HTML simple, protégé
 * par un jeton CSRF et un champ piège « website », comme « Nous joindre ».
 */
final class BillingController extends AbstractController
{
    /** Au-delà, la saisie est une faute de frappe : 100 millions de FCFA. */
    private const MAX_OFFER = 100_000_000;

    /** Réseaux sur lesquels une diffusion est faite. */
    private const NETWORKS = ['Facebook', 'Instagram', 'Chaîne WhatsApp', 'TikTok', 'X (Twitter)', 'LinkedIn', 'YouTube'];

    public function __construct(
        private TariffCatalog $catalog,
        private EntityManagerInterface $entityManager,
        private ValidatorInterface $validator,
        private BillingRequestRepository $billingRequestRepository,
        private SpamDetector $spamDetector,
    ) {
    }

    #[Route('/facturation', name: 'app_billing', methods: ['GET'])]
    public function index(): Response
    {
        return $this->renderPage();
    }

    #[Route('/facturation', name: 'app_billing_submit', methods: ['POST'])]
    public function submit(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('billing', (string) $request->request->get('_token'))) {
            $this->addFlash('billing_error', 'Votre session a expiré. Merci de renvoyer le formulaire.');

            return $this->redirectToRoute('app_billing');
        }

        // Champ piège rempli : on fait comme si tout s'était bien passé.
        if ('' !== (string) $request->request->get('website')) {
            $this->addFlash('billing_success', ['name' => '', 'lines' => [], 'hasOffer' => false]);

            return $this->redirectToRoute('app_billing');
        }

        $errors = [];
        [$items, $choices] = $this->readChoices($request, $errors);

        $countryCode = (string) $request->request->get('countryCode', CountryCallingCodes::DEFAULT);
        $digits = preg_replace('/\D+/', '', (string) $request->request->get('phone')) ?? '';
        $email = trim((string) $request->request->get('email'));
        $organization = trim((string) $request->request->get('organization'));
        $message = trim((string) $request->request->get('message'));

        $billing = (new BillingRequest())
            ->setFullName(trim((string) $request->request->get('fullName')))
            ->setPhone(CountryCallingCodes::isValid($countryCode) && '' !== $digits ? $countryCode.$digits : $digits)
            ->setEmail('' !== $email ? $email : null)
            ->setOrganization('' !== $organization ? $organization : null)
            ->setMessage('' !== $message ? $message : null)
            ->setItems($items);

        foreach ($this->validator->validate($billing) as $violation) {
            $errors[$violation->getPropertyPath()] ??= $violation->getMessage();
        }
        if (!CountryCallingCodes::isValid($countryCode)) {
            $errors['phone'] ??= "L'indicatif pays est invalide.";
        }

        if ([] !== $errors) {
            $path = (string) $request->request->get('path');

            return $this->renderPage($errors, [
                'path' => \in_array($path, [TariffCatalog::GROUP_SERVICE, TariffCatalog::GROUP_BROADCAST], true) ? $path : '',
                'choices' => $choices,
                'fullName' => $billing->getFullName(),
                'countryCode' => $countryCode,
                'phone' => $digits,
                'email' => $email,
                'organization' => $organization,
                'message' => $message,
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        // Une demande jugée spam est enregistrée quand même (onglet « Spam » de
        // l'admin) et le visiteur ne voit aucune différence.
        $analysis = $this->spamDetector->analyse(
            (string) $billing->getFullName(),
            (string) $billing->getPhone(),
            $billing->getEmail(),
            trim((string) $billing->getOrganization().' '.(string) $billing->getMessage()),
            $this->billingRequestRepository->hasVeryRecentFromPhone((string) $billing->getPhone()),
        );
        $billing->setSpamAnalysis($analysis['score'], $analysis['reasons']);
        if ($this->spamDetector->isSpam($analysis['score'])) {
            $billing->setStatus(ContactStatus::Spam);
        }

        $this->entityManager->persist($billing);
        $this->entityManager->flush();

        $this->addFlash('billing_success', [
            'name' => $billing->getFullName(),
            'lines' => $items,
            'hasOffer' => $billing->hasOffer(),
        ]);

        return $this->redirectToRoute('app_billing');
    }

    /**
     * Lit les prestations cochées et le choix de prix de chacune.
     *
     * @param array<string, string> $errors rempli par référence (clé : « services » ou « item_<clé> »)
     *
     * @return array{0: list<array<string, mixed>>, 1: array<string, array{mode: string, offer: string}>}
     *                                                                                                       les lignes à enregistrer, puis la saisie brute pour réafficher le formulaire
     */
    private function readChoices(Request $request, array &$errors): array
    {
        $selected = $request->request->all('services');
        $modes = $request->request->all('mode');
        $offers = $request->request->all('offer');

        $items = [];
        $choices = [];
        foreach (array_unique(array_filter($selected, 'is_string')) as $key) {
            $tariff = $this->catalog->find($key);
            if (null === $tariff) {
                continue;
            }

            $mode = 'offer' === ($modes[$key] ?? null) ? 'offer' : 'list';
            $rawOffer = \is_string($offers[$key] ?? null) ? $offers[$key] : '';
            $offerDigits = substr(preg_replace('/\D+/', '', $rawOffer) ?? '', 0, 12);
            $choices[$key] = ['mode' => $mode, 'offer' => $rawOffer];

            $offer = null;
            $onQuote = null === $tariff['price'];
            // Sur devis : il n'y a pas de tarif à accepter, le budget est facultatif.
            // Sinon, « je propose mon prix » exige un montant valide.
            if ($onQuote ? '' !== $offerDigits : 'offer' === $mode) {
                $amount = (int) $offerDigits;
                if ($amount <= 0 || $amount > self::MAX_OFFER) {
                    $errors['item_'.$key] = 'Indiquez un montant valide en FCFA.';
                } else {
                    $offer = $amount;
                }
            }

            $items[] = [
                'key' => $key,
                'title' => $tariff['title'],
                'listPrice' => $tariff['price'],
                'basis' => $tariff['basis'],
                'from' => $tariff['from'],
                'offer' => $offer,
            ];
        }

        if ([] === $items) {
            $errors['services'] = 'Choisissez au moins une prestation.';
        }

        return [$items, $choices];
    }

    /**
     * @param array<string, string> $errors
     * @param array<string, mixed>  $old
     */
    private function renderPage(array $errors = [], array $old = [], int $status = Response::HTTP_OK): Response
    {
        return $this->render('billing/index.html.twig', [
            'services' => $this->catalog->group(TariffCatalog::GROUP_SERVICE),
            'broadcasts' => $this->catalog->group(TariffCatalog::GROUP_BROADCAST),
            'networks' => self::NETWORKS,
            'errors' => $errors,
            'old' => $old,
        ], new Response(status: $status));
    }
}
