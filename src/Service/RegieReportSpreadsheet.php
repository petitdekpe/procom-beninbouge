<?php

namespace App\Service;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Rapport « Performance de la régie » en Excel : une feuille de synthèse puis
 * le détail des publicités et des annonces, aux couleurs du back-office. Les
 * chiffres restent des nombres (triables, sommables). Anton et Manrope sont
 * remplacées par le tableur si elles ne sont pas installées sur le poste.
 */
final class RegieReportSpreadsheet
{
    private const BLACK = '0A0A0A';
    private const MUTED = '6A6A6E';
    private const BORDER = 'E5E5E6';
    private const ROW_BORDER = 'F1F1F2';
    private const BACKGROUND = 'F6F6F7';

    private const TITLE_FONT = 'Anton';
    private const TEXT_FONT = 'Manrope';

    private const NUMBER = '#,##0';
    private const PERCENT = '0.0 %';

    /** Première ligne du tableau (en-têtes) sur les feuilles de détail. */
    private const HEADER_ROW = 4;

    /**
     * @param array<string, mixed> $report résultat de RegieReport::build()
     */
    public function render(array $report, string $period, \DateTimeImmutable $generatedAt): string
    {
        $book = new Spreadsheet();
        $book->getDefaultStyle()->getFont()->setName(self::TEXT_FONT)->setSize(12)->getColor()->setRGB(self::BLACK);
        $book->getDefaultStyle()->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
        $book->getProperties()->setTitle('Performance de la régie')->setSubject($period);

        $subtitle = sprintf('%s · généré le %s', $period, $generatedAt->format('d/m/Y à H:i'));

        $this->summary($book->getActiveSheet(), $report, $subtitle);

        $this->table($book->createSheet(), 'Publicités', $subtitle, [
            ['Publicité', 34, null],
            ['Référence', 16, null],
            ['Annonceur', 20, null],
            ['Emplacement', 28, null],
            ['Statut', 13, null],
            ['Affichages', 13, self::NUMBER],
            ['Lecteurs', 13, self::NUMBER],
            ['Clics', 12, self::NUMBER],
            ['Taux de clic', 16, self::PERCENT],
        ], array_map(static fn (array $row): array => [
            $row['banner']->getTitle(),
            $row['banner']->getReference(),
            $row['banner']->getAdvertiser(),
            $row['banner']->getPlacementEnum()->label(),
            $row['banner']->getStatusLabel(),
            $row['impressions'],
            $row['readers'],
            $row['clicks'],
            null !== $row['ctr'] ? $row['ctr'] / 100 : null,
        ], $report['banners']), 'Aucun affichage de publicité sur la période.');

        $this->table($book->createSheet(), 'Annonces', $subtitle, [
            ['Annonce', 36, null],
            ['Référence', 16, null],
            ['Organisation', 22, null],
            ['Options', 21, null],
            ['Affichages', 13, self::NUMBER],
            ['Clics', 12, self::NUMBER],
            ['Taux de clic', 16, self::PERCENT],
            ['Pages vues', 14, self::NUMBER],
            ['Lecteurs', 13, self::NUMBER],
            ['Contacts', 13, self::NUMBER],
        ], array_map(static fn (array $row): array => [
            $row['announcement']->getTitle(),
            $row['announcement']->getReference(),
            $row['announcement']->getOrganization(),
            implode(', ', array_filter([
                $row['announcement']->isWithHomeCard() ? 'carte accueil' : null,
                $row['announcement']->isWithPopup() ? 'pop-up' : null,
            ])),
            $row['impressions'],
            $row['clicks'],
            null !== $row['ctr'] ? $row['ctr'] / 100 : null,
            $row['views'],
            $row['readers'],
            $row['actions'],
        ], $report['announcements']), 'Aucune annonce affichée ni consultée sur la période.');

        $book->setActiveSheetIndex(0);

        ob_start();
        (new Xlsx($book))->save('php://output');
        $content = (string) ob_get_clean();
        $book->disconnectWorksheets();

        return $content;
    }

