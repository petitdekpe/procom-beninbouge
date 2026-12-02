<?php

namespace App\Tests;

use App\Entity\Article;
use App\Entity\CouncilMeeting;
use App\Service\SocialImageGenerator;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Aperçu de partage (og:image) : JPEG 1200 × 630 avec le logo, pour les
 * couvertures locales comme pour celles importées d'un autre site (WebP).
 */
final class SocialImageGeneratorTest extends TestCase
{
    private string $publicDir;
    private Filesystem $filesystem;

    protected function setUp(): void
    {
        $this->filesystem = new Filesystem();
        $this->publicDir = sys_get_temp_dir().'/bb-social-'.bin2hex(random_bytes(4));
        $this->filesystem->mkdir($this->publicDir.'/uploads/images');
    }

    protected function tearDown(): void
    {
        $this->filesystem->remove($this->publicDir);
    }

    private function generator(?HttpClientInterface $client = null): SocialImageGenerator
    {
        return new SocialImageGenerator(
            $this->publicDir,
            \dirname(__DIR__).'/assets/images/logo-benin-bouge-blanc.png',
            $this->filesystem,
            new NullLogger(),
            $client ?? new MockHttpClient(new MockResponse('', ['http_code' => 404])),
        );
    }

    private function portraitImage(): \GdImage
    {
        $image = imagecreatetruecolor(1024, 1200);
        imagefill($image, 0, 0, imagecolorallocate($image, 200, 120, 40));

        return $image;
    }

    public function testLocalImageBecomesLandscapeJpegUnderWhatsAppLimit(): void
    {
        imagejpeg($this->portraitImage(), $this->publicDir.'/uploads/images/cover.jpg');

        $path = $this->generator()->forPath('/uploads/images/cover.jpg');

        self::assertNotNull($path);
        $file = $this->publicDir.$path;
        self::assertSame([SocialImageGenerator::WIDTH, SocialImageGenerator::HEIGHT], \array_slice(getimagesize($file), 0, 2));
        self::assertSame(\IMAGETYPE_JPEG, getimagesize($file)[2]);
        self::assertLessThanOrEqual(300_000, filesize($file));
    }

    public function testRemoteWebpIsDownloadedOnceAndCached(): void
    {
        ob_start();
        imagewebp($this->portraitImage());
        $webp = (string) ob_get_clean();

        $calls = 0;
        $client = new MockHttpClient(static function () use ($webp, &$calls) {
            ++$calls;

            return new MockResponse($webp, ['response_headers' => ['content-type: image/webp']]);
        });
        $generator = $this->generator($client);

        $first = $generator->forPath('https://example.com/cover.webp');
        $second = $generator->forPath('https://example.com/cover.webp');

        self::assertNotNull($first);
        self::assertSame($first, $second);
        self::assertSame(1, $calls);
        self::assertSame(SocialImageGenerator::WIDTH, getimagesize($this->publicDir.$first)[0]);
    }

    public function testFailedDownloadReturnsNullAndIsNotRetriedImmediately(): void
    {
        $calls = 0;
        $client = new MockHttpClient(static function () use (&$calls) {
            ++$calls;

            return new MockResponse('', ['http_code' => 404]);
        });
        $generator = $this->generator($client);

        self::assertNull($generator->forPath('https://example.com/missing.webp'));
        self::assertNull($generator->forPath('https://example.com/missing.webp'));
        self::assertSame(1, $calls);
    }

    public function testBundledCouncilCoverGetsAShareImage(): void
    {
        $this->filesystem->mkdir($this->publicDir.'/images');
        $this->filesystem->copy(\dirname(__DIR__).'/public'.CouncilMeeting::DEFAULT_COVER, $this->publicDir.CouncilMeeting::DEFAULT_COVER);

        $path = $this->generator()->forPath(CouncilMeeting::DEFAULT_COVER);

        self::assertNotNull($path);
        self::assertSame(SocialImageGenerator::WIDTH, getimagesize($this->publicDir.$path)[0]);
    }

    public function testCouncilArticleFallsBackToDefaultCover(): void
    {
        $article = new Article();
        self::assertNull($article->getDisplayCoverImage());

        $article->setCouncilMeeting(new CouncilMeeting());
        self::assertSame(CouncilMeeting::DEFAULT_COVER, $article->getDisplayCoverImage());

        $article->setCoverImage('/uploads/images/own.webp');
        self::assertSame('/uploads/images/own.webp', $article->getDisplayCoverImage());
    }

    public function testNonUploadPathsAreIgnored(): void
    {
        $generator = $this->generator();

        self::assertNull($generator->forPath(null));
        self::assertNull($generator->forPath('/etc/passwd'));
        self::assertNull($generator->forPath('/uploads/../.env'));
    }
}
