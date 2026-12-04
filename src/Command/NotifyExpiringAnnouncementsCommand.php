<?php

namespace App\Command;

use App\Repository\AnnouncementRepository;
use App\Service\AnnouncementNotifier;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Prévient l'annonceur, une seule fois, que son annonce se termine bientôt,
 * avec ses résultats à ce jour et un lien pour en publier une nouvelle.
 * À lancer régulièrement (cron / Planificateur de tâches), par exemple toutes
 * les heures : l'e-mail part dans les 48 h qui précèdent la fin.
 */
#[AsCommand(
    name: 'app:announcements:notify-expiring',
    description: 'Envoie aux annonceurs le rappel « votre annonce se termine bientôt » (une seule fois par annonce)',
)]
final class NotifyExpiringAnnouncementsCommand extends Command
{
    public function __construct(
        private AnnouncementRepository $announcementRepository,
        private AnnouncementNotifier $notifier,
        private EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('hours', null, InputOption::VALUE_REQUIRED, 'Prévenir les annonceurs dont l\'annonce se termine dans ce nombre d\'heures', '48');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $hours = max(1, (int) $input->getOption('hours'));
        $now = new \DateTimeImmutable();

        $announcements = $this->announcementRepository->findExpiringSoon($now->modify(sprintf('+%d hours', $hours)));
        if ([] === $announcements) {
            $io->writeln('Aucune annonce à signaler.');

            return Command::SUCCESS;
        }

        foreach ($announcements as $announcement) {
            $this->notifier->expiringSoon($announcement);
            // Marquée même si l'envoi échoue (l'erreur est journalisée) : pas de boucle d'e-mails répétés.
            $announcement->markExpiryNoticeSent($now);
            $io->writeln(sprintf('Rappel envoyé : %s (fin le %s).', $announcement->getReference(), $announcement->getEndsAt()?->format('d/m/Y H:i')));
        }

        $this->entityManager->flush();
        $io->success(sprintf('%d rappel(s) envoyé(s).', \count($announcements)));

        return Command::SUCCESS;
    }
}
