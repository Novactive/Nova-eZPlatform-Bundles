<?php

/**
 * NovaeZSEOBundle RequestFileReader.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Spreadsheet;

use Generator;
use PhpOffice\PhpSpreadsheet\Reader\Exception as ReaderException;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Throwable;

/**
 * Reads the bulk edit XLSX file.
 *
 * Design: invoking the reader validates eagerly (readable xlsx, header row, row limit) and returns a
 * generator which then re-reads the first sheet lazily, in chunks of CHUNK_SIZE rows
 * (read-only, no styles, no formula evaluation, chunk read filter), so memory stays flat. The row limit is checked
 * from the sheet dimension; only when the dimension exceeds the limit are the real data rows counted (chunked).
 */
class RequestFileReader
{
    public const HINT_MARKER = 'URL (hint)';
    public const URL_COLUMN = 'url';
    public const CHUNK_SIZE = 500;

    /**
     * @param string[] $metaIdentifiers configured meta identifiers
     *
     *
     * @throws InvalidRequestFileException
     * @return Generator<ParsedRow>
     */
    public function __invoke(string $path, array $metaIdentifiers, int $maxRows): Generator
    {
        $reader = $this->createReader();

        try {
            $sheetInfo = $reader->listWorksheetInfo($path)[0] ?? null;
            if (null === $sheetInfo) {
                throw new InvalidRequestFileException(InvalidRequestFileException::NOT_READABLE_XLSX);
            }
            $sheetName = (string) $sheetInfo['worksheetName'];
            $totalRows = (int) $sheetInfo['totalRows'];

            $top = $this->loadRows($path, $sheetName, 1, 2);
        } catch (InvalidRequestFileException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new InvalidRequestFileException(InvalidRequestFileException::NOT_READABLE_XLSX, [], $exception);
        }

        $columns = $this->parseHeader($top[1] ?? [], $metaIdentifiers);
        $firstDataRow = $this->isHintRow($top[2] ?? [], $columns) ? 3 : 2;

        if (
            $totalRows - $firstDataRow + 1 > $maxRows &&
            $this->countDataRows($path, $sheetName, $firstDataRow, $totalRows, $columns) > $maxRows
        ) {
            throw new InvalidRequestFileException('bulk_edit.error.too_many_rows', ['%max%' => $maxRows]);
        }

        // a generator: rows are only read when iterated, after everything above has been validated
        return $this->generateRows($path, $sheetName, $firstDataRow, $totalRows, $columns);
    }

    private function createReader(): Xlsx
    {
        $reader = new Xlsx();
        $reader->setReadDataOnly(true);
        $reader->setReadEmptyCells(false);

        return $reader;
    }

    /**
     * Loads only the rows of the given range: PhpSpreadsheet keeps a single chunk in memory.
     */
    private function createRowRangeFilter(int $start, int $end): IReadFilter
    {
        // phpcs:ignore -- php-cs-fixer and phpcs disagree on the space after "class"
        return new class($start, $end) implements IReadFilter {
            public function __construct(private readonly int $start, private readonly int $end)
            {
            }

            // parameters stay untyped: PhpSpreadsheet 1.x declares none, and omitting them is valid with 5.x
            public function readCell($columnAddress, $row, $worksheetName = ''): bool
            {
                return $row >= $this->start && $row <= $this->end;
            }
        };
    }

