<?php

namespace App\Service;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Versions réduites des images du site, pour les vignettes.
 *
 * Les couvertures sont stockées jusqu'à 1200 px (parfois plus pour les
 * anciennes) et pèsent souvent 100 à 400 Ko, alors qu'une carte d'article
 * s'affiche sur 300 à 400 px. forWidth() fabrique, à la première demande,
 * un WebP de la largeur voulue et renvoie son URL ; les visites suivantes
 * lisent le fichier déjà prêt.
 *
 * Le fichier est mis en cache dans public/uploads/resized, sous un nom qui
 * dépend du chemin, de la date de modification de la source et de la
 * largeur : remplacer l'image produit une nouvelle URL, ce qui permet un
 * cache navigateur d'un an.
 *
 * Seules les images locales (/uploads/…, /images/…) en WebP, JPEG ou PNG
 * sont traitées. Pour une URL externe, un GIF, un SVG, une image déjà plus
 * étroite que la largeur demandée ou en cas d'échec, l'URL d'origine est
 * renvoyée telle quelle.
 *
 * size() donne les dimensions d'une image locale, pour réserver sa place à
 * l'affichage (attributs width et height) et éviter que le texte ne saute.
 */
final class ImageVariantGenerator
{
    private const QUALITY = 78;
    private const PUBLIC_PREFIX = '/uploads/resized/';
    // À incrémenter quand le rendu change, pour régénérer les images en cache.
    private const VERSION = 'v1';

    /** @var array<string, array{width: int, height: int}|null> */
    private array $sizes = [];

    public function __construct(
        #[Autowire('%kernel.project_dir%/public')]
        private string $publicDir,
        private Filesystem $filesystem,
        private LoggerInterface $logger,
    ) {
    }

    public function forWidth(?string $url, int $width): ?string
    {
        if (null === $url || '' === $url) {
            return $url;
        }

        $source = $this->localPath($url);
        if (null === $source || !preg_match('/\.(webp|jpe?g|png)$/i', $source)) {
            return $url;
        }

        $size = $this->size($url);
        if (null === $size || $size['width'] <= $width) {
            return $url;
        }

        $filename = sha1(self::VERSION.'|'.$url.'|'.filemtime($source).'|'.$width).'-'.$width.'.webp';
        $target = $this->publicDir.self::PUBLIC_PREFIX.$filename;

        if (!is_file($target) && !$this->generate($source, $target, $width)) {
            return $url;
        }

        return self::PUBLIC_PREFIX.$filename;
    }

    /**
     * @return array{width: int, height: int}|null
     */
    public function size(?string $url): ?array
    {
        if (null === $url || '' === $url) {
            return null;
        }

        if (!\array_key_exists($url, $this->sizes)) {
            $source = $this->localPath($url);
            $info = null !== $source ? @getimagesize($source) : false;
            $this->sizes[$url] = false !== $info && $info[0] > 0 && $info[1] > 0
                ? ['width' => $info[0], 'height' => $info[1]]
                : null;
        }

        return $this->sizes[$url];
    }

    private function localPath(string $url): ?string
    {
        $path = parse_url($url, \PHP_URL_PATH);
        if (preg_match('#^https?://#i', $url) || !\is_string($path) || str_contains($path, '..')
            || !(str_starts_with($path, '/uploads/') || str_starts_with($path, '/images/'))
            || str_starts_with($path, self::PUBLIC_PREFIX)) {
            return null;
        }

        $file = $this->publicDir.$path;

        return is_file($file) ? $file : null;
    }

    private function generate(string $source, string $target, int $width): bool
    {
        if (!\function_exists('imagewebp')) {
            return false;
        }

        $info = @getimagesize($source);
        if (false === $info || $info[0] * $info[1] > ImageUploader::MAX_PIXELS) {
            return false;
        }

        $image = @imagecreatefromstring((string) @file_get_contents($source));
        if (false === $image) {
            $this->logger->warning('Image réduite : source illisible.', ['source' => $source]);

            return false;
        }

        imagepalettetotruecolor($image);
        $height = max(1, (int) round(imagesy($image) * $width / imagesx($image)));
        $resized = imagecreatetruecolor($width, $height);
        imagealphablending($resized, false);
        imagesavealpha($resized, true);
        imagecopyresampled($resized, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));

        $this->filesystem->mkdir(\dirname($target));
        $temporary = $target.'.'.bin2hex(random_bytes(4)).'.tmp';
        if (!imagewebp($resized, $temporary, self::QUALITY)) {
            $this->filesystem->remove($temporary);
            $this->logger->warning('Image réduite : écriture impossible.', ['target' => $target]);

            return false;
        }

        // Renommage atomique : deux visiteurs simultanés ne lisent jamais un fichier à moitié écrit.
        $this->filesystem->rename($temporary, $target, true);

        return true;
    }
}
