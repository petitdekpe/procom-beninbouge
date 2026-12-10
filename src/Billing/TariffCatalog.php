<?php

namespace App\Billing;

/**
 * Grille tarifaire de Bénin Bouge : source unique des prestations proposées
 * sur la page « Facturation » (App\Controller\BillingController) et revérifiée
 * à la réception d'une demande. Le navigateur n'envoie jamais un prix de
 * catalogue : il envoie la clé de la prestation, et le tarif pratiqué est
 * relu ici.
 *
 * Chaque tarif garde la base (HT ou TTC) telle que communiquée aux clients ;
 * l'autre montant se calcule avec la TVA de 18 %. Un prix à null est un
 * tarif « sur devis ».
 *
 * Champs d'une prestation : key, short (libellé court des cartes carrées),
 * more (texte « En savoir plus » de son écran), icon (voir templates/billing/_icon.html.twig), group (service|broadcast),
 * title, details (optionnel), price (int|null), basis (TTC|HT), from (« à
 * partir de »), extra (optionnel : rediffusion).
 */
final class TariffCatalog
{
    public const GROUP_SERVICE = 'service';
    public const GROUP_BROADCAST = 'broadcast';

    public const VAT_RATE = 0.18;

    /** @var list<array<string, mixed>> */
    private const ITEMS = [
        ['key' => 'storytime', 'short' => 'Storytime Facebook et Instagram', 'icon' => 'phone', 'more' => 'Une série de stories publiées sur nos comptes Facebook et Instagram pour raconter votre projet ou votre événement de l\'intérieur, au fil de la journée. Format court et vertical, pensé pour être vu sur téléphone. Le contenu exact du set se précise avec vous lors de l\'appel.', 'group' => self::GROUP_SERVICE, 'title' => 'Set de storytime Facebook et Instagram', 'price' => 165200, 'basis' => 'TTC', 'from' => false],
        ['key' => 'photos-mobiles', 'short' => 'Photos mobiles', 'icon' => 'camera', 'more' => 'Un membre de l\'équipe réalise au moins 10 photos de votre événement au smartphone. C\'est la formule la plus rapide et la plus spontanée. Le tarif évolue selon le nombre de photos et l\'envergure de l\'événement.', 'group' => self::GROUP_SERVICE, 'title' => 'Couverture photos mobiles', 'details' => '10 photos minimum', 'price' => 118000, 'basis' => 'TTC', 'from' => true],
        ['key' => 'photos-pro', 'short' => 'Photos professionnelles', 'icon' => 'camera', 'more' => 'Un photographe couvre votre événement avec du matériel professionnel : au moins 10 photos, avec un rendu plus soigné que la couverture mobile. À privilégier pour une communication institutionnelle ou des images que vous garderez longtemps. Le tarif évolue selon le nombre de photos et l\'envergure de l\'événement.', 'group' => self::GROUP_SERVICE, 'title' => 'Couverture photos professionnelles', 'details' => '10 photos minimum', 'price' => 236000, 'basis' => 'TTC', 'from' => true],
        ['key' => 'video-evenement', 'short' => 'Vidéo sur événement', 'icon' => 'video', 'more' => 'Nous filmons votre événement et en tirons une vidéo au format vertical, adaptée aux téléphones, que nous diffusons ensuite sur nos canaux. Le tarif dépend de l\'envergure de l\'événement et du travail de tournage et de montage.', 'group' => self::GROUP_SERVICE, 'title' => 'Production et diffusion de vidéo format mobile sur événement', 'price' => 413000, 'basis' => 'TTC', 'from' => true],
        [
            'key' => 'srtb',
            'short' => 'Diffusion SRTB',
            'icon' => 'tv',
            'more' => 'Votre contenu passe à la fois à la télévision, sur le réseau média Carrefour des Affaires (SRTB, Bénin TV), et sur les réseaux sociaux de Bénin Bouge. C\'est la formule pour toucher en même temps le public télé et le public en ligne. Une rediffusion est possible à partir de 177 000 FCFA HT.',
            'group' => self::GROUP_SERVICE,
            'title' => 'SRTB : diffusion simultanée',
            'details' => 'Sur le réseau média Carrefour des Affaires (SRTB, Bénin TV) et sur les réseaux sociaux de Bénin Bouge.',
            'price' => 590000, 'basis' => 'TTC', 'from' => true,
            'extra' => ['label' => 'Rediffusion possible', 'price' => 177000, 'basis' => 'HT', 'from' => true],
        ],
        ['key' => 'documentaire', 'short' => 'Film documentaire', 'icon' => 'film', 'more' => 'Un film documentaire construit autour de votre projet : écriture, tournage et réalisation. Chaque documentaire est différent (durée, lieux, jours de tournage), c\'est pourquoi le tarif est établi sur devis. Si vous avez un budget en tête, indiquez-le : il nous aide à vous proposer une formule réaliste.', 'group' => self::GROUP_SERVICE, 'title' => 'Production et réalisation de film documentaire', 'price' => null, 'basis' => 'TTC', 'from' => false],
        ['key' => 'carte-visuelle', 'short' => 'Carte visuelle informative', 'icon' => 'layout', 'more' => 'Nous concevons une carte visuelle qui présente une information de façon claire (chiffres, dates, étapes, programme), puis nous la diffusons sur nos canaux.', 'group' => self::GROUP_SERVICE, 'title' => 'Production et diffusion d\'une carte visuelle informative', 'price' => 141600, 'basis' => 'TTC', 'from' => true],
        ['key' => 'visuel', 'short' => 'Visuel', 'icon' => 'image', 'more' => 'Nous créons un visuel pour annoncer ou mettre en avant votre projet, puis nous le diffusons sur nos canaux. Ce tarif est donné hors taxes : la TVA de 18 % s\'y ajoute.', 'group' => self::GROUP_SERVICE, 'title' => 'Production et diffusion d\'un visuel', 'price' => 177000, 'basis' => 'HT', 'from' => true],

        ['key' => 'diffusion-visuels', 'short' => 'Diffusion de visuels', 'icon' => 'megaphone', 'more' => 'Vous nous transmettez jusqu\'à 2 visuels déjà prêts, et nous les publions une fois sur tous nos canaux. Nous vérifions qu\'ils respectent notre ligne éditoriale et pouvons les adapter à nos formats.', 'group' => self::GROUP_BROADCAST, 'title' => 'Diffusion de visuels', 'details' => '2 visuels maximum, sur tous nos canaux', 'price' => 141600, 'basis' => 'TTC', 'from' => true],
        ['key' => 'diffusion-video', 'short' => 'Diffusion d\'une vidéo', 'icon' => 'megaphone', 'more' => 'Vous nous transmettez votre vidéo, et nous la publions une fois sur tous nos canaux, après avoir vérifié qu\'elle respecte notre ligne éditoriale. Nous pouvons l\'adapter à nos formats au besoin.', 'group' => self::GROUP_BROADCAST, 'title' => 'Diffusion d\'une vidéo', 'details' => 'Sur tous nos canaux', 'price' => 177000, 'basis' => 'TTC', 'from' => true],
        ['key' => 'diffusion-photos', 'short' => 'Diffusion de photos', 'icon' => 'megaphone', 'more' => 'Vous nous transmettez une série de 20 à 30 photos, et nous la publions une fois sur tous nos canaux, après vérification et mise en forme si nécessaire.', 'group' => self::GROUP_BROADCAST, 'title' => 'Diffusion de photos', 'details' => 'De 20 à 30 photos, sur tous nos canaux', 'price' => 141600, 'basis' => 'TTC', 'from' => true],
    ];

