<?php

namespace App\Tests;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use OTPHP\TOTP;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Connexion de l'administration par formulaire, et double authentification
 * (TOTP + codes de secours), sur la base de test (suffixe « _test »).
 */
final class AdminLoginTest extends WebTestCase
{
    private const PASSWORD = 'Mot-de-passe-de-test-1';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        // Les jetons CSRF « sans état » (csrf.yaml) sont validés par l'origine de la requête.
        $this->client->setServerParameter('HTTP_ORIGIN', 'http://localhost');

        $connection = $this->em()->getConnection();
        self::assertMatchesRegularExpression('/_test(_[A-Za-z0-9]+)?$/', (string) $connection->getDatabase(), 'Les tests ne vident qu’une base de test.');
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=0');
        $connection->executeStatement('DELETE FROM `user`');
        $connection->executeStatement('SET FOREIGN_KEY_CHECKS=1');
        static::getContainer()->get('cache.rate_limiter')->clear();

        $admin = (new User())->setEmail('admin@test.bj')->setDisplayName('Admin Test')->setRoles(['ROLE_ADMIN']);
        $admin->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($admin, self::PASSWORD));
        $this->em()->persist($admin);
        $this->em()->flush();
    }

    protected function tearDown(): void
    {
        // Ces tests remplissent les compteurs de blocage (connexion, codes 2FA) : on ne les laisse pas aux suivants.
        static::getContainer()->get('cache.rate_limiter')->clear();
        parent::tearDown();
    }

    public function testLoginPageAndFormLogin(): void
    {
        // Non connecté : /admin renvoie vers la page de connexion (et non un 401 du navigateur).
        $this->client->request('GET', '/admin');
        $this->assertRedirectsTo('/admin/connexion');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form[action="/admin/connexion"] input[name="_username"]');
        self::assertSelectorExists('form[action="/admin/connexion"] input[name="_password"]');

        // Mauvais mot de passe : retour au formulaire avec un message qui ne dit pas ce qui est faux.
        $this->login(self::PASSWORD.'-faux');
        $this->assertRedirectsTo('/admin/connexion');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.bb-auth-alert--error', 'Adresse e-mail ou mot de passe incorrect');

        // Bon mot de passe : tableau de bord, puis la session suffit (aucun en-tête d'identification).
        $this->login(self::PASSWORD);
        $this->assertRedirectsTo('/admin');
        $crawler = $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();
        $logout = $crawler->filter('.bo-user-menu a[href^="/admin/deconnexion"]');
        self::assertCount(1, $logout);
        self::assertSelectorExists('.bo-user-menu a[href="/admin/compte/securite"]');

        // Déjà connecté : la page de connexion ramène au tableau de bord.
        $this->client->request('GET', '/admin/connexion');
        $this->assertRedirectsTo('/admin');

        // Déconnexion : la session est fermée.
        $this->client->request('GET', $logout->attr('href'));
        $this->assertRedirectsTo('/admin/connexion');
        $this->client->request('GET', '/admin');
        $this->assertRedirectsTo('/admin/connexion');
    }

    public function testTwoFactorSetupLoginAndBackupCode(): void
    {
        $this->login(self::PASSWORD);
        $this->client->request('GET', '/admin/compte/securite');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.bo-card svg', 'QR code à scanner');

        // Un mauvais code n'active rien.
        $this->client->submitForm('Activer la double authentification', ['code' => '000000']);
        $this->assertRedirectsTo('/admin/compte/securite');
        self::assertFalse($this->admin()->isTotpAuthenticationEnabled());

        // Le bon code active la 2FA et montre une seule fois les codes de secours.
        $this->client->followRedirect();
        $secret = (string) $this->client->getRequest()->getSession()->get('two_factor.pending_secret');
        self::assertNotSame('', $secret);
        $this->client->submitForm('Activer la double authentification', ['code' => TOTP::createFromSecret($secret)->now()]);
        $this->assertRedirectsTo('/admin/compte/securite');
        $crawler = $this->client->followRedirect();
        self::assertTrue($this->admin()->isTotpAuthenticationEnabled());
        $codes = $this->backupCodesOn($crawler);
        self::assertCount(10, $codes);
        self::assertSame(10, $this->admin()->countBackupCodes());
        self::assertCount(0, $this->backupCodesOn($this->client->request('GET', '/admin/compte/securite')), 'jamais réaffichés');

        // Reconnexion : le mot de passe ne suffit plus.
        $this->logout();
        $this->login(self::PASSWORD);
        $this->assertRedirectsTo('/admin');
        foreach (['/admin', '/admin/users', '/admin/compte/securite', '/admin/documents'] as $path) {
            $this->client->request('GET', $path);
            $this->assertRedirectsTo('/admin/2fa');
        }
        $this->client->request('GET', '/admin/2fa');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="_auth_code"]');

        // Un faux code est refusé, le bon code ouvre l'administration.
        $this->client->submitForm('Valider', ['_auth_code' => '000000']);
        $this->assertRedirectsTo('/admin/2fa');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.bb-auth-alert--error', 'Code incorrect');
        $this->client->submitForm('Valider', ['_auth_code' => TOTP::createFromSecret($secret)->now()]);
        $this->assertRedirectsTo('/admin/documents'); // la dernière page demandée avant le code
        $this->client->request('GET', '/admin');
        self::assertResponseIsSuccessful();

        // Un code de secours remplace le code de l'application, une seule fois.
        $this->logout();
        $this->login(self::PASSWORD);
        $this->client->request('GET', '/admin/2fa');
        $this->client->submitForm('Valider', ['_auth_code' => $codes[0]]);
        $this->assertRedirectsTo('/admin');
        self::assertSame(9, $this->admin()->countBackupCodes(), 'le code de secours utilisé est consommé');
        self::assertFalse($this->admin()->isBackupCode($codes[0]));
        self::assertTrue($this->admin()->isBackupCode($codes[1]));
    }

    public function testTooManyWrongCodesLockTheCheck(): void
    {
        $admin = $this->admin();
        $admin->setTotpSecret(static::getContainer()->get(TotpAuthenticatorInterface::class)->generateSecret());
        $this->em()->flush();

        $this->login(self::PASSWORD);
        $this->client->request('GET', '/admin/2fa');
        for ($i = 0; $i < 20; ++$i) {
            $this->client->submitForm('Valider', ['_auth_code' => '000000']);
            $this->client->followRedirect();
        }

        // Plafond atteint : refusé sans même regarder le code.
        $this->client->submitForm('Valider', ['_auth_code' => '000000']);
        $this->assertRedirectsTo('/admin/2fa');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.bb-auth-alert--error', 'Trop de codes erronés');
    }

    /** Clique sur « Se déconnecter » du menu du compte (le lien porte son jeton CSRF). */
    private function logout(): void
    {
        $link = $this->client->request('GET', '/admin')->filter('.bo-user-menu a[href^="/admin/deconnexion"]');
        self::assertCount(1, $link);
        $this->client->request('GET', $link->attr('href'));
        $this->assertRedirectsTo('/admin/connexion');
    }

    private function login(string $password): void
    {
        $this->client->request('POST', '/admin/connexion', [
            '_username' => 'admin@test.bj',
            '_password' => $password,
            '_csrf_token' => 'csrf-token',
        ]);
    }

    /** Les redirections du pare-feu sont absolues, celles des contrôleurs relatives : seul le chemin compte. */
    private function assertRedirectsTo(string $path): void
    {
        self::assertTrue($this->client->getResponse()->isRedirect(), 'une redirection vers '.$path.' est attendue, reçu : '.$this->client->getResponse()->getStatusCode().' '.mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags((string) $this->client->getResponse()->getContent()))), 0, 160));
        self::assertSame($path, parse_url((string) $this->client->getResponse()->headers->get('Location'), \PHP_URL_PATH));
    }

    /** @return list<string> */
    private function backupCodesOn(Crawler $crawler): array
    {
        return array_values(array_filter(
            $crawler->filter('li')->each(static fn (Crawler $item) => trim($item->text())),
            static fn (string $text) => 1 === preg_match('/^[0-9A-F]{5}-[0-9A-F]{5}$/', $text),
        ));
    }

    private function admin(): User
    {
        $this->em()->clear();

        return $this->em()->getRepository(User::class)->findOneBy(['email' => 'admin@test.bj']);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
