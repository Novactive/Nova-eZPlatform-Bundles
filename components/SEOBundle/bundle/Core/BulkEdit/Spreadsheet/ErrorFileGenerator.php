<?php

/**
 * NovaeZSEOBundle ErrorFileGenerator.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Spreadsheet;

use Doctrine\ORM\EntityManagerInterface;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\RowReason;
use Novactive\Bundle\eZSEOBundle\Core\Helper\SpreadsheetHelper;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRow;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Builds the downloadable error file of a request: one line per row that is unmatched,
 * invalid, duplicate or failed, with line number, URL, status and translated reason.
 *
 * Rows are iterated from the database and detached after use, so memory does not
 * grow with the number of rows read. Every string cell is written as an explicit string (cell-safety rule).
 */
class ErrorFileGenerator
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TranslatorInterface $translator
    ) {
    }

    /**
     * Binary contents of the error file.
     */
    public function __invoke(BulkEditRequest $request): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Errors');

        $headers = [
            'bulk_edit.show.column.line',
            'bulk_edit.show.column.url',
            'bulk_edit.list.column.status',
            'bulk_edit.show.column.reason',
        ];
        foreach ($headers as $index => $label) {
            $title = $this->translator->trans($label, [], RowReason::TRANSLATION_DOMAIN);
            SpreadsheetHelper::writeCell($sheet, $index + 1, 1, $title);
        }

        $line = 1;
        foreach ($this->rows($request) as $row) {
            ++$line;
            $sheet->getCell([1, $line])->setValueExplicit($row->getLineNumber(), DataType::TYPE_NUMERIC);
            SpreadsheetHelper::writeCell($sheet, 2, $line, $row->getUrl());
            SpreadsheetHelper::writeCell(
                $sheet,
                3,
                $line,
                $this->translator->trans('bulk_edit.row_status.'.$row->getStatus(), [], RowReason::TRANSLATION_DOMAIN)
            );
            SpreadsheetHelper::writeCell($sheet, 4, $line, RowReason::translate($this->translator, $row->getReason()));
        }
        foreach ([1, 2, 3, 4] as $column) {
            $sheet->getColumnDimensionByColumn($column)->setAutoSize(true);
        }

        return SpreadsheetHelper::toBinary(
            'seo_errors_',
            static function (string $path) use ($spreadsheet): void {
                (new Xlsx($spreadsheet))->save($path);
                $spreadsheet->disconnectWorksheets();
            }
        );
    }

    /**
     * Rows to report, ordered by line number, loaded one at a time.
     *
     * @return iterable<BulkEditRow>
     */
    protected function rows(BulkEditRequest $request): iterable
    {
        $rows = $this->entityManager->createQueryBuilder()
            ->select('w')
            ->from(BulkEditRow::class, 'w')
            ->where('w.request = :request')
            ->andWhere('w.status IN (:statuses)')
            ->setParameter('request', $request)
            ->setParameter('statuses', [...BulkEditRow::ERROR_STATUSES, BulkEditRow::STATUS_FAILED])
            ->orderBy('w.lineNumber', 'ASC')
            ->getQuery()
            ->toIterable();
        foreach ($rows as $row) {
            yield $row;
            $this->entityManager->detach($row);
        }
    }
}
