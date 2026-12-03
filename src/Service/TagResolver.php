<?php

namespace App\Service;

use App\Entity\Tag;
use App\Repository\TagRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Transforme une saisie libre (« Fespaco, Cinéma ; #Culture ») en tags : un
 * tag dont le slug existe déjà est réutilisé (« Musique », « musique » et
 * « MUSIQUE » désignent le même), les autres sont créés. Sert à la création
 * de tags « à la volée » depuis le formulaire d'article.
 *
 * Les tags créés sont persistés mais pas flushés : l'appelant enregistre
 * l'article, et le flush emporte les deux d'un coup.
 */
final class TagResolver
{
    public const NAME_MAX_LENGTH = 50;
    public const SLUG_MAX_LENGTH = 60;

    public function __construct(
        private TagRepository $tagRepository,
        private EntityManagerInterface $entityManager,
        private SeoMetadataGenerator $seo,
    ) {
    }

    /**
     * Noms propres (sans « # », espaces réduits, sans doublon), dans l'ordre
     * de saisie. Séparateurs : virgule, point-virgule, retour à la ligne.
     *
     * @return list<string>
     */
    public static function parseNames(?string $raw): array
    {
        if (null === $raw || '' === trim($raw)) {
            return [];
        }

        $names = [];
        foreach (preg_split('/[,;\r\n]+/', $raw) ?: [] as $part) {
            $name = trim((string) preg_replace('/\s+/u', ' ', ltrim(trim($part), '#')));
            if ('' !== $name) {
                $names[mb_strtolower($name)] ??= $name;
            }
        }

        return array_values($names);
    }

    /**
     * Message d'erreur à afficher pour cette saisie, ou null si elle est valide.
     */
    public function validate(?string $raw): ?string
    {
        foreach (self::parseNames($raw) as $name) {
            if (mb_strlen($name) > self::NAME_MAX_LENGTH) {
                return sprintf('Le tag « %s » est trop long (%d caractères maximum).', $name, self::NAME_MAX_LENGTH);
            }

            $slug = $this->seo->slugify($name);
            if ('' === $slug || \strlen($slug) > self::SLUG_MAX_LENGTH) {
                return sprintf('Le tag « %s » n\'est pas utilisable : utilisez des lettres ou des chiffres, sans excès de symboles.', $name);
            }
        }

        return null;
    }

    /**
     * @return list<Tag> les tags correspondant à la saisie, existants ou tout juste créés
     */
    public function resolve(?string $raw): array
    {
        $tags = [];
        foreach (self::parseNames($raw) as $name) {
            $slug = $this->seo->slugify($name);
            if ('' === $slug) {
                continue;
            }

            $tags[$slug] ??= $this->tagRepository->findBySlug($slug) ?? $this->create($name, $slug);
        }

        return array_values($tags);
    }

    private function create(string $name, string $slug): Tag
    {
        $tag = (new Tag())->setName($name)->setSlug($slug);
        $this->entityManager->persist($tag);

        return $tag;
    }
}
