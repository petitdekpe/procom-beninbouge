<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Page « Facturation » : la grille tarifaire vers laquelle sont renvoyés les
 * clients qui nous écrivent sur WhatsApp, avant l'appel de l'équipe.
 *
 * Page de travail commerciale, pas une page éditoriale : elle n'est ni
 * indexée (noindex), ni dans le sitemap, ni dans les menus. On la partage
 * par lien.
 *
 * Les tarifs sont saisis ici, avec leur base (HT ou TTC) telle que
 * communiquée aux clients ; l'autre montant est calculé avec la TVA de 18 %.
 * Un tarif à null s'affiche « Sur devis ».
 */
final class BillingController extends AbstractController
{
    private const VAT_RATE = 0.18;

    /**
     * Prestations créées par l'équipe.
     * Clés : title, details (optionnel), price (int|null), basis (TTC|HT),
     * from (« à partir de »), extra (optionnel, ligne complémentaire).
     *
     * @var list<array<string, mixed>>
     */
    private const SERVICES = [
        ['title' => 'Set de storytime Facebook et Instagram', 'price' => 165200, 'basis' => 'TTC', 'from' => false],
        ['title' => 'Couverture photos mobiles', 'details' => '10 photos minimum', 'price' => 118000, 'basis' => 'TTC', 'from' => true],
        ['title' => 'Couverture photos professionnelles', 'details' => '10 photos minimum', 'price' => 236000, 'basis' => 'TTC', 'from' => true],
        ['title' => 'Production et diffusion de vidéo format mobile sur événement', 'price' => 413000, 'basis' => 'TTC', 'from' => true],
        [
            'title' => 'SRTB : diffusion simultanée',
            'details' => 'Sur le réseau média Carrefour des Affaires (SRTB, Bénin TV) et sur les réseaux sociaux de Bénin Bouge.',
            'price' => 590000, 'basis' => 'TTC', 'from' => true,
            'extra' => ['label' => 'Rediffusion possible', 'price' => 177000, 'basis' => 'HT', 'from' => true],
        ],
        ['title' => 'Production et réalisation de film documentaire', 'price' => null, 'basis' => 'TTC', 'from' => false],
        ['title' => 'Production et diffusion d\'une carte visuelle informative', 'price' => 141600, 'basis' => 'TTC', 'from' => true],
        ['title' => 'Production et diffusion d\'un visuel', 'price' => 177000, 'basis' => 'HT', 'from' => true],
    ];

    /**
     * Diffusion d'un contenu fourni par le client (une seule diffusion).
     *
     * @var list<array<string, mixed>>
     */
    private const BROADCASTS = [
        ['title' => 'Diffusion de visuels', 'details' => '2 visuels maximum, sur tous nos canaux', 'price' => 141600, 'basis' => 'TTC', 'from' => true],
        ['title' => 'Diffusion d\'une vidéo', 'details' => 'Sur tous nos canaux', 'price' => 177000, 'basis' => 'TTC', 'from' => true],
        ['title' => 'Diffusion de photos', 'details' => 'De 20 à 30 photos, sur tous nos canaux', 'price' => 141600, 'basis' => 'TTC', 'from' => true],
    ];

    /** Réseaux sur lesquels une diffusion est faite. */
    private const NETWORKS = ['Facebook', 'Instagram', 'Chaîne WhatsApp', 'TikTok', 'X (Twitter)', 'LinkedIn', 'YouTube'];

    #[Route('/facturation', name: 'app_billing', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('billing/index.html.twig', [
            'services' => array_map($this->withCounterpart(...), self::SERVICES),
            'broadcasts' => array_map($this->withCounterpart(...), self::BROADCASTS),
            'networks' => self::NETWORKS,
        ]);
    }

    /**
     * Ajoute à une ligne le montant dans l'autre base (HT ↔ TTC), arrondi au franc.
     *
     * @param array<string, mixed> $item
     *
     * @return array<string, mixed>
     */
    private function withCounterpart(array $item): array
    {
        if (isset($item['extra'])) {
            $item['extra'] = $this->withCounterpart($item['extra']);
        }

        if (null === $item['price']) {
            $item['otherPrice'] = null;
            $item['otherBasis'] = null;

            return $item;
        }

        $isTtc = 'TTC' === $item['basis'];
        $item['otherBasis'] = $isTtc ? 'HT' : 'TTC';
        $item['otherPrice'] = (int) round($isTtc ? $item['price'] / (1 + self::VAT_RATE) : $item['price'] * (1 + self::VAT_RATE));

        return $item;
    }
}