    /**
     * @param array<string, mixed> $report
     */
    private function summary(Worksheet $sheet, array $report, string $subtitle): void
    {
        $this->prepare($sheet, 'Synthèse', 'Performance de la régie', $subtitle);

        // Une carte par indicateur (colonnes B, D, F, H, J), séparées par des colonnes étroites.
        $sheet->getColumnDimension('A')->setWidth(3);
        foreach (['B', 'D', 'F', 'H', 'J'] as $column) {
            $sheet->getColumnDimension($column)->setWidth(30);
        }
        foreach (['C', 'E', 'G', 'I'] as $column) {
            $sheet->getColumnDimension($column)->setWidth(2);
        }

        $banners = $report['bannerTotals'];
        $this->cards($sheet, 5, 'Publicités', [
            ['Affichages', $banners['impressions'], self::NUMBER],
            ['Clics', $banners['clicks'], self::NUMBER],
            ['Taux de clic', null !== $banners['ctr'] ? $banners['ctr'] / 100 : null, self::PERCENT],
        ]);

        $announcements = $report['announcementTotals'];
        $this->cards($sheet, 10, 'Annonces', [
            ['Affichages (cartes, pop-up)', $announcements['impressions'], self::NUMBER],
            ['Clics vers l\'annonce', $announcements['clicks'], self::NUMBER],
            ['Taux de clic', null !== $announcements['ctr'] ? $announcements['ctr'] / 100 : null, self::PERCENT],
            ['Pages vues', $announcements['views'], self::NUMBER],
            ['Contacts et candidatures', $announcements['actions'], self::NUMBER],
        ]);

        $sheet->mergeCells('B15:J17');
        $this->text($sheet, 'B15', 'Un affichage est compté quand au moins la moitié du contenu reste visible près d\'une seconde, une fois par page chargée. Un clic est un clic sur le contenu. Les robots sont ignorés, et la mesure ne couvre que la période écoulée depuis sa mise en place.');
        $sheet->getStyle('B15')->getFont()->setSize(11)->getColor()->setRGB(self::MUTED);
        $sheet->getStyle('B15')->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
    }

