<?php

namespace App\Command;

use App\Entity\Article;
use App\Entity\Carousel;
use App\Entity\Category;
use App\Entity\CouncilMeeting;
use App\Entity\Dossier;
use App\Entity\Page;
use App\Entity\Recap;
use App\Service\SeoMetadataGenerator;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Recalcule les titres et descriptions SEO produits automatiquement par
 * l'ancienne règle, qui coupait au milieu d'un mot (« le 22 décembre 202… »).
 *
 * Une valeur n'est reprise que si elle est exactement ce que l'ancienne
 * règle aurait tiré de la source : un titre ou une description écrits à la
 * main ne sont jamais touchés. L'écriture passe par une requête SQL directe
 * pour ne pas changer la date de modification des contenus.
 */
#[AsCommand(name: 'app:seo:refresh-meta', description: 'Recoupe sur un mot entier les titres et descriptions SEO générés automatiquement.')]
final class RefreshSeoMetaCommand extends Command
{
    private const OLD_TITLE_LENGTH = 60;
    private const OLD_DESCRIPTION_LENGTH = 160;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private SeoMetadataGenerator $seo,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Compter sans rien enregistrer');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');

        // Pour chaque type : le titre, puis la source de la description,
        // telles que les prenait l'ancienne génération automatique.
        $types = [
            Article::class => [static fn (Article $a) => $a->getTitle(), static fn (Article $a) => $a->getContent()],
            Carousel::class => [static fn (Carousel $c) => $c->getTitle(), static fn (Carousel $c) => $c->getContent() ? html_entity_decode($c->getContent(), \ENT_QUOTES | \ENT_HTML5) : $c->getTitle()],
            Recap::class => [static fn (Recap $r) => $r->getTitle(), static fn (Recap $r) => $r->getContent()],
            Page::class => [static fn (Page $p) => $p->getTitle(), static fn (Page $p) => $p->getContent()],
            Category::class => [static fn (Category $c) => $c->getName(), static fn (Category $c) => $c->getDescription() ?: $c->getName()],
            Dossier::class => [static fn (Dossier $d) => $d->getTitle(), static fn (Dossier $d) => $d->getDescription() ?: $d->getTitle()],
            CouncilMeeting::class => [static fn (CouncilMeeting $c) => $c->getTitle(), static fn (CouncilMeeting $c) => $c->getVisibleSummary() ?: $c->getTitle()],
        ];

        // Les articles à la corbeille aussi : ils peuvent en sortir.
        $filters = $this->entityManager->getFilters();
        $disabled = [];
        foreach (array_keys($filters->getEnabledFilters()) as $name) {
            $filters->disable($name);
            $disabled[] = $name;
        }

        $rows = [];
        try {
            foreach ($types as $class => [$titleOf, $sourceOf]) {
                $metadata = $this->entityManager->getClassMetadata($class);
                $table = $metadata->getTableName();
                $titleColumn = $metadata->getColumnName('metaTitle');
                $descriptionColumn = $metadata->getColumnName('metaDescription');
                $connection = $this->entityManager->getConnection();
                $changed = 0;

                $query = $this->entityManager->createQuery(sprintf('SELECT e FROM %s e', $class));
                foreach ($query->toIterable() as $entity) {
                    $updates = [];

                    $title = (string) $titleOf($entity);
                    $metaTitle = $entity->getMetaTitle();
                    if (null !== $metaTitle && '' !== $title && $metaTitle === self::oldTruncate(trim($title), self::OLD_TITLE_LENGTH)) {
                        $fresh = $this->seo->metaTitle($title);
                        if ($fresh !== $metaTitle) {
                            $updates[$titleColumn] = $fresh;
                        }
                    }

                    $source = (string) $sourceOf($entity);
                    $metaDescription = $entity->getMetaDescription();
                    if (null !== $metaDescription && '' !== $source && $metaDescription === self::oldTruncate(self::oldPlain($source), self::OLD_DESCRIPTION_LENGTH)) {
                        $fresh = $this->seo->metaDescription($source);
                        if ($fresh !== $metaDescription) {
                            $updates[$descriptionColumn] = $fresh;
                        }
                    }

                    if ([] !== $updates) {
                        ++$changed;
                        if (!$dryRun) {
                            $connection->update($table, $updates, ['id' => $entity->getId()]);
                        }
                    }

                    $this->entityManager->detach($entity);
                }

                $rows[] = [(new \ReflectionClass($class))->getShortName(), $changed];
            }
        } finally {
            foreach ($disabled as $name) {
                $filters->enable($name);
            }
        }

        $io->table(['Contenu', $dryRun ? 'À recouper' : 'Recoupés'], $rows);
        $io->success($dryRun ? 'Simulation : rien n\'a été enregistré.' : 'Titres et descriptions mis à jour.');

        return Command::SUCCESS;
    }

    /** La coupe d'avant : au caractère près, même au milieu d'un mot. */
    private static function oldTruncate(string $text, int $maxLength): string
    {
        if (mb_strlen($text) <= $maxLength) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, $maxLength - 1)).'…';
    }

    private static function oldPlain(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', strip_tags($text)));
    }
}
