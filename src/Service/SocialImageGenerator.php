<?php

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Image d'aperçu pour les partages sur les réseaux sociaux (og:image).
 *
 * Les couvertures sont stockées en WebP et souvent en portrait (1024 × 1200…),
 * alors que Facebook, LinkedIn ou WhatsApp attendent du JPEG au format
 * 1,91:1 : un WebP peut être ignoré par leur robot, qui se rabat sur une
 * autre image de la page (le logo). On fabrique donc, à la première demande,
 * un JPEG 1200 × 630 : la couverture entière, centrée, sur un fond flou tiré
 * d'elle-même, sans rien couper.
 *
 * Le fichier est mis en cache dans public/uploads/social, sous un nom qui
 * dépend du chemin et de la date de modification de la source : remplacer
 * la couverture produit un nouveau fichier, donc une nouvelle URL.
 * Les images fournies avec le site (/images/…, ex. la couverture par défaut
 * des Conseils des ministres) sont traitées de la même façon.
 *
 * Les couvertures importées d'un autre site (URL http/https, souvent du
 * WebP) sont téléchargées une fois puis traitées de la même façon ; en cas
 * d'échec du téléchargement, on réessaie au plus une fois par heure.
 *
 * Le logo Bénin Bouge est incrusté dans le coin inférieur gauche, sur une
 * pastille sombre pour rester lisible sur n'importe quelle image.
 *
 * WhatsApp ignore les images de plus de ~300 Ko : la qualité JPEG est
 * abaissée par paliers jusqu'à passer sous ce plafond.
 *
 * Pour toute autre URL ou en cas d'échec, forPath() renvoie null et
 * l'appelant garde l'image d'origine.
 */
final class SocialImageGenerator
{
    public const WIDTH = 1200;
    public const HEIGHT = 630;

    private const QUALITIES = [85, 78, 70, 60];
    private const MAX_BYTES = 290_000;
    private const MAX_DOWNLOAD_BYTES = 8_000_000;
    private const RETRY_AFTER = 3600;
    private const PUBLIC_PREFIX = '/uploads/social/';
    // À incrémenter quand le rendu change, pour régénérer les images en cache.
    private const VERSION = 'v2';

    private HttpClientInterface $httpClient;

    public function __construct(
        #[Autowire('%kernel.project_dir%/public')]
        private string $publicDir,
        #[Autowire('%kernel.project_dir%/assets/images/logo-benin-bouge-blanc.png')]
        private string $logoPath,
        private Filesystem $filesystem,
        private LoggerInterface $logger,
        HttpClientInterface $httpClient,
    ) {
        // Les URL de couverture sont saisies par des éditeurs : on interdit
        // quand même les adresses du réseau privé.
        $this->httpClient = new NoPrivateNetworkHttpClient($httpClient);
    }

    /**
     * @return string|null chemin public du JPEG 1200 × 630, ou null si l'image n'est pas traitable
     */
    public function forPath(?string $url): ?string
    {
        if (!\is_string($url) || '' === $url) {
            return null;
        }

        if (preg_match('#^https?://#i', $url)) {
            return $this->forRemote($url);
        }

        $path = parse_url($url, \PHP_URL_PATH);
        if (!\is_string($path) || !(str_starts_with($path, '/uploads/') || str_starts_with($path, '/images/')) || str_contains($path, '..') || str_starts_with($path, self::PUBLIC_PREFIX)) {
            return null;
        }

        $source = $this->publicDir.$path;
        if (!is_file($source)) {
            return null;
        }

        $filename = sha1(self::VERSION.'|'.$path.'|'.filemtime($source)).'.jpg';
        $target = $this->publicDir.self::PUBLIC_PREFIX.$filename;

        if (!is_file($target) && !$this->generate((string) @file_get_contents($source), $target)) {
            return null;
        }

        return self::PUBLIC_PREFIX.$filename;
    }

    private function forRemote(string $url): ?string
    {
        $hash = sha1(self::VERSION.'|'.$url);
        $filename = $hash.'.jpg';
        $target = $this->publicDir.self::PUBLIC_PREFIX.$filename;
        if (is_file($target)) {
            return self::PUBLIC_PREFIX.$filename;
        }

        // Échec récent : on ne retélécharge pas à chaque affichage de page.
        $failed = $this->publicDir.self::PUBLIC_PREFIX.$hash.'.fail';
        if (is_file($failed) && time() - (int) filemtime($failed) < self::RETRY_AFTER) {
            return null;
        }

        $ok = false;
        $data = $this->download($url);
        if (null !== $data) {
            $ok = $this->generate($data, $target);
        }

        if (!$ok) {
            $this->filesystem->mkdir(\dirname($failed));
            $this->filesystem->touch($failed);

            return null;
        }

        return self::PUBLIC_PREFIX.$filename;
    }