    /**
     * @param list<array{string, int|float|null, string}> $cards
     */
    private function cards(Worksheet $sheet, int $row, string $heading, array $cards): void
    {
        $this->text($sheet, 'B'.$row, mb_strtoupper($heading));
        $sheet->getStyle('B'.$row)->getFont()->setBold(true)->setSize(13)->getColor()->setRGB(self::MUTED);
        $sheet->getRowDimension($row)->setRowHeight(24);
        $sheet->getRowDimension($row + 1)->setRowHeight(26);
        $sheet->getRowDimension($row + 2)->setRowHeight(46);

        foreach ($cards as $index => [$label, $value, $format]) {
            $column = ['B', 'D', 'F', 'H', 'J'][$index];
            $labelCell = $column.($row + 1);
            $valueCell = $column.($row + 2);

            $this->text($sheet, $labelCell, mb_strtoupper($label));
            $sheet->getStyle($labelCell)->getFont()->setBold(true)->setSize(10.5)->getColor()->setRGB(self::MUTED);
            $this->value($sheet, $valueCell, $value, $format);
            $sheet->getStyle($valueCell)->getFont()->setName(self::TITLE_FONT)->setSize(28);

            $sheet->getStyle($labelCell.':'.$valueCell)->applyFromArray([
                'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'indent' => 1],
                'borders' => ['outline' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BORDER]]],
            ]);
        }
    }

    /**
     * @param list<array{string, int, ?string}> $columns titre, largeur, format (nul : texte)
     * @param list<list<string|int|float|null>> $rows
     */
    private function table(Worksheet $sheet, string $name, string $subtitle, array $columns, array $rows, string $emptyMessage): void
    {
        $this->prepare($sheet, $name, $name, $subtitle);
        $last = Coordinate::stringFromColumnIndex(\count($columns));
        $header = self::HEADER_ROW;

        foreach ($columns as $index => [$title, $width, $format]) {
            $column = Coordinate::stringFromColumnIndex($index + 1);
            $sheet->getColumnDimension($column)->setWidth($width);
            $this->text($sheet, $column.$header, mb_strtoupper($title));
            if (null !== $format) {
                $sheet->getStyle($column.$header)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            }
        }
        $sheet->getStyle('A'.$header.':'.$last.$header)->applyFromArray([
            'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => self::MUTED]],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::BACKGROUND]],
            'borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BORDER]]],
        ]);
        $sheet->getRowDimension($header)->setRowHeight(28);
        $sheet->freezePane('A'.($header + 1));
        $sheet->getPageSetup()->setRowsToRepeatAtTopByStartAndEnd($header, $header);

        if ([] === $rows) {
            $this->text($sheet, 'A'.($header + 1), $emptyMessage);
            $sheet->getStyle('A'.($header + 1))->getFont()->getColor()->setRGB(self::MUTED);

            return;
        }

        foreach ($rows as $offset => $values) {
            $line = $header + 1 + $offset;
            foreach ($values as $index => $value) {
                $cell = Coordinate::stringFromColumnIndex($index + 1).$line;
                $format = $columns[$index][2];
                if (null === $format) {
                    $this->text($sheet, $cell, (string) $value);
                } else {
                    $this->value($sheet, $cell, $value, $format);
                }
            }
        }

        $end = $header + \count($rows);
        $sheet->getStyle('A'.($header + 1).':'.$last.$end)->applyFromArray([
            'borders' => [
                'horizontal' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::ROW_BORDER]],
                'bottom' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BORDER]],
            ],
        ]);
        // Textes longs à la ligne, avec une hauteur de ligne en conséquence.
        foreach ($rows as $offset => $values) {
            $line = $header + 1 + $offset;
            $lines = 1;
            foreach ($values as $index => $value) {
                if (null === $columns[$index][2]) {
                    $sheet->getStyle(Coordinate::stringFromColumnIndex($index + 1).$line)->getAlignment()->setWrapText(true);
                    $lines = max($lines, (int) ceil(mb_strlen((string) $value) / ($columns[$index][1] * 0.85)));
                }
            }
            $sheet->getRowDimension($line)->setRowHeight(max(24, 18 * $lines + 4));
        }
        $sheet->getStyle('A'.($header + 1).':A'.$end)->getFont()->setBold(true);
        $sheet->setAutoFilter('A'.$header.':'.$last.$end);
    }

    /** Titre et période en tête de feuille, impression en A4 paysage sur une page de large. */
    private function prepare(Worksheet $sheet, string $name, string $title, string $subtitle): void
    {
        $sheet->setTitle($name);
        $sheet->setShowGridlines(false);

        $this->text($sheet, 'A1', $title);
        $sheet->getStyle('A1')->getFont()->setName(self::TITLE_FONT)->setSize(24);
        $sheet->getRowDimension(1)->setRowHeight(38);
        $this->text($sheet, 'A2', $subtitle);
        $sheet->getStyle('A2')->getFont()->setSize(12)->getColor()->setRGB(self::MUTED);

        $sheet->getPageSetup()
            ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
            ->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setFitToWidth(1)
            ->setFitToHeight(0);
        $sheet->getPageMargins()->setLeft(0.4)->setRight(0.4)->setTop(0.5)->setBottom(0.5);
    }

    /**
     * Toujours du texte, jamais une formule : titres et organisations viennent
     * des annonceurs (un « =… » ne doit pas s'exécuter à l'ouverture).
     */
    private function text(Worksheet $sheet, string $cell, string $value): void
    {
        $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_STRING);
    }

    private function value(Worksheet $sheet, string $cell, int|float|null $value, string $format): void
    {
        if (null === $value) {
            $this->text($sheet, $cell, '—');
        } else {
            $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_NUMERIC);
            $sheet->getStyle($cell)->getNumberFormat()->setFormatCode($format);
        }
        $sheet->getStyle($cell)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
    }
}
