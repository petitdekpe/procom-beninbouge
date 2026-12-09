<?php

namespace App\Tests;

use App\Entity\Role;
use App\Entity\User;
use App\Repository\RoleRepository;
use App\Security\Permission;
use App\Security\PermissionChecker;
use App\Form\UserAdminType;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Permissions individuelles : accordées ou retirées à un compte, par-dessus
 * celles de ses rôles.
 */
final class UserPermissionOverridesTest extends KernelTestCase
{
    private function checker(): PermissionChecker
    {
        $journalist = (new Role())->setCode('ROLE_EDITOR')->setLabel('Journaliste')->setPermissions(['articles.write', 'media.manage']);

        $repository = $this->createStub(RoleRepository::class);
        $repository->method('findAll')->willReturn([$journalist]);

        return new PermissionChecker($repository);
    }

    private function user(array $roles): User
    {
        return (new User())->setEmail('a@test.bj')->setDisplayName('A')->setRoles($roles);
    }

    public function testWithoutOverridesOnlyTheRolesCount(): void
    {
        $permissions = $this->checker()->permissionsOf($this->user(['ROLE_EDITOR']));

        self::assertEqualsCanonicalizing(['articles.write', 'media.manage'], $permissions);
    }

    public function testExtraPermissionIsAddedToTheRole(): void
    {
        $user = $this->user(['ROLE_EDITOR'])->setExtraPermissions(['stats.view']);

        $checker = $this->checker();
        self::assertTrue($checker->has($user, 'stats.view'));
        self::assertTrue($checker->has($user, 'articles.write'));
        self::assertFalse($checker->has($user, 'users.manage'));
    }

    public function testDeniedPermissionIsRemovedEvenIfTheRoleGrantsIt(): void
    {
        $user = $this->user(['ROLE_EDITOR'])->setDeniedPermissions(['media.manage']);

        $checker = $this->checker();
        self::assertFalse($checker->has($user, 'media.manage'));
        self::assertTrue($checker->has($user, 'articles.write'));
    }

    public function testDenialBeatsAnExtraGrant(): void
    {
        $user = $this->user(['ROLE_EDITOR'])->setExtraPermissions(['stats.view'])->setDeniedPermissions(['stats.view']);

        self::assertFalse($this->checker()->has($user, 'stats.view'));
    }

    public function testAnAccountWithoutRoleCanBeGivenPermissionsAndReachTheAdmin(): void
    {
        $checker = $this->checker();
        $user = $this->user([]);
        self::assertFalse($checker->has($user, 'admin.access'));

        $user->setExtraPermissions(['comments.moderate']);
        self::assertTrue($checker->has($user, 'admin.access'));
        self::assertTrue($checker->has($user, 'comments.moderate'));
    }

    public function testRemovingEverythingClosesTheAdmin(): void
    {
        $user = $this->user(['ROLE_EDITOR'])->setDeniedPermissions(['articles.write', 'media.manage']);

        self::assertFalse($this->checker()->has($user, 'admin.access'));
    }

    public function testAdministratorsKeepEverythingWhateverIsDenied(): void
    {
        $user = $this->user(['ROLE_ADMIN'])->setDeniedPermissions(Permission::values());

        self::assertEqualsCanonicalizing(Permission::values(), $this->checker()->permissionsOf($user));
    }

    public function testUnknownPermissionsAreDropped(): void
    {
        $user = $this->user([])->setExtraPermissions(['stats.view', 'nope.nope', 'stats.view']);

        self::assertSame(['stats.view'], $user->getExtraPermissions());
    }

    public function testFormAppliesOverridesAndLeavesUntouchablePermissionsAlone(): void
    {
        self::bootKernel();
        $factory = static::getContainer()->get('form.factory');

        // Le compte a déjà « Retirer stats.view » et « Accorder users.manage » ; l'auteur ne détient pas users.manage.
        $user = $this->user([])->setDeniedPermissions(['stats.view'])->setExtraPermissions(['users.manage']);
        $form = $factory->create(UserAdminType::class, $user, [
            'touchable_permissions' => ['articles.write', 'media.manage', 'stats.view'],
            'validation_groups' => false, // l'unicité de l'e-mail interrogerait la base, hors sujet ici
            'csrf_protection' => false,
        ]);
        $form->submit([
            'displayName' => 'A',
            'email' => 'a@test.bj',
            'permissionOverrides' => [
                'ArticlesWrite' => 'grant',
                'MediaManage' => 'deny',
                'StatsView' => 'inherit',
                'UsersManage' => 'inherit', // champ désactivé : la valeur envoyée est ignorée
            ],
        ]);
        self::assertTrue($form->isValid(), (string) $form->getErrors(true));

        UserAdminType::applyOverrides($form, $user);

        self::assertEqualsCanonicalizing(['articles.write', 'users.manage'], $user->getExtraPermissions());
        self::assertSame(['media.manage'], $user->getDeniedPermissions());
    }
}
