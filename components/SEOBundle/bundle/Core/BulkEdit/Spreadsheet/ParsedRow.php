<?php

/**
 * NovaeZSEOBundle ParsedRow.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Spreadsheet;

/**
 * One data row of the request file. Values only contain non-empty meta cells, keyed by configured identifier.
 */
class ParsedRow
{
    /**
     * @param array<string, string> $values
     */
    public function __construct(
        public readonly int $lineNumber,
        public readonly string $url,
        public readonly array $values
    ) {
    }
}
