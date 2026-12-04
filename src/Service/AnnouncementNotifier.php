<?php

namespace App\Service;

use App\Entity\Announcement;
use App\Repository\AdEventRepository;
use App\Repository\SiteSettingsRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

/**
 * Les e-mails de l'annonceur, qui n'a pas de compte : le paiement est bien
 * reçu, l'annonce est validée ou refusée, elle se termine bientôt. Chacun
 * rappelle le lien de suivi secret, le seul accès de l'annonceur à son
 * annonce et à ses statistiques.
 *
 * Envoi direct (pas de file Messenger), comme App\Service\TemporaryPasswordMailer :
 * il n'y a pas de worker garanti. Un e-mail qui ne part pas ne doit jamais
 * faire échouer l'action qui le déclenche (paiement, validation) : l'erreur
 * est journalisée et le suivi en ligne reste la source de vérité.
 */
final class AnnouncementNotifier
{
    public function __construct(
        private TransportInterface $transport,
        private SiteSettingsRepository $siteSettingsRepository,
        private AdEventRepository $adEventRepository,
        private UrlGeneratorInterface $urlGenerator,
        private Environment $twig,
        private LoggerInterface $logger,
    ) {
    }

    public function paymentReceived(Announcement $announcement): void
    {
        $deadline = $announcement->getReviewDeadline();

        $this->send($announcement, sprintf('Paiement reçu pour votre annonce %s', $announcement->getReference()), [
            sprintf('Nous avons bien reçu votre paiement de %s FCFA pour l\'annonce « %s ».', number_format($announcement->getAmount(), 0, ',', ' '), $announcement->getTitle()),
            sprintf(
                'La rédaction la relit et vous répond au plus tard le %s. L\'affichage de %d jours commencera à la validation.',
                $deadline ? $deadline->format('d/m/Y à H:i') : sprintf('dans les %d heures', Announcement::REVIEW_DELAY_HOURS),
                $announcement->getDurationDays(),
            ),
        ], 'Suivre mon annonce', $this->trackUrl($announcement));
    }

    public function approved(Announcement $announcement): void
    {
        $this->send($announcement, sprintf('Votre annonce %s est en ligne', $announcement->getReference()), [
            sprintf('Bonne nouvelle : l\'annonce « %s » a été validée par la rédaction.', $announcement->getTitle()),
            sprintf('Elle est affichée jusqu\'au %s. Vous pouvez suivre ses vues et ses clics sur votre page de suivi.', $announcement->getEndsAt()?->format('d/m/Y à H:i')),
        ], 'Suivre mon annonce', $this->trackUrl($announcement));
    }

    public function rejected(Announcement $announcement): void
    {
        $this->send($announcement, sprintf('Votre annonce %s n\'a pas pu être publiée', $announcement->getReference()), [
            sprintf('La rédaction n\'a pas pu publier l\'annonce « %s ».', $announcement->getTitle()),
            'Motif indiqué : '.$announcement->getRejectionReason(),
            sprintf('Pour toute question, y compris sur un paiement déjà effectué, répondez-nous en citant la référence %s : nous vous indiquerons la suite.', $announcement->getReference()),
        ], 'Voir le détail', $this->trackUrl($announcement));
    }

    /** Rappel envoyé une fois, avant la fin : les résultats à ce jour et un lien pour renouveler. */
    public function expiringSoon(Announcement $announcement): void
    {
        $stats = $this->adEventRepository->statsByAnnouncement(null, $announcement->getId())[$announcement->getId()] ?? null;

        $this->send($announcement, sprintf('Votre annonce %s se termine bientôt', $announcement->getReference()), [
            sprintf('L\'annonce « %s » sera retirée le %s.', $announcement->getTitle(), $announcement->getEndsAt()?->format('d/m/Y à H:i')),
            null === $stats
                ? 'Pour la prolonger ou en publier une nouvelle, utilisez le bouton ci-dessous.'
                : sprintf(
                    'Résultats à ce jour : %d vue%s de votre annonce, %d clic%s sur vos liens de contact ou de candidature. Pour la prolonger ou en publier une nouvelle, utilisez le bouton ci-dessous.',
                    $stats['views'],
                    $stats['views'] > 1 ? 's' : '',
                    $stats['actions'],
                    $stats['actions'] > 1 ? 's' : '',
                ),
        ], 'Publier une nouvelle annonce', $this->urlGenerator->generate('app_announcement_submit', [], UrlGeneratorInterface::ABSOLUTE_URL), $this->trackUrl($announcement));
    }

    private function trackUrl(Announcement $announcement): string
    {
        return $this->urlGenerator->generate('app_announcement_track', ['token' => $announcement->getTrackingToken()], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /**
     * @param list<string> $paragraphs
     */
    private function send(Announcement $announcement, string $subject, array $paragraphs, string $buttonLabel, string $buttonUrl, ?string $trackUrl = null): void
    {
        $to = $announcement->getContactEmail();
        // Annonce déposée par la rédaction : pas de coordonnées obligatoires, donc pas toujours d'e-mail.
        if (null === $to || '' === $to) {
            return;
        }

        $settings = $this->siteSettingsRepository->getSettings();
        $siteName = $settings->getSiteName() ?: 'Bénin Bouge';
        $context = [
            'siteName' => $siteName,
            'name' => $announcement->getContactName(),
            'paragraphs' => $paragraphs,
            'buttonLabel' => $buttonLabel,
            'buttonUrl' => $buttonUrl,
            'trackUrl' => $trackUrl ?? $buttonUrl,
            'reference' => $announcement->getReference(),
        ];

        try {
            $email = (new Email())
                ->from(new Address($settings->getEmailFromAddress() ?: 'no-reply@beninbouge.com', $settings->getEmailFromName() ?: $siteName))
                ->to(new Address($to, (string) $announcement->getContactName()))
                ->subject($subject)
                ->html($this->twig->render('email/announcement.html.twig', $context))
                ->text($this->twig->render('email/announcement.txt.twig', $context));

            $this->transport->send($email);
        } catch (TransportExceptionInterface|\Throwable $e) {
            $this->logger->error('E-mail d\'annonce non envoyé.', ['reference' => $announcement->getReference(), 'subject' => $subject, 'exception' => $e]);
        }
    }
}
