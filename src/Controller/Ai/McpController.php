<?php

namespace App\Controller\Ai;

use App\Entity\User;
use App\Mcp\RedactionTools;
use App\Mcp\ToolError;
use App\Mcp\UnknownToolError;
use App\Security\PermissionChecker;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * Serveur MCP (Model Context Protocol) du site, transport « Streamable HTTP »
 * sans flux SSE : chaque message JSON-RPC reçu en POST obtient sa réponse
 * en JSON. C'est l'adresse à donner à Claude comme connecteur personnalisé.
 *
 * Authentification : jeton OAuth (pare-feu « mcp », App\Security\Ai\AiTokenHandler),
 * délivré après accord d'une personne de la rédaction. Les outils sont ceux
 * d'App\Mcp\RedactionTools.
 */
final class McpController extends AbstractController
{
    private const PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    public function __construct(
        private RedactionTools $tools,
        private PermissionChecker $permissionChecker,
        private LoggerInterface $logger,
    ) {
    }

    #[Route('/mcp', name: 'ai_mcp', methods: ['GET', 'POST', 'DELETE'])]
    public function __invoke(Request $request): Response
    {
        // Pas de flux d'événements ni de session côté serveur : POST seulement.
        if (!$request->isMethod('POST')) {
            return new Response('', Response::HTTP_METHOD_NOT_ALLOWED, ['Allow' => 'POST']);
        }

        try {
            $payload = json_decode($request->getContent(), true, 64, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return new JsonResponse($this->failure(null, -32700, 'JSON invalide.'));
        }

        // Lot de messages (version 2025-03-26 du protocole) ou message seul.
        if (\is_array($payload) && array_is_list($payload) && [] !== $payload) {
            $responses = array_values(array_filter(array_map($this->handle(...), $payload)));

            return [] === $responses ? new Response('', Response::HTTP_ACCEPTED) : new JsonResponse($responses);
        }

        $response = $this->handle($payload);

        return null === $response ? new Response('', Response::HTTP_ACCEPTED) : new JsonResponse($response);
    }

    /** @return array<string, mixed>|null la réponse, ou null pour une notification */
    private function handle(mixed $message): ?array
    {
        if (!\is_array($message) || '2.0' !== ($message['jsonrpc'] ?? null) || !\is_string($message['method'] ?? null)) {
            // Réponse d'un client à une requête du serveur (on n'en envoie pas) : ignorée.
            if (\is_array($message) && \array_key_exists('id', $message) && (\array_key_exists('result', $message) || \array_key_exists('error', $message))) {
                return null;
            }

            return $this->failure(\is_array($message) ? ($message['id'] ?? null) : null, -32600, 'Requête JSON-RPC invalide.');
        }

        $isNotification = !\array_key_exists('id', $message);
        $id = $message['id'] ?? null;
        $params = \is_array($message['params'] ?? null) ? $message['params'] : [];

        try {
            $result = match ($message['method']) {
                'initialize' => $this->initialize($params),
                'ping' => new \stdClass(),
                'tools/list' => ['tools' => $this->tools->definitions()],
                'tools/call' => $this->callTool($params),
                'resources/list' => ['resources' => []],
                'resources/templates/list' => ['resourceTemplates' => []],
                'prompts/list' => ['prompts' => []],
                default => $isNotification ? null : throw new \BadMethodCallException($message['method']),
            };
        } catch (\BadMethodCallException $e) {
            return $this->failure($id, -32601, sprintf('Méthode inconnue : %s', $e->getMessage()));
        } catch (UnknownToolError $e) {
            return $this->failure($id, -32602, $e->getMessage());
        }

        return $isNotification ? null : ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function initialize(array $params): array
    {
        $requested = $params['protocolVersion'] ?? null;
        $user = $this->getUser();
        $name = $user instanceof User ? $user->getDisplayName() : null;

        return [
            'protocolVersion' => \in_array($requested, self::PROTOCOL_VERSIONS, true) ? $requested : self::PROTOCOL_VERSIONS[1],
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => ['name' => 'benin-bouge', 'title' => 'Bénin Bouge, espace rédaction', 'version' => '1.0.0'],
            'instructions' => implode("\n", [
                'Bénin Bouge est un média en ligne béninois. Vous agissez au nom de '.($name ?? 'la personne connectée').', avec ses permissions (get_profile), et tout ce que vous faites paraît sous sa signature.',
                'Circuit d\'un article : brouillon (auteur) → relecture (rédacteur en chef) → correction (correcteur) → publication. create_article crée toujours un brouillon ; article_action le fait avancer, dans la limite des « actions » rendues par get_article.',
                'Pour publier un article au nom de l\'utilisateur quand il le demande : create_article, puis article_action « publish » (ou « schedule » avec publishAt) si cette action figure dans les « actions » du brouillon. C\'est le cas pour un administrateur ou un compte autorisé à publier directement ; sinon, soumettez-le (« submit ») et dites-le à l\'utilisateur.',
                'Avant de rédiger, lisez get_article_options pour choisir une rubrique et des mots-clés existants. Écrivez en français, en HTML simple (paragraphes <p>, intertitres <h2>/<h3>, listes, liens).',
                'Pour modifier ou faire avancer un article, relisez-le (get_article) et renvoyez sa « version » ; si elle a changé entre-temps, relisez-le de nouveau.',
                'Ne publiez, ne programmez, ne dépubliez et ne mettez à la corbeille qu\'à la demande explicite de l\'utilisateur. Les messages de contact contiennent des données personnelles : ne les transmettez à personne d\'autre.',
            ]),
        ];
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function callTool(array $params): array
    {
        $name = \is_string($params['name'] ?? null) ? $params['name'] : '';
        $arguments = \is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        $user = $this->getUser();
        if (!$user instanceof User || [] === $this->permissionChecker->permissionsOf($user)) {
            return $this->toolResult(['error' => 'Ce compte n\'a plus accès à aucune fonction de la rédaction.'], true);
        }

        try {
            return $this->toolResult($this->tools->call($name, $arguments), false);
        } catch (ToolError $e) {
            return $this->toolResult(['error' => $e->getMessage()] + $e->getDetails(), true);
        } catch (AccessDeniedException) {
            return $this->toolResult(['error' => 'Votre rôle ne permet pas cette action.'], true);
        } catch (HttpExceptionInterface $e) {
            return $this->toolResult(['error' => $e->getMessage() ?: 'Demande refusée.'], true);
        } catch (UnknownToolError $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->logger->error('Outil MCP {tool} en échec : {message}', ['tool' => $name, 'message' => $e->getMessage(), 'exception' => $e]);

            return $this->toolResult(['error' => 'Erreur interne du site. Réessayez ou passez par l\'administration.'], true);
        }
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function toolResult(array $data, bool $isError): array
    {
        $text = (string) json_encode($data, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE);

        return ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $isError];
    }

    /** @return array<string, mixed> */
    private function failure(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => \is_string($id) || \is_int($id) ? $id : null, 'error' => ['code' => $code, 'message' => $message]];
    }
}
