<?php

/**
 * NovaeZSEOBundle RowValidationResult.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Analysis;

/**
 * Outcome of the RowValidator.
 * Errors are translation keys (domain "bulk_edit") with their parameters; they are not translated here.
 */
final class RowValidationResult
{
    /**
     * @param array<string, string>                                                 $values normalised values
     * @param list<array{meta: string, key: string, params: array<string, string>}> $errors
     */
    public function __construct(private array $values, private array $errors)
    {
    }

    public function isValid(): bool
    {
        return [] === $this->errors;
    }

    /**
     * @return array<string, string>
     */
    public function getValues(): array
    {
        return $this->values;
    }

    /**
     * @return list<array{meta: string, key: string, params: array<string, string>}>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }
}
