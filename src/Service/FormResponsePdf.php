<?php

namespace App\Service;

use App\Entity\Enum\ContactStatus;
use App\Entity\OnePage;
use App\Entity\OnePageSubmission;
use Dompdf\Dompdf;
use Dompdf\Options;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Twig\Environment;

/**
 * Réponses au formulaire d'une one-page en PDF, au style du back-office (même
 * habillage que RegieReportPdf). L'orientation suit la largeur du tableau :
 * portrait tant qu'il tient dans une page A4, paysage sinon. Les polices sont
 * celles de l'admin (resources/fonts/), en TTF car dompdf ne lit ni le WOFF2
 * ni les polices variables.
 */
final class FormResponsePdf
{
    /** Largeur utile d'un A4 portrait, en pt (595 moins deux marges de 32). */
    private const PORTRAIT_WIDTH = 531;

    /** Largeur approximative d'un caractère à 9,5 pt, et gouttière d'une colonne, en pt. */
    private const CHAR_WIDTH = 4.9;
    private const CELL_PADDING = 12;

    /** Au-delà, une colonne est supposée passer à la ligne : elle ne pèse pas davantage. */
    private const MAX_COLUMN_CHARS = 36;

    public function __construct(
        private Environment $twig,
        #[Autowire('%kernel.project_dir%')]
        private string $projectDir,
        #[Autowire('%kernel.cache_dir%/dompdf')]
        private string $cacheDir,
    ) {
    }

    /**
     * @param array<string, string>   $columns     nom du champ => titre de colonne
     * @param list<OnePageSubmission> $submissions
     */
    public function render(OnePage $page, array $columns, array $submissions, ?ContactStatus $status, \DateTimeImmutable $generatedAt): string
    {
        (new Filesystem())->mkdir($this->cacheDir);

        $landscape = $this->isLandscape($columns, $submissions);

        $options = (new Options())
            ->setChroot($this->projectDir.'/resources/fonts')
            ->setFontDir($this->cacheDir)
            ->setFontCache($this->cacheDir)
            ->setTempDir($this->cacheDir)
            // Les réponses viennent du public : ni ressource distante ni PHP.
            ->setIsRemoteEnabled(false)
            ->setIsPhpEnabled(false)
            ->setIsFontSubsettingEnabled(true);

        $logo = file_get_contents($this->projectDir.'/assets/images/logo-benin-bouge-noir.png');

        $dompdf = new Dompdf($options);
        $dompdf->setPaper('A4', $landscape ? 'landscape' : 'portrait');
        $dompdf->loadHtml($this->twig->render('admin/form_response/export_pdf.html.twig', [
            'onepage' => $page,
            'columns' => $columns,
            'submissions' => $submissions,
            'status' => $status,
            'landscape' => $landscape,
            // Fond gris pleine page : dimensions du A4 dans le sens choisi, en pt.
            'pageWidth' => $landscape ? 842 : 595,
            'pageHeight' => $landscape ? 596 : 842,
            // Plus de colonnes que de place : texte un peu plus serré, jamais sous 9 pt.
            'compact' => \count($columns) > 8,
            'generatedAt' => $generatedAt,
            'fontDir' => str_replace('\\', '/', $this->projectDir.'/resources/fonts'),
            'logo' => 'data:image/png;base64,'.base64_encode((string) $logo),
        ]), 'UTF-8');
        $dompdf->render();

        // Numérotation posée après coup : le nombre de pages n'est connu qu'ici.
        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->getFont('Manrope');
        $canvas->page_text($canvas->get_width() - 100, $canvas->get_height() - 32, 'Page {PAGE_NUM} / {PAGE_COUNT}', $font, 9.5, [0.416, 0.416, 0.431]);

        return (string) $dompdf->output();
    }

    /**
     * Le tableau tient-il en portrait ? Chaque colonne pèse la longueur de son
     * contenu le plus long (titre compris, plafonnée), plus sa gouttière.
     *
     * @param array<string, string>   $columns
     * @param list<OnePageSubmission> $submissions
     */
    private function isLandscape(array $columns, array $submissions): bool
    {
        // Date « 22/12/2026 14:30 » (retour à la ligne possible) et statut « En cours ».
        $width = 2 * self::CELL_PADDING + (10 + 8) * self::CHAR_WIDTH;

        foreach ($columns as $name => $label) {
            $longest = mb_strlen($label);
            foreach ($submissions as $submission) {
                $longest = max($longest, $this->longestLine($submission->getAnswers()[$name] ?? ''));
            }
            $width += self::CELL_PADDING + min($longest, self::MAX_COLUMN_CHARS) * self::CHAR_WIDTH;
        }

        return $width > self::PORTRAIT_WIDTH;
    }

    private function longestLine(string $text): int
    {
        return [] === ($lines = preg_split('/\R/u', $text) ?: []) ? 0 : max(array_map('mb_strlen', $lines));
    }
}
