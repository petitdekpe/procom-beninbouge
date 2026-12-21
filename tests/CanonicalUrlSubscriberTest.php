<?php

namespace App\Tests;

use App\EventSubscriber\CanonicalUrlSubscriber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

final class CanonicalUrlSubscriberTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function requestedUrls(): iterable
    {
        yield 'http www' => ['http://www.beninbouge.bj/a-propos'];
        yield 'https www' => ['https://www.beninbouge.bj/a-propos'];
        yield 'http' => ['http://beninbouge.bj/a-propos'];
        yield 'https' => ['https://beninbouge.bj/a-propos'];
        yield 'port' => ['http://www.beninbouge.bj:8080/a-propos'];
    }

    #[DataProvider('requestedUrls')]
    public function testAbsoluteUrlsUseTheCanonicalAddress(string $requestedUrl): void
    {
        $context = (new RequestContext())->fromRequest(Request::create($requestedUrl));
        (new CanonicalUrlSubscriber($context, 'https://beninbouge.bj'))->apply();

        self::assertSame('https://beninbouge.bj/article/mon-article', $this->articleUrl($context));
    }

    public function testEmptyCanonicalUrlKeepsTheRequestedHost(): void
    {
        $context = (new RequestContext())->fromRequest(Request::create('http://localhost:8000/'));
        (new CanonicalUrlSubscriber($context, ''))->apply();

        self::assertSame('http://localhost:8000/article/mon-article', $this->articleUrl($context));
    }

    private function articleUrl(RequestContext $context): string
    {
        $routes = new RouteCollection();
        $routes->add('app_article_show', new Route('/article/{slug}'));

        return (new UrlGenerator($routes, $context))->generate('app_article_show', ['slug' => 'mon-article'], UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
