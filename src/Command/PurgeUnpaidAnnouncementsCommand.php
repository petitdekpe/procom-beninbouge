<?php

namespace App\Command;

use App\Repository\AnnouncementRepository;
use App\Service\DocumentUploader;
use App\Service\ImageUploader;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Supprime les annonces déposées mais jamais payées (paiement abandonné ou
 * refusé), avec leur image et leur document : le formulaire public enregistre
 * l'annonce et téléverse les fichiers avant le paiement, donc sans ce
 * nettoyage ils s'accumulent indéfiniment. Une annonce qui a été payée n'est
 * jamais touchée (paidAt renseigné). À lancer chaque jour (cron / Planificateur
 * de tâches).
 */
#[AsCommand(
    name: 'app:announcements:purge-unpaid',
    description: 'Supprime les annonces jamais payées après un délai (7 jours par défaut), fichiers compris',
)]
final class PurgeUnpaidAnnouncementsCommand extends Command
{
    public function __construct(
        private AnnouncementRepository $announcementRepository,
        private ImageUploader $imageUploader,
        private DocumentUploader $documentUploader,
        private EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('days', null, InputOption::VALUE_REQUIRED, 'Délai en jours après le dépôt', '7')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Liste les annonces concernées sans rien supprimer');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $days = max(1, (int) $input->getOption('days'));
        $dryRun = (bool) $input->getOption('dry-run');

        $announcements = $this->announcementRepository->findAbandonedUnpaid(new \DateTimeImmutable(sprintf('-%d days', $days)));
        if ([] === $announcements) {
            $io->writeln('Aucune annonce impayée à supprimer.');

            return Command::SUCCESS;
        }

        foreach ($announcements as $announcement) {
            $io->writeln(sprintf('%s%s : « %s » déposée le %s.', $dryRun ? '[simulation] ' : 'Supprimée ', $announcement->getReference(), $announcement->getTitle(), $announcement->getCreatedAt()->format('d/m/Y')));
            if ($dryRun) {
                continue;
            }

            $this->imageUploader->remove($announcement->getImage());
            $this->documentUploader->remove($announcement->getDocument());
            $this->entityManager->remove($announcement);
        }

        $this->entityManager->flush();
        $io->success(sprintf('%d annonce(s) %s.', \count($announcements), $dryRun ? 'concernée(s), rien supprimé' : 'supprimée(s)'));

        return Command::SUCCESS;
    }
}