    /**
     * @param array<string, string> $header column letter => raw header
     * @param string[]              $metaIdentifiers
     *
     * @return array<string, string> column letter => "url"|identifier
     */
    private function parseHeader(array $header, array $metaIdentifiers): array
    {
        $known = [];
        foreach ($metaIdentifiers as $identifier) {
            $known[strtolower($identifier)] = $identifier;
        }

        $columns = [];
        $unknown = [];
        foreach ($header as $letter => $name) {
            $name = trim($name);
            if ('' === $name) {
                continue;
            }
            $lower = strtolower($name);
            if (self::URL_COLUMN === $lower) {
                $columns[$letter] = self::URL_COLUMN;
            } elseif (isset($known[$lower])) {
                $columns[$letter] = $known[$lower];
            } else {
                $unknown[] = $name;
            }
        }

        if (!\in_array(self::URL_COLUMN, $columns, true)) {
            throw new InvalidRequestFileException('bulk_edit.error.missing_url_column');
        }
        if ([] !== $unknown) {
            throw new InvalidRequestFileException(
                'bulk_edit.error.unknown_columns',
                ['%columns%' => implode(', ', $unknown)]
            );
        }

        return $columns;
    }

    /**
     * @param array<string, string> $row
     * @param array<string, string> $columns
     */
    private function isHintRow(array $row, array $columns): bool
    {
        $urlLetter = array_search(self::URL_COLUMN, $columns, true);

        return false !== $urlLetter && self::HINT_MARKER === trim($row[$urlLetter] ?? '');
    }

    /**
     * @param array<string, string> $columns
     */
    private function countDataRows(string $path, string $sheet, int $first, int $last, array $columns): int
    {
        return iterator_count($this->generateRows($path, $sheet, $first, $last, $columns));
    }

    /**
     * @param array<string, string> $columns
     *
     * @return Generator<ParsedRow>
     */
    private function generateRows(string $path, string $sheet, int $first, int $last, array $columns): Generator
    {
        for ($start = $first; $start <= $last; $start += self::CHUNK_SIZE) {
            $end = min($start + self::CHUNK_SIZE - 1, $last);
            try {
                $rows = $this->loadRows($path, $sheet, $start, $end);
            } catch (Throwable $exception) {
                throw new InvalidRequestFileException(InvalidRequestFileException::NOT_READABLE_XLSX, [], $exception);
            }
            foreach ($rows as $lineNumber => $cells) {
                $url = '';
                $values = [];
                foreach ($columns as $letter => $name) {
                    $value = $cells[$letter] ?? '';
                    if (self::URL_COLUMN === $name) {
                        $url = $value;
                    } elseif ('' !== $value) {
                        $values[$name] = $value;
                    }
                }
                if ('' === $url && [] === $values) {
                    continue;
                }
                yield new ParsedRow($lineNumber, $url, $values);
            }
            unset($rows);
        }
    }

    /**
     * Loads only rows [$start, $end] of the named sheet; returns line => (column letter => trimmed string),
     * blank cells and blank rows omitted.
     *
     *
     * @throws ReaderException
     * @return array<int, array<string, string>>
     */
    private function loadRows(string $path, string $sheet, int $start, int $end): array
    {
        $reader = $this->createReader();
        $reader->setLoadSheetsOnly([$sheet]);
        $reader->setReadFilter($this->createRowRangeFilter($start, $end));

        $spreadsheet = $reader->load($path);
        $worksheet = $spreadsheet->getSheet(0);
        $result = $this->extract($worksheet, $start, $end);
        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);

        return $result;
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function extract(Worksheet $worksheet, int $start, int $end): array
    {
        $result = [];
        $end = min($end, $worksheet->getHighestDataRow());
        for ($line = $start; $line <= $end; ++$line) {
            $cells = [];
            foreach ($worksheet->getRowIterator($line, $line) as $row) {
                $iterator = $row->getCellIterator();
                $iterator->setIterateOnlyExistingCells(true);
                foreach ($iterator as $letter => $cell) {
                    $value = $cell->getValue();
                    if (\is_float($value) && floor($value) === $value && abs($value) < 1e15) {
                        $value = (int) $value;
                    }
                    $value = trim(\is_bool($value) ? (string) (int) $value : (string) $value);
                    if ('' !== $value) {
                        $cells[(string) $letter] = $value;
                    }
                }
            }
            if ([] !== $cells) {
                $result[$line] = $cells;
            }
        }

        return $result;
    }
}
