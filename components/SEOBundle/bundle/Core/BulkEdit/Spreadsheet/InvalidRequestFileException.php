<?php

/**
 * NovaeZSEOBundle InvalidRequestFileException.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Spreadsheet;

use RuntimeException;
use Throwable;

/**
 * The uploaded file is not usable. Carries a translation key (domain "bulk_edit") and its parameters.
 */
class InvalidRequestFileException extends RuntimeException
{
    public const NOT_READABLE_XLSX = 'bulk_edit.error.not_readable_xlsx';

    /**
     * @param array<string, string|int> $translationParameters
     */
    public function __construct(
        private readonly string $translationKey,
        private readonly array $translationParameters = [],
        ?Throwable $previous = null
    ) {
        parent::__construct($translationKey, 0, $previous);
    }

    public function getTranslationKey(): string
    {
        return $this->translationKey;
    }

    /**
     * @return array<string, string|int>
     */
    public function getTranslationParameters(): array
    {
        return $this->translationParameters;
    }
}
