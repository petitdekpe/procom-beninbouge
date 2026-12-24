<?php

namespace App\Mcp;

use App\Entity\Comment;
use App\Entity\ContactMessage;
use App\Entity\Enum\ActivityAction;
use App\Entity\Enum\CommentStatus;
use App\Entity\Enum\ContactStatus;
use App\Repository\CommentRepository;
use App\Repository\ContactMessageRepository;
use App\Service\ActivityLogger;
use App\Service\ImageUploader;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Les outils que le serveur MCP (App\Controller\Ai\McpController) ouvre aux
 * applications d'IA. L'IA agit toujours au nom de la personne qui l'a
 * autorisée, avec ses permissions, jamais plus :
 * - articles : par l'API de l'application mobile (MobileApiBridge), donc avec
 *   le même circuit Rédaction → Relecture → Correction → Publication ;
 * - modération : commentaires (« comments.moderate ») et messages « Nous
 *   joindre » (« contact.manage »).
 *
 * Aucune suppression définitive : un article ne va qu'à la corbeille, un
 * commentaire n'est que rejeté, un message n'est que qualifié.
 */
final class RedactionTools
{
    private const IMAGE_MAX_BYTES = 5 * 1024 * 1024;
    private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif'];
    private const ACTIONS = ['submit', 'approve_review', 'reject_review', 'publish', 'schedule', 'reject_correction', 'unpublish', 'unschedule', 'archive', 'unarchive'];

