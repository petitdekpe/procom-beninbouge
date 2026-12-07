<?php

namespace App\Service;

use Dompdf\Dompdf;
use Dompdf\Options;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Twig\Environment;

/**
 * Rapport « Performance de la régie » en PDF (A4 paysage), au style du
 * back-office. Les polices sont celles de l'admin (resources/fonts/), en TTF
 * car dompdf ne lit ni le WOFF2 ni les polices variables.
 */
final class RegieReportPdf
{
    public function __construct(
        private Environment $twig,
        #[Autowire('%kernel.project_dir%')]
        private string $projectDir,
        #[Autowire('%kernel.cache_dir%/dompdf')]
        private string $cacheDir,
    ) {
    }

    /**
     * @param array<string, mixed> $report résultat de RegieReport::build()
     */
    public function render(array $report, string $period, \DateTimeImmutable $generatedAt): string
    {
        (new Filesystem())->mkdir($this->cacheDir);

        $options = (new Options())
            ->setChroot($this->projectDir.'/resources/fonts')
            ->setFontDir($this->cacheDir)
            ->setFontCache($this->cacheDir)
            ->setTempDir($this->cacheDir)
            // Les titres viennent des annonceurs : ni ressource distante ni PHP.
            ->setIsRemoteEnabled(false)
            ->setIsPhpEnabled(false)
            ->setIsFontSubsettingEnabled(true);

        $logo = file_get_contents($this->projectDir.'/assets/images/logo-benin-bouge-noir.png');

        $dompdf = new Dompdf($options);
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->loadHtml($this->twig->render('admin/regie/report_pdf.html.twig', $report + [
            'period' => $period,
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
}
