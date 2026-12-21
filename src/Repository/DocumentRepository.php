<?php

namespace App\Repository;

use App\Entity\Document;
use App\Entity\Enum\ArticleStatus;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Document>
 */
class DocumentRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Document::class);
    }

    /**
     * Les documents montrables sur la page publique « Documenthèque » : ceux
     * qui ne sont rattachés à rien, et ceux rattachés à au moins un article ou
     * conseil publié. Un fichier qui n'accompagne que des brouillons ou des
     * articles à la corbeille reste caché. En SQL pour voir aussi la
     * corbeille, que le filtre soft_delete masquerait (le document
     * paraîtrait alors rattaché à rien).
     *
     * @return list<Document>
     */
    public function findPublic(): array
    {
        $hidden = $this->hiddenIds();

        // Articles chargés d'un coup : la page en a besoin pour chaque document.
        $query = $this->createQueryBuilder('d')
            ->leftJoin('d.articles', 'a')
            ->addSelect('a')
            ->orderBy('d.createdAt', 'DESC');
        if ([] !== $hidden) {
            $query->andWhere('d.id NOT IN (:hidden)')->setParameter('hidden', $hidden);
        }

        return $query->getQuery()->getResult();
    }

    /**
     * Le document public dont le slug commence par $prefix, s'il est le seul :
     * sert à rattraper un lien tronqué (« /documents/nouvelle-loi-sur-le- »).
     * Un document caché (voir findPublic()) n'est jamais proposé.
     */
    public function findPublicBySlugPrefix(string $prefix): ?Document
    {
        if ('' === $prefix) {
            return null;
        }

        $query = $this->createQueryBuilder('d')
            ->where('d.slug LIKE :prefix')
            ->setParameter('prefix', addcslashes($prefix, '%_\\').'%')
            ->setMaxResults(2);
        $hidden = $this->hiddenIds();
        if ([] !== $hidden) {
            $query->andWhere('d.id NOT IN (:hidden)')->setParameter('hidden', $hidden);
        }
        $matches = $query->getQuery()->getResult();

        return 1 === \count($matches) ? $matches[0] : null;
    }

    /**
     * Identifiants des documents cachés au public (voir findPublic()).
     *
     * @return list<int>
     */
    private function hiddenIds(): array
    {
        return $this->getEntityManager()->getConnection()->fetchFirstColumn(<<<'SQL'
            SELECT d.id FROM document d
            WHERE (
                EXISTS (SELECT 1 FROM article_document ad WHERE ad.document_id = d.id)
                OR EXISTS (SELECT 1 FROM council_meeting c WHERE c.decisions_id = d.id OR c.report_id = d.id)
            )
            AND NOT EXISTS (
                SELECT 1 FROM article_document ad INNER JOIN article a ON a.id = ad.article_id
                WHERE ad.document_id = d.id AND a.status = :published AND a.deleted_at IS NULL
            )
            AND NOT EXISTS (
                SELECT 1 FROM council_meeting c
                WHERE (c.decisions_id = d.id OR c.report_id = d.id) AND c.status = :published
            )
            SQL, ['published' => ArticleStatus::Published->value]);
    }

    /**
     * Incrémente le compteur en une seule requête UPDATE, sans charger ni
     * flusher l'entité (appelé à chaque téléchargement public).
     */
    public function incrementDownloadCount(Document $document): void
    {
        $this->createQueryBuilder('d')
            ->update()
            ->set('d.downloadCount', 'd.downloadCount + 1')
            ->where('d.id = :id')
            ->setParameter('id', $document->getId())
            ->getQuery()
            ->execute();
    }
}