    public function __construct(
        private MobileApiBridge $mobileApi,
        private Security $security,
        private EntityManagerInterface $entityManager,
        private CommentRepository $commentRepository,
        private ContactMessageRepository $contactRepository,
        private ActivityLogger $activityLogger,
        private ImageUploader $imageUploader,
        private HttpClientInterface $httpClient,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function definitions(): array
    {
        $id = ['type' => 'integer', 'description' => 'Identifiant de l\'article.'];
        $version = ['type' => 'string', 'description' => 'Champ « version » de l\'article tel que lu juste avant (get_article). Protège des modifications faites entre-temps par quelqu\'un d\'autre.'];
        $fields = [
            'title' => ['type' => 'string', 'description' => 'Titre de l\'article.'],
            'content' => ['type' => 'string', 'description' => 'Texte en HTML simple. Balises admises : p, br, strong, em, u, s, h2, h3, blockquote, ul, ol, li, a (href), img (src, alt). Ni style, ni script, ni classe autre que ql-*.'],
            'categoryId' => ['type' => ['integer', 'null'], 'description' => 'Rubrique (voir get_article_options).'],
            'tagIds' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Mots-clés existants (voir get_article_options). Remplace la liste entière.'],
            'coverImage' => ['type' => 'string', 'description' => 'Image de couverture : chemin rendu par upload_image_from_url (/uploads/images/…). Chaîne vide pour retirer.'],
            'featured' => ['type' => 'boolean', 'description' => 'À la une (permission « articles.publish » requise).'],
            'pinned' => ['type' => 'boolean', 'description' => 'Épinglé (permission « articles.publish » requise).'],
        ];

        return [
            $this->tool('get_profile', 'Profil du compte au nom duquel vous agissez : nom, rôle d\'administrateur, liste des permissions. À appeler en premier pour savoir ce qui est permis.', [], [], true),
            $this->tool('get_editorial_inbox', 'Ce qui attend le compte : articles à relire ou à corriger, brouillons renvoyés, annonces à valider.', [], [], true),
            $this->tool('list_articles', 'Liste des articles, du plus récemment modifié au plus ancien, 20 par page.', [
                'scope' => ['type' => 'string', 'enum' => ['mine', 'review', 'correction', 'all'], 'description' => 'mine : mes articles (par défaut) ; review : en relecture (rédacteur en chef) ; correction : en correction (correcteur) ; all : tous.'],
                'search' => ['type' => 'string', 'description' => 'Recherche dans les titres.'],
                'page' => ['type' => 'integer', 'minimum' => 1],
            ], [], true),
            $this->tool('get_article', 'Article complet : texte HTML, rubrique, mots-clés, statut, « version » à renvoyer pour le modifier, « actions » du circuit ouvertes au compte, « canEdit ».', ['id' => $id], ['id'], true),
            $this->tool('get_article_options', 'Rubriques et mots-clés existants, avec leurs identifiants.', [], [], true),
            $this->tool('create_article', 'Crée un article en BROUILLON, signé du compte connecté. Rien n\'est publié à ce stade : pour publier, appeler ensuite article_action « publish » si cette action figure dans les « actions » renvoyées.', $fields, ['title', 'content']),
            $this->tool('update_article', 'Modifie un article. N\'envoyez que les champs à changer, avec la « version » lue juste avant. Possible seulement si « canEdit » est vrai (dépend de l\'étape du circuit).', ['id' => $id, 'version' => $version] + $fields, ['id', 'version']),
            $this->tool('article_action', 'Fait avancer un article dans le circuit Brouillon → Relecture (rédacteur en chef) → Correction (correcteur) → Publication. Seules les actions listées dans « actions » de l\'article sont possibles. submit : soumettre à la relecture ; approve_review / reject_review : valider ou renvoyer la relecture ; publish : publier maintenant ; schedule : programmer (publishAt) ; reject_correction : renvoyer depuis la correction ; unpublish, unschedule, archive, unarchive. Publier rend l\'article public : ne le faire qu\'à la demande explicite de l\'utilisateur.', [
                'id' => $id,
                'version' => $version,
                'action' => ['type' => 'string', 'enum' => self::ACTIONS],
                'reason' => ['type' => 'string', 'description' => 'Motif, obligatoire pour reject_review et reject_correction.'],
                'publishAt' => ['type' => 'string', 'description' => 'Pour schedule : date ISO 8601 future avec décalage horaire, ex. 2027-01-05T08:00:00+01:00.'],
            ], ['id', 'version', 'action'], false, true),
            $this->tool('trash_article', 'Met un article à la corbeille (récupérable depuis l\'administration). Ne le faire qu\'à la demande explicite de l\'utilisateur.', ['id' => $id], ['id'], false, true),
            $this->tool('upload_image_from_url', 'Télécharge une image publique (JPEG, PNG, WebP ou GIF, 5 Mo au plus) dans la médiathèque du site. Rend son chemin, à utiliser dans coverImage ou dans une balise <img src> du texte.', [
                'url' => ['type' => 'string', 'description' => 'Adresse http(s) de l\'image.'],
            ], ['url']),
            $this->tool('list_comments', 'Commentaires des lecteurs, du plus récent au plus ancien (permission « comments.moderate »).', [
                'status' => ['type' => 'string', 'enum' => ['pending', 'approved', 'rejected'], 'description' => 'pending (par défaut) : en attente de modération.'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
            ], [], true),
            $this->tool('moderate_comment', 'Approuve (publie sous l\'article) ou rejette (masque) un commentaire.', [
                'id' => ['type' => 'integer', 'description' => 'Identifiant du commentaire.'],
                'decision' => ['type' => 'string', 'enum' => ['approve', 'reject']],
            ], ['id', 'decision']),
            $this->tool('list_contact_messages', 'Messages reçus par le formulaire « Nous joindre », du plus récent au plus ancien (permission « contact.manage »). Contiennent des données personnelles : ne les citer qu\'à l\'utilisateur.', [
                'filter' => ['type' => 'string', 'enum' => ['unread', 'all', 'spam'], 'description' => 'unread (par défaut) : non lus hors spam ; all : tous hors spam ; spam.'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
            ], [], true),
            $this->tool('update_contact_message', 'Qualifie un message « Nous joindre » et/ou le marque lu ou non lu. Passer en in_progress ou done le marque lu ; sortir de spam le remet dans la boîte de réception.', [
                'id' => ['type' => 'integer', 'description' => 'Identifiant du message.'],
                'status' => ['type' => 'string', 'enum' => ['new', 'in_progress', 'done', 'spam']],
                'read' => ['type' => 'boolean'],
            ], ['id']),
        ];
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed> le résultat à rendre à l'IA
     *
     * @throws ToolError        refus ou erreur à expliquer à l'IA
     * @throws UnknownToolError outil inexistant
     */
    public function call(string $name, array $args): array
    {
        return match ($name) {
            'get_profile' => $this->mobile('GET', '/me'),
            'get_editorial_inbox' => $this->mobile('GET', '/inbox'),
            'list_articles' => $this->mobile('GET', '/articles', array_filter([
                'scope' => $this->string($args, 'scope') ?? 'mine',
                'q' => $this->string($args, 'search'),
                'page' => $this->int($args, 'page'),
            ], static fn (mixed $value): bool => null !== $value)),
            'get_article' => $this->mobile('GET', '/articles/'.$this->requireInt($args, 'id')),
            'get_article_options' => $this->mobile('GET', '/articles/options'),
            'create_article' => $this->mobile('POST', '/articles', body: ['clientId' => 'ia-'.bin2hex(random_bytes(12))] + $this->articleFields($args)),
            'update_article' => $this->mobile('PUT', '/articles/'.$this->requireInt($args, 'id'), body: ['version' => $this->string($args, 'version')] + $this->articleFields($args)),
            'article_action' => $this->articleAction($args),
            'trash_article' => $this->mobile('DELETE', '/articles/'.$this->requireInt($args, 'id')),
            'upload_image_from_url' => $this->uploadImage((string) $this->string($args, 'url')),
            'list_comments' => $this->listComments($args),
            'moderate_comment' => $this->moderateComment($args),
            'list_contact_messages' => $this->listContactMessages($args),
            'update_contact_message' => $this->updateContactMessage($args),
            default => throw new UnknownToolError(sprintf('Outil inconnu : %s', $name)),
        };
    }

    /**
     * @param array<string, mixed> $properties
     * @param list<string>         $required
     *
     * @return array<string, mixed>
     */
    private function tool(string $name, string $description, array $properties, array $required, bool $readOnly = false, bool $destructive = false): array
    {
        return [
            'name' => $name,
            'description' => $description,
            'inputSchema' => ['type' => 'object', 'properties' => (object) $properties] + ([] === $required ? [] : ['required' => $required]),
            'annotations' => ['readOnlyHint' => $readOnly, 'destructiveHint' => $destructive, 'openWorldHint' => false],
        ];
    }

    /**
     * @param array<string, mixed>      $query
     * @param array<string, mixed>|null $body
     *
     * @return array<string, mixed>
     */
    private function mobile(string $method, string $path, array $query = [], ?array $body = null): array
    {
        $result = $this->mobileApi->call($method, $path, $query, $body);

        if ($result['status'] >= 400) {
            $message = \is_string($result['data']['error'] ?? null) ? $result['data']['error'] : 'Refusé.';
            $details = array_diff_key($result['data'], ['error' => true]);
            throw new ToolError($message, $details);
        }

        return $result['data'];
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private function articleFields(array $args): array
    {
        $fields = array_intersect_key($args, array_flip(['title', 'content', 'categoryId', 'tagIds', 'coverImage', 'featured', 'pinned']));
        if (isset($fields['tagIds']) && !\is_array($fields['tagIds'])) {
            throw new ToolError('tagIds : une liste d\'identifiants est attendue.');
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private function articleAction(array $args): array
    {
        $action = (string) $this->string($args, 'action');
        if (!\in_array($action, self::ACTIONS, true)) {
            throw new ToolError(sprintf('Action inconnue. Possibles : %s.', implode(', ', self::ACTIONS)));
        }

        return $this->mobile('POST', '/articles/'.$this->requireInt($args, 'id').'/actions/'.$action, body: array_filter([
            'version' => $this->string($args, 'version'),
            'reason' => $this->string($args, 'reason'),
            'publishAt' => $this->string($args, 'publishAt'),
        ], static fn (mixed $value): bool => null !== $value));
    }

    /** @return array<string, mixed> */
    private function uploadImage(string $url): array
    {
        if (!$this->security->isGranted('articles.write') && !$this->security->isGranted('media.manage')) {
            throw new ToolError('Votre rôle ne permet pas d\'ajouter des images.');
        }
        if (1 !== preg_match('#^https?://#i', $url)) {
            throw new ToolError('Adresse http(s) attendue.');
        }

        // Jamais d'adresse du réseau interne : l'IA ne doit pas pouvoir sonder le serveur.
        $client = new NoPrivateNetworkHttpClient($this->httpClient);
        $path = (string) tempnam(sys_get_temp_dir(), 'bbia');

        try {
            $response = $client->request('GET', $url, ['timeout' => 15, 'max_redirects' => 3, 'headers' => ['Accept' => 'image/*']]);
            if (200 !== $response->getStatusCode()) {
                throw new ToolError(sprintf('Téléchargement refusé par le site distant (code %d).', $response->getStatusCode()));
            }
            if ((int) ($response->getHeaders(false)['content-length'][0] ?? 0) > self::IMAGE_MAX_BYTES) {
                throw new ToolError('Image trop lourde (5 Mo au plus).');
            }

            $handle = fopen($path, 'wb');
            $size = 0;
            foreach ($client->stream($response) as $chunk) {
                $data = $chunk->getContent();
                $size += \strlen($data);
                if ($size > self::IMAGE_MAX_BYTES) {
                    $response->cancel();
                    fclose($handle);
                    throw new ToolError('Image trop lourde (5 Mo au plus).');
                }
                fwrite($handle, $data);
            }
            fclose($handle);

            $mime = (string) (new \finfo(\FILEINFO_MIME_TYPE))->file($path);
            if (!\in_array($mime, self::IMAGE_TYPES, true)) {
                throw new ToolError('Ce fichier n\'est pas une image JPEG, PNG, WebP ou GIF.');
            }

            $name = basename((string) parse_url($url, \PHP_URL_PATH)) ?: 'image';

            return ['url' => $this->imageUploader->upload(new UploadedFile($path, $name, $mime, null, true))];
        } catch (HttpClientException $e) {
            throw new ToolError('Téléchargement impossible : '.$e->getMessage());
        } catch (FileException $e) {
            throw new ToolError($e->getMessage());
        } finally {
            if (is_file($path)) {
                @unlink($path);
            }
        }
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private function listComments(array $args): array
    {
        $this->require('comments.moderate', 'modérer les commentaires');

        $status = CommentStatus::tryFrom((string) ($this->string($args, 'status') ?? 'pending')) ?? throw new ToolError('Statut inconnu : pending, approved ou rejected.');
        $limit = min(100, max(1, $this->int($args, 'limit') ?? 30));
        $comments = $this->commentRepository->findByStatus($status);

        return [
            'total' => \count($comments),
            'items' => array_map(static fn (Comment $comment): array => [
                'id' => $comment->getId(),
                'status' => $comment->getStatus()->value,
                'author' => $comment->getAuthorName(),
                'content' => $comment->getContent(),
                'createdAt' => $comment->getCreatedAt()?->format(\DateTimeInterface::ATOM),
                'article' => null === $comment->getArticle() ? null : [
                    'id' => $comment->getArticle()->getId(),
                    'title' => $comment->getArticle()->getTitle(),
                ],
            ], \array_slice($comments, 0, $limit)),
        ];
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private function moderateComment(array $args): array
    {
        $this->require('comments.moderate', 'modérer les commentaires');

        $comment = $this->commentRepository->find($this->requireInt($args, 'id')) ?? throw new ToolError('Commentaire introuvable.');
        $status = match ($this->string($args, 'decision')) {
            'approve' => CommentStatus::Approved,
            'reject' => CommentStatus::Rejected,
            default => throw new ToolError('decision : approve ou reject.'),
        };

        $comment->setStatus($status);
        $this->entityManager->flush();
        $this->activityLogger->log(ActivityAction::Moderation, 'Comment', (int) $comment->getId(), 'status='.$status->value.' via=ia');

        return ['ok' => true, 'id' => $comment->getId(), 'status' => $status->value];
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private function listContactMessages(array $args): array
    {
        $this->require('contact.manage', 'lire les messages de contact');

        $view = match ($this->string($args, 'filter') ?? 'unread') {
            'all' => ContactMessageRepository::VIEW_ALL,
            'spam' => ContactMessageRepository::VIEW_SPAM,
            'unread' => ContactMessageRepository::VIEW_UNREAD,
            default => throw new ToolError('filter : unread, all ou spam.'),
        };
        $limit = min(50, max(1, $this->int($args, 'limit') ?? 20));
        $messages = $this->contactRepository->findForAdmin($view);

        return [
            'total' => \count($messages),
            'items' => array_map($this->contactMessage(...), \array_slice($messages, 0, $limit)),
        ];
    }

    /**
     * @param array<string, mixed> $args
     *
     * @return array<string, mixed>
     */
    private function updateContactMessage(array $args): array
    {
        $this->require('contact.manage', 'qualifier les messages de contact');

        $message = $this->contactRepository->find($this->requireInt($args, 'id')) ?? throw new ToolError('Message introuvable.');

        if (null !== $this->string($args, 'status')) {
            $status = ContactStatus::tryFrom((string) $this->string($args, 'status')) ?? throw new ToolError('status : new, in_progress, done ou spam.');
            $message->setStatus($status);
            if (\in_array($status, [ContactStatus::InProgress, ContactStatus::Done], true)) {
                $message->setIsRead(true);
            }
        }
        if (\array_key_exists('read', $args)) {
            $message->setIsRead((bool) $args['read']);
        }
        $this->entityManager->flush();

        return ['ok' => true, 'message' => $this->contactMessage($message)];
    }

    /** @return array<string, mixed> */
    private function contactMessage(ContactMessage $message): array
    {
        return [
            'id' => $message->getId(),
            'status' => $message->getStatus()->value,
            'read' => $message->isRead(),
            'fullName' => $message->getFullName(),
            'email' => $message->getEmail(),
            'phone' => $message->getPhone(),
            'subject' => $message->getSubject()?->label(),
            'message' => $message->getMessage(),
            'spamReasons' => $message->getSpamReasons(),
            'createdAt' => $message->getCreatedAt()?->format(\DateTimeInterface::ATOM),
        ];
    }

    private function require(string $permission, string $what): void
    {
        if (!$this->security->isGranted($permission)) {
            throw new ToolError(sprintf('Votre rôle ne permet pas de %s (permission « %s »).', $what, $permission));
        }
    }

    /** @param array<string, mixed> $args */
    private function string(array $args, string $key): ?string
    {
        $value = $args[$key] ?? null;

        return \is_scalar($value) ? (string) $value : null;
    }

    /** @param array<string, mixed> $args */
    private function int(array $args, string $key): ?int
    {
        $value = $args[$key] ?? null;

        return \is_int($value) || (\is_string($value) && ctype_digit($value)) ? (int) $value : null;
    }

    /** @param array<string, mixed> $args */
    private function requireInt(array $args, string $key): int
    {
        return $this->int($args, $key) ?? throw new ToolError(sprintf('%s : un entier est attendu.', $key));
    }
}