    /**
     * @return list<array<string, mixed>> les prestations d'un groupe, avec l'autre base calculée
     */
    public function group(string $group): array
    {
        return array_values(array_map(
            $this->withCounterpart(...),
            array_filter(self::ITEMS, static fn (array $item): bool => $item['group'] === $group),
        ));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(string $key): ?array
    {
        foreach (self::ITEMS as $item) {
            if ($item['key'] === $key) {
                return $this->withCounterpart($item);
            }
        }

        return null;
    }

    /** Montant ramené en TTC, pour pouvoir additionner des tarifs communiqués dans des bases différentes. */
    public static function toTtc(int $amount, string $basis): int
    {
        return 'HT' === $basis ? (int) round($amount * (1 + self::VAT_RATE)) : $amount;
    }

    /**
     * Ajoute à une ligne le montant dans l'autre base (HT ↔ TTC), arrondi au
     * franc, ainsi que son tarif TTC (de référence pour les totaux).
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
            return $item + ['otherPrice' => null, 'otherBasis' => null, 'priceTtc' => null];
        }

        $isTtc = 'TTC' === $item['basis'];
        $item['otherBasis'] = $isTtc ? 'HT' : 'TTC';
        $item['otherPrice'] = (int) round($isTtc ? $item['price'] / (1 + self::VAT_RATE) : $item['price'] * (1 + self::VAT_RATE));
        $item['priceTtc'] = $isTtc ? $item['price'] : $item['otherPrice'];

        return $item;
    }
}
