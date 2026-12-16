<?php

namespace App\Service;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** Réponses au formulaire d'une one-page, en Excel : une ligne par réponse, filtrable. */
final class FormResponseSpreadsheet
{
    /**
     * @param list<string>       $headers
     * @param list<list<string>> $rows
     */
    public function render(string $title, array $headers, array $rows): string
    {
        $book = new Spreadsheet();
        $book->getProperties()->setTitle($title);
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Réponses');

        foreach ([$headers, ...$rows] as $line => $values) {
            foreach ($values as $column => $value) {
                // Toujours du texte : une réponse « =… » ne doit pas s'exécuter à l'ouverture, et un numéro garde son « + ».
                $sheet->setCellValueExplicit([$column + 1, $line + 1], $value, DataType::TYPE_STRING);
            }
        }

        $last = Coordinate::stringFromColumnIndex(\count($headers));
        foreach (array_keys($headers) as $column) {
            $longest = max(array_map(static fn (array $values): int => mb_strlen($values[$column]), [$headers, ...$rows]));
            $sheet->getColumnDimensionByColumn($column + 1)->setWidth(min(60, max(14, $longest + 4)));
        }
        $sheet->getStyle('A1:'.$last.(\count($rows) + 1))->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
        $sheet->getStyle('A1:'.$last.'1')->getFont()->setBold(true);
        $sheet->freezePane('A2');
        $sheet->setAutoFilter('A1:'.$last.(\count($rows) + 1));

        ob_start();
        (new Xlsx($book))->save('php://output');
        $content = (string) ob_get_clean();
        $book->disconnectWorksheets();

        return $content;
    }
}
