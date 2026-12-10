<?php

namespace App\Tests;

use App\Service\HumanRequestDetector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class HumanRequestDetectorTest extends TestCase
{
    #[DataProvider('requests')]
    public function testIsHuman(string $method, ?string $userAgent, bool $expected): void
    {
        $request = Request::create('/liens/test', $method);
        $request->headers->remove('User-Agent');
        if (null !== $userAgent) {
            $request->headers->set('User-Agent', $userAgent);
        }

        self::assertSame($expected, (new HumanRequestDetector())->isHuman($request));
    }

    /** @return iterable<string, array{string, ?string, bool}> */
    public static function requests(): iterable
    {
        yield 'navigateur' => ['GET', 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120 Safari/537.36', true];
        yield 'aperçu WhatsApp' => ['GET', 'WhatsApp/2.23.20 A', false];
        yield 'Googlebot' => ['GET', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', false];
        yield 'sans User-Agent' => ['GET', null, false];
        yield 'HEAD' => ['HEAD', 'Mozilla/5.0 Chrome/120', false];
    }
}
