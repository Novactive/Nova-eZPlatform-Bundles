<?php

/**
 * NovaeZSEOBundle SpreadsheetHelper.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\Helper;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use RuntimeException;

/**
 * Low level helpers shared by the generated XLSX files (example file and error file).
 */
final class SpreadsheetHelper
{
    public const CONTENT_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /**
     * Strings are always explicit string cells (never formulas) and, when they start with a formula character
     * (= + - @), also flagged with the quote prefix style.
     */
    public static function writeCell(Worksheet $sheet, int $column, int $row, string $value): void
    {
        $cell = $sheet->getCell([$column, $row]);
        $cell->setValueExplicit($value, DataType::TYPE_STRING);
        if (preg_match('/^[=+\-@\t\r]/', $value)) {
            $cell->getStyle()->setQuotePrefix(true);
        }
    }

    /**
     * Binary contents of the file written by $write into a temporary file, which is always removed.
     *
     * @param callable(string): void $write receives the path of the temporary file
     */
    public static function toBinary(string $prefix, callable $write): string
    {
        $path = tempnam(sys_get_temp_dir(), $prefix);
        if (false === $path) {
            throw new RuntimeException('Unable to create a temporary file.');
        }

        try {
            $write($path);
            $contents = file_get_contents($path);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
        if (false === $contents) {
            throw new RuntimeException('Unable to read the generated file.');
        }

        return $contents;
    }
}
