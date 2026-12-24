<?php

namespace App\Controller\Admin;

use App\Entity\AiGrant;
use App\Entity\User;
use App\Repository\AiClientRepository;
use App\Repository\AiGrantRepository;
use App\Security\Ai\AuthorizationCodes;
use App\Security\PermissionChecker;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * « Accès IA » : une personne de la rédaction autorise une application d'IA
 * (Claude…) à agir en son nom sur le serveur MCP du site, et retire cet
 * accès quand elle veut. L'accord passe par la connexion habituelle de
 * l'administration, double authentification comprise : c'est l'étape
 * « authorization_endpoint » du serveur OAuth (App\Controller\Ai\OAuthController).
 */
#[IsGranted('IS_AUTHENTICATED')]
#[Route('/admin/acces-ia')]
final class AiAccessController extends AbstractController
{
    public function __construct(
        private AiGrantRepository $grantRepository,
        private EntityManagerInterface $entityManager,
        private PermissionChecker $permissionChecker,
    ) {
    }

    #[Route('', name: 'admin_ai_access', methods: ['GET'])]
    public function index(): Response
    {
        $user = $this->currentUser();
        $admin = $this->isGranted('ROLE_ADMIN');

        return $this->render('admin/ai_access/index.html.twig', [
            'grants' => $this->grantRepository->findActive($admin ? null : $user),
            'showUsers' => $admin,
            'mcpUrl' => $this->generateUrl('ai_mcp', [], UrlGeneratorInterface::ABSOLUTE_URL),
            'canUse' => [] !== $this->permissionChecker->permissionsOf($user),
        ]);
    }

    #[Route('/{id}/revoquer', name: 'admin_ai_revoke', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function revoke(Request $request, AiGrant $grant): Response
    {
        if ($grant->getUser() !== $this->currentUser() && !$this->isGranted('ROLE_ADMIN')) {
            throw $this->createAccessDeniedException();
        }

        if ($this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            $this->entityManager->remove($grant);
            $this->entityManager->flush();
            $this->addFlash('success', 'Accès retiré : l\'application ne peut plus agir sur le site.');
        }

        return $this->redirectToRoute('admin_ai_access');
    }

    #[Route('/autoriser', name: 'admin_ai_authorize', methods: ['GET', 'POST'])]
    public function authorize(Request $request, AiClientRepository $clientRepository, AuthorizationCodes $codes): Response
    {
        $params = $request->isMethod('POST') ? $request->request->all() : $request->query->all();
        $param = static fn (string $name): string => \is_string($params[$name] ?? null) ? $params[$name] : '';

        // Tant que l'application et son adresse de retour ne sont pas sûres,
        // on n'y renvoie personne : l'erreur s'affiche ici.
        $client = $clientRepository->findOneByClientId($param('client_id'));
        if (null === $client) {
            return $this->refuse('Application inconnue. Supprimez puis ajoutez de nouveau le connecteur dans Claude.');
        }
        $redirectUri = $param('redirect_uri');
        if ('' === $redirectUri && 1 === \count($client->getRedirectUris())) {
            $redirectUri = $client->getRedirectUris()[0];
        }
        if (!$client->hasRedirectUri($redirectUri)) {
            return $this->refuse('Adresse de retour non déclarée par cette application.');
        }

        $state = $param('state');
        if ('code' !== $param('response_type')) {
            return $this->back($redirectUri, $state, ['error' => 'unsupported_response_type']);
        }
        $challenge = $param('code_challenge');
        if ('S256' !== $param('code_challenge_method') || 1 !== preg_match('/^[A-Za-z0-9_-]{43}$/', $challenge)) {
            return $this->back($redirectUri, $state, ['error' => 'invalid_request', 'error_description' => 'PKCE (S256) obligatoire.']);
        }

        $user = $this->currentUser();
        $permissions = $this->permissionChecker->permissionsOf($user);
        if ([] === $permissions) {
            return $this->refuse('Ce compte n\'a accès à aucune fonction de la rédaction : il ne peut pas autoriser d\'application.');
        }

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
                return $this->refuse('Le formulaire a expiré. Relancez la connexion depuis Claude.');
            }
            if ('allow' !== $request->request->get('decision')) {
                return $this->back($redirectUri, $state, ['error' => 'access_denied']);
            }

            return $this->back($redirectUri, $state, ['code' => $codes->issue($client, $user, $redirectUri, $challenge)]);
        }

        return $this->render('admin/ai_access/authorize.html.twig', [
            'client' => $client,
            'redirectHost' => (string) parse_url($redirectUri, \PHP_URL_HOST),
            'capabilities' => $this->capabilities($permissions),
            'fields' => [
                'response_type' => 'code',
                'client_id' => $client->getClientId(),
                'redirect_uri' => $redirectUri,
                'code_challenge' => $challenge,
                'code_challenge_method' => 'S256',
                'state' => $state,
                'scope' => $param('scope'),
                'resource' => $param('resource'),
            ],
        ]);
    }

    /**
     * @param list<string> $permissions
     *
     * @return list<string> ce que l'application pourra faire, en clair
     */
    private function capabilities(array $permissions): array
    {
        $has = static fn (string $permission): bool => \in_array($permission, $permissions, true);
        $list = [];

        if ($has('articles.write')) {
            $list[] = 'Lire vos articles, en rédiger et en modifier les brouillons, sous votre signature';
        }
        if ($has('workflow.review') || $has('workflow.proofread')) {
            $list[] = 'Relire ou corriger les articles qui vous sont confiés, les valider ou les renvoyer';
        }
        if ($has('articles.publish_direct') || $has('workflow.proofread') || $has('articles.publish')) {
            $list[] = 'Publier, programmer ou dépublier des articles, dans la limite de vos droits';
        }
        if ($has('comments.moderate')) {
            $list[] = 'Lire les commentaires et les approuver ou les rejeter';
        }
        if ($has('contact.manage')) {
            $list[] = 'Lire les messages « Nous joindre » (noms, e-mails, téléphones) et les qualifier';
        }
        if ([] === $list) {
            $list[] = 'Consulter votre profil ; vos droits actuels ne donnent accès à aucun outil de rédaction';
        }

        return $list;
    }

    /** @param array<string, string> $result */
    private function back(string $redirectUri, string $state, array $result): RedirectResponse
    {
        $issuer = substr(
            $this->generateUrl('ai_oauth_metadata', [], UrlGeneratorInterface::ABSOLUTE_URL),
            0,
            -\strlen('/.well-known/oauth-authorization-server'),
        );
        $query = http_build_query($result + ('' === $state ? [] : ['state' => $state]) + ['iss' => $issuer], '', '&', \PHP_QUERY_RFC3986);

        return new RedirectResponse($redirectUri.(str_contains($redirectUri, '?') ? '&' : '?').$query);
    }

    private function refuse(string $message): Response
    {
        return $this->render('admin/ai_access/authorize_error.html.twig', ['message' => $message], new Response(status: Response::HTTP_BAD_REQUEST));
    }

    private function currentUser(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}
