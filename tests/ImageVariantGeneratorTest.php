<?php

namespace App\Tests;

use App\Service\ImageVariantGenerator;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Vignettes : version WebP réduite des images locales, URL d'origine sinon ;
 * dimensions des images locales pour réserver leur place à l'affichage.
 */
final class ImageVariantGeneratorTest extends TestCase
{
    private string $publicDir;
    private Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->publicDir = sys_get_temp_dir().'/bb-variant-'.bin2hex(random_bytes(4));
        $this->filesystem->mkdir($this->publicDir.'/uploads/images');

        $image = imagecreatetruecolor(1200, 900);
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 120, 40));
        imagewebp($image, $this->publicDir.'/uploads/images/cover.webp');
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->publicDir);
    }

    private function generator(): ImageVariantGenerator
    {
        return new ImageVariantGenerator($this->publicDir, $this->filesystem, new NullLogger());
    }

    public function testLocalImageIsResizedOnceAndKeepsItsRatio(): void
    {
        $url = $this->generator()->forWidth('/uploads/images/cover.webp', 640);

        self::assertStringStartsWith('/uploads/resized/', $url);
        self::assertStringEndsWith('-640.webp', $url);
        $size = getimagesize($this->publicDir.$url);
        self::assertSame([640, 480], [$size[0], $size[1]]);

        // Deuxième appel : même fichier, sans le refaire.
        $mtime = filemtime($this->publicDir.$url);
        self::assertSame($url, $this->generator()->forWidth('/uploads/images/cover.webp', 640));
        self::assertSame($mtime, filemtime($this->publicDir.$url));
    }

    public function testOriginalUrlIsKeptWhenNothingToGain(): void
    {
        $generator = $this->generator();

        self::assertSame('/uploads/images/cover.webp', $generator->forWidth('/uploads/images/cover.webp', 1600));
        self::assertSame('https://example.com/a.jpg', $generator->forWidth('https://example.com/a.jpg', 640));
        self::assertSame('/uploads/images/missing.webp', $generator->forWidth('/uploads/images/missing.webp', 640));
        self::assertSame('/uploads/../secret.webp', $generator->forWidth('/uploads/../secret.webp', 640));
        self::assertNull($generator->forWidth(null, 640));
    }

    public function testSizeOfLocalImagesOnly(): void
    {
        $generator = $this->generator();

        self::assertSame(['width' => 1200, 'height' => 900], $generator->size('/uploads/images/cover.webp'));
        self::assertNull($generator->size('https://example.com/a.jpg'));
        self::assertNull($generator->size('/uploads/images/missing.webp'));
        self::assertNull($generator->size(null));
    }
}
