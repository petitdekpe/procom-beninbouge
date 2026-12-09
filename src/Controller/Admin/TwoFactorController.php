<?php

namespace App\Controller\Admin;

use App\Entity\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Doctrine\ORM\EntityManagerInterface;
use OTPHP\TOTP;
use Scheb\TwoFactorBundle\Security\TwoFactor\Provider\Totp\TotpAuthenticatorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * « Sécurité » : activer, régénérer les codes de secours et désactiver la
 * double authentification par application (Google Authenticator, Microsoft
 * Authenticator, Authy…). Ouvert à tout compte connecté.
 *
 * Le secret n'est enregistré qu'une fois confirmé par un premier code valide :
 * d'ici là, il vit dans la session. Les codes de secours ne sont montrés
 * qu'une fois, à l'activation ou à la régénération.
 */
#[IsGranted('IS_AUTHENTICATED')]
#[Route('/admin/compte/securite')]
final class TwoFactorController extends AbstractController
{
    private const PENDING_SECRET = 'two_factor.pending_secret';
    private const NEW_CODES = 'two_factor.new_codes';
    private const ISSUER = 'Bénin Bouge';
    private const CODES_COUNT = 10;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private TotpAuthenticatorInterface $totpAuthenticator,
        private UserPasswordHasherInterface $hasher,
    ) {
    }

    #[Route('', name: 'admin_two_factor', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $user = $this->currentUser();
        $session = $request->getSession();

        $parameters = [
            'enabled' => $user->isTotpAuthenticationEnabled(),
            'backupCodesLeft' => $user->countBackupCodes(),
            'newCodes' => $session->remove(self::NEW_CODES) ?? [],
        ];

        if (!$user->isTotpAuthenticationEnabled()) {
            $secret = (string) $session->get(self::PENDING_SECRET);
            if ('' === $secret) {
                $session->set(self::PENDING_SECRET, $secret = $this->totpAuthenticator->generateSecret());
            }

            $parameters += [
                'qrSvg' => $this->qrSvg($this->otpauthUri($user, $secret)),
                'secretGroups' => implode(' ', str_split($secret, 4)),
            ];
        }

        return $this->render('admin/security/two_factor_setup.html.twig', $parameters);
    }

    #[Route('/activer', name: 'admin_two_factor_enable', methods: ['POST'])]
    public function enable(Request $request): Response
    {
        $user = $this->currentUser();
        $this->denyUnlessValidToken($request);

        $session = $request->getSession();
        $secret = (string) $session->get(self::PENDING_SECRET);
        $code = (string) preg_replace('/\s+/', '', (string) $request->request->get('code'));

        if ('' === $secret || !$this->codeMatches($secret, $code)) {
            $this->addFlash('error', 'Ce code n\'est pas le bon. Vérifiez l\'heure de votre téléphone et réessayez avec le code affiché à l\'instant.');

            return $this->redirectToRoute('admin_two_factor');
        }

        $user->setTotpSecret($secret);
        $session->set(self::NEW_CODES, $this->issueBackupCodes($user));
        $this->entityManager->flush();
        $session->remove(self::PENDING_SECRET);

        $this->addFlash('success', 'Double authentification activée. À chaque connexion, le site demandera le code de votre application.');

        return $this->redirectToRoute('admin_two_factor');
    }

    #[Route('/codes', name: 'admin_two_factor_codes', methods: ['POST'])]
    public function regenerateCodes(Request $request): Response
    {
        $user = $this->currentUser();
        $this->denyUnlessValidToken($request);

        if (!$user->isTotpAuthenticationEnabled() || !$this->passwordIsValid($user, $request)) {
            $this->addFlash('error', 'Mot de passe incorrect.');

            return $this->redirectToRoute('admin_two_factor');
        }

        $request->getSession()->set(self::NEW_CODES, $this->issueBackupCodes($user));
        $this->entityManager->flush();
        $this->addFlash('success', 'Nouveaux codes de secours générés : les anciens ne fonctionnent plus.');

        return $this->redirectToRoute('admin_two_factor');
    }

    #[Route('/desactiver', name: 'admin_two_factor_disable', methods: ['POST'])]
    public function disable(Request $request): Response
    {
        $user = $this->currentUser();
        $this->denyUnlessValidToken($request);

        if (!$this->passwordIsValid($user, $request)) {
            $this->addFlash('error', 'Mot de passe incorrect.');

            return $this->redirectToRoute('admin_two_factor');
        }

        $user->setTotpSecret(null);
        $this->entityManager->flush();
        $this->addFlash('success', 'Double authentification désactivée.');

        return $this->redirectToRoute('admin_two_factor');
    }

    private function currentUser(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    private function denyUnlessValidToken(Request $request): void
    {
        if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Jeton de sécurité invalide.');
        }
    }

    private function passwordIsValid(User $user, Request $request): bool
    {
        return $this->hasher->isPasswordValid($user, (string) $request->request->get('password'));
    }

    private function codeMatches(string $secret, string $code): bool
    {
        // Même tolérance que scheb_2fa.yaml (leeway), sans toucher au compte avant la confirmation.
        return 1 === preg_match('/^\d{6}$/', $code) && TOTP::createFromSecret($secret)->verify($code, null, 20);
    }

    /**
     * Génère de nouveaux codes de secours (à usage unique), enregistre leurs
     * empreintes sur le compte et rend les codes en clair, à montrer une fois.
     *
     * @return list<string>
     */
    private function issueBackupCodes(User $user): array
    {
        $codes = [];
        for ($i = 0; $i < self::CODES_COUNT; ++$i) {
            $raw = strtoupper(bin2hex(random_bytes(5)));
            $codes[] = substr($raw, 0, 5).'-'.substr($raw, 5);
        }
        $user->replaceBackupCodes($codes);

        return $codes;
    }

    private function otpauthUri(User $user, string $secret): string
    {
        return sprintf(
            'otpauth://totp/%s:%s?secret=%s&issuer=%s&algorithm=SHA1&digits=6&period=30',
            rawurlencode(self::ISSUER),
            rawurlencode((string) $user->getEmail()),
            $secret,
            rawurlencode(self::ISSUER),
        );
    }

    private function qrSvg(string $content): string
    {
        $svg = (new Writer(new ImageRenderer(new RendererStyle(220, 2), new SvgImageBackEnd())))->writeString($content);

        // Sans le prologue XML, pour l'insérer tel quel dans la page.
        return (string) preg_replace('/^<\?xml[^>]*\?>\s*/', '', $svg);
    }
}
