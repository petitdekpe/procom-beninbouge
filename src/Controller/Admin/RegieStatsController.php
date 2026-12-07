<?php

namespace App\Controller\Admin;

use App\Service\RegieReport;
use App\Service\RegieReportPdf;
use App\Service\RegieReportSpreadsheet;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * « Performance » de la régie : affichages, clics et taux de clic des
 * publicités du slider et des annonces, sur la période choisie. Les
 * événements viennent de App\Controller\AdTrackingController ; ils ne
 * couvrent que la période écoulée depuis la mise en place de la mesure.
 */
#[IsGranted('stats.view')]
#[Route('/admin/regie/statistiques')]
final class RegieStatsController extends AbstractController
{
    #[Route('', name: 'admin_regie_stats', methods: ['GET'])]
    public function index(Request $request, RegieReport $report): Response
    {
        return $this->render('admin/regie/stats.html.twig', [
            'periods' => RegieReport::PERIODS,
        ] + $report->build($request->query->getInt('jours', 30)));
    }

    /** Le même rapport que la page, à télécharger en PDF ou en Excel. */
    #[Route('/rapport.{format}', name: 'admin_regie_stats_export', requirements: ['format' => 'pdf|xlsx'], methods: ['GET'])]
    public function export(string $format, Request $request, RegieReport $report, RegieReportPdf $pdf, RegieReportSpreadsheet $spreadsheet): Response
    {
        $data = $report->build($request->query->getInt('jours', 30));
        $now = new \DateTimeImmutable('now', new \DateTimeZone('Africa/Porto-Novo'));
        $period = $report->periodLabel($data['days'], $now);

        $content = 'pdf' === $format ? $pdf->render($data, $period, $now) : $spreadsheet->render($data, $period, $now);
        $filename = sprintf('performance-regie-%s-%s.%s', $data['days'] > 0 ? $data['days'].'-jours' : 'depuis-le-debut', $now->format('Y-m-d'), $format);

        return new Response($content, Response::HTTP_OK, [
            'Content-Type' => 'pdf' === $format ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename),
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