    private function download(string $url): ?string
    {
        try {
            $response = $this->httpClient->request('GET', $url, [
                'timeout' => 5,
                'max_duration' => 10,
                'max_redirects' => 3,
                'headers' => ['Accept' => 'image/*'],
            ]);

            if (200 !== $response->getStatusCode()) {
                return null;
            }

            $data = '';
            foreach ($this->httpClient->stream($response) as $chunk) {
                $data .= $chunk->getContent();
                if (\strlen($data) > self::MAX_DOWNLOAD_BYTES) {
                    $response->cancel();

                    return null;
                }
            }

            return $data;
        } catch (\Throwable $e) {
            $this->logger->warning('Image de partage : téléchargement impossible.', ['url' => $url, 'error' => $e->getMessage()]);

            return null;
        }
    }

    private function generate(string $data, string $target): bool
    {
        if (!\function_exists('imagecreatefromstring')) {
            return false;
        }

        $image = '' !== $data ? @imagecreatefromstring($data) : false;
        if (false === $image) {
            $this->logger->warning('Image de partage : source illisible.', ['target' => $target]);

            return false;
        }

        imagepalettetotruecolor($image);
        $sourceWidth = imagesx($image);
        $sourceHeight = imagesy($image);

        $canvas = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 17, 27, 20));

        // Fond : la couverture recadrée au format 1,91:1, floutée en petite
        // taille (peu coûteux) puis agrandie en bicubique pour rester lisse.
        $scale = max(self::WIDTH / $sourceWidth, self::HEIGHT / $sourceHeight);
        $cropWidth = (int) round(self::WIDTH / $scale);
        $cropHeight = (int) round(self::HEIGHT / $scale);
        $small = imagecreatetruecolor(120, 63);
        imagecopyresampled($small, $image, 0, 0, intdiv($sourceWidth - $cropWidth, 2), intdiv($sourceHeight - $cropHeight, 2), 120, 63, $cropWidth, $cropHeight);
        for ($i = 0; $i < 25; ++$i) {
            imagefilter($small, \IMG_FILTER_GAUSSIAN_BLUR);
        }
        imagefilter($small, \IMG_FILTER_BRIGHTNESS, -45);
        $background = imagescale($small, self::WIDTH, self::HEIGHT, \IMG_BICUBIC);
        if (false !== $background) {
            imagecopy($canvas, $background, 0, 0, 0, 0, self::WIDTH, self::HEIGHT);
        }

        // Premier plan : la couverture entière, centrée.
        $fit = min(self::WIDTH / $sourceWidth, self::HEIGHT / $sourceHeight);
        $width = (int) round($sourceWidth * $fit);
        $height = (int) round($sourceHeight * $fit);
        imagecopyresampled($canvas, $image, intdiv(self::WIDTH - $width, 2), intdiv(self::HEIGHT - $height, 2), 0, 0, $width, $height, $sourceWidth, $sourceHeight);

        $this->drawLogo($canvas);

        $this->filesystem->mkdir(\dirname($target));
        $temporary = $target.'.'.bin2hex(random_bytes(4)).'.tmp';
        imageinterlace($canvas, true);
        $written = false;
        foreach (self::QUALITIES as $quality) {
            $written = imagejpeg($canvas, $temporary, $quality);
            if (!$written || filesize($temporary) <= self::MAX_BYTES) {
                break;
            }
        }

        if (!$written) {
            $this->filesystem->remove($temporary);
            $this->logger->warning('Image de partage : écriture impossible.', ['target' => $target]);

            return false;
        }

        // Renommage atomique : deux robots qui arrivent en même temps ne
        // lisent jamais un fichier à moitié écrit.
        $this->filesystem->rename($temporary, $target, true);

        return true;
    }

    /**
     * Logo Bénin Bouge en bas à gauche, sur une pastille sombre.
     * Sans effet si le fichier du logo est absent.
     */
    private function drawLogo(\GdImage $canvas): void
    {
        $logo = is_file($this->logoPath) ? @imagecreatefrompng($this->logoPath) : false;
        if (false === $logo) {
            return;
        }

        $height = 64;
        $width = (int) round(imagesx($logo) * $height / imagesy($logo));
        $padding = 14;
        $margin = 28;
        $x = $margin;
        $y = self::HEIGHT - $margin - $height - 2 * $padding;

        imagealphablending($canvas, true);
        $pill = imagecolorallocate($canvas, 17, 27, 20);
        $pillWidth = $width + 2 * $padding;
        $pillHeight = $height + 2 * $padding;
        $radius = 16;
        imagefilledrectangle($canvas, $x + $radius, $y, $x + $pillWidth - $radius, $y + $pillHeight, $pill);
        imagefilledrectangle($canvas, $x, $y + $radius, $x + $pillWidth, $y + $pillHeight - $radius, $pill);
        foreach ([[$x + $radius, $y + $radius], [$x + $pillWidth - $radius, $y + $radius], [$x + $radius, $y + $pillHeight - $radius], [$x + $pillWidth - $radius, $y + $pillHeight - $radius]] as [$cx, $cy]) {
            imagefilledellipse($canvas, $cx, $cy, 2 * $radius, 2 * $radius, $pill);
        }

        imagecopyresampled($canvas, $logo, $x + $padding, $y + $padding, 0, 0, $width, $height, imagesx($logo), imagesy($logo));
    }
}
