<?php

namespace App\Tests;

use App\Entity\Article;
use App\Entity\Author;
use App\Entity\Enum\ArticleStatus;
use App\Entity\User;
use App\Security\Mobile\ArticleAccess;
use App\Security\Permission;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Permission « Publier directement » : publier ou programmer soi-même son
 * propre brouillon, sans relecture ni correction (application mobile ; le
 * formulaire web est couvert par ArticleStatusFormTest).
 */
final class DirectPublishPermissionTest extends TestCase
{
    /** @param list<string> $granted */
    private function access(array $granted, ?User $user): ArticleAccess
    {
        $security = $this->createStub(Security::class);
        $security->method('isGranted')->willReturnCallback(static fn (string $attribute): bool => \in_array($attribute, $granted, true));
        $security->method('getUser')->willReturn($user);

        return new ArticleAccess($security);
    }

    private function journalist(): array
    {
        $user = (new User())->setEmail('j@test.bj')->setDisplayName('J');
        $author = (new Author())->setFirstName('J')->setLastName('Test');
        (new \ReflectionProperty(User::class, 'author'))->setValue($user, $author);

        return [$user, $author];
    }

    public function testThePermissionIsInTheCatalogue(): void
    {
        self::assertSame(Permission::ArticlesPublishDirect, Permission::tryFrom('articles.publish_direct'));
        self::assertSame('Contenu', Permission::ArticlesPublishDirect->group());
        self::assertContains('articles.publish_direct', Permission::values());
    }

    public function testWithoutThePermissionAnOwnDraftOnlyGoesToReview(): void
    {
        [$user, $author] = $this->journalist();
        $article = (new Article())->setAuthor($author)->setStatus(ArticleStatus::Draft);

        $actions = $this->access(['articles.write'], $user)->actions($article);

        self::assertContains('submit', $actions);
        self::assertNotContains('publish', $actions);
        self::assertNotContains('schedule', $actions);
    }

    public function testWithThePermissionAnOwnDraftCanBePublishedOrScheduled(): void
    {
        [$user, $author] = $this->journalist();
        $article = (new Article())->setAuthor($author)->setStatus(ArticleStatus::Draft);

        $actions = $this->access(['articles.write', 'articles.publish_direct'], $user)->actions($article);

        self::assertContains('publish', $actions);
        self::assertContains('schedule', $actions);
    }

    public function testItDoesNotOpenSomeoneElsesArticleNorUnpublishing(): void
    {
        [$user] = $this->journalist();
        $granted = ['articles.write', 'articles.publish_direct'];

        $others = (new Article())->setAuthor((new Author())->setFirstName('A')->setLastName('B'))->setStatus(ArticleStatus::Draft);
        self::assertNotContains('publish', $this->access($granted, $user)->actions($others));

        [, $author] = $this->journalist();
        $live = (new Article())->setAuthor($author)->setStatus(ArticleStatus::Published);
        self::assertNotContains('unpublish', $this->access($granted, $user)->actions($live));
    }

    public function testAnArticleHeldForApprovalStaysHeld(): void
    {
        [$user, $author] = $this->journalist();
        $article = (new Article())->setAuthor($author)->setStatus(ArticleStatus::Draft)->setPendingApproval(true);

        self::assertNotContains('publish', $this->access(['articles.write', 'articles.publish_direct'], $user)->actions($article));
    }
}
