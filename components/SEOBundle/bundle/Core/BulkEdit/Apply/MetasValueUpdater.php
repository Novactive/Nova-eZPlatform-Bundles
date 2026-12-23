<?php

/**
 * NovaeZSEOBundle MetasValueUpdater.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Apply;

use Novactive\Bundle\eZSEOBundle\Core\FieldType\MetaFieldConverter\SeoMetadataBooleanFieldType;
use Novactive\Bundle\eZSEOBundle\Core\FieldType\Metas\Value as MetasValue;
use Novactive\Bundle\eZSEOBundle\Core\Meta;
use Novactive\Bundle\eZSEOBundle\Core\MetasConfig;

/**
 * Compares and merges the current values of a metas field with the new values of a bulk edit row. No I/O.
 *
 * Boolean metas are compared on their meaning ('' and '0' are both unchecked).
 */
class MetasValueUpdater
{
    private const BOOLEAN_TRUE = '1';

    public function __construct(private readonly MetasConfig $metasConfig)
    {
    }

    /**
     * @param array<string, string> $currentValues
     * @param array<string, mixed>  $oldValues
     * @param array<string, mixed>  $newValues
     */
    public function hasChangedSinceAnalysis(array $currentValues, array $oldValues, array $newValues): bool
    {
        foreach (array_keys($newValues) as $identifier) {
            $identifier = (string) $identifier;
            $current = $this->comparable($identifier, $currentValues[mb_strtolower($identifier)] ?? '');
            if ($current !== $this->comparable($identifier, $oldValues[$identifier] ?? '')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, string> $currentValues
     * @param array<string, mixed>  $newValues
     */
    public function needsUpdate(array $currentValues, array $newValues): bool
    {
        foreach ($newValues as $identifier => $newValue) {
            $identifier = (string) $identifier;
            $current = $this->comparable($identifier, $currentValues[mb_strtolower($identifier)] ?? '');
            if ($current !== $this->comparable($identifier, $newValue)) {
                return true;
            }
        }

        return false;
    }

    /**
     * New value: copies of the current metas (never mutates the loaded content), with the content of the metas
     * listed in $newValues replaced; metas not yet present are added. Metas absent from $newValues are preserved.
     *
     * @param array<string, mixed> $newValues
     */
    public function buildValue(MetasValue $currentValue, array $newValues): MetasValue
    {
        $pending = [];
        foreach ($newValues as $identifier => $newValue) {
            $pending[mb_strtolower((string) $identifier)] = [(string) $identifier, (string) $newValue];
        }

        $metas = [];
        foreach ($currentValue->metas as $meta) {
            $copy = clone $meta;
            $key = mb_strtolower($meta->getName());
            if (isset($pending[$key])) {
                $copy->setContent($pending[$key][1]);
                unset($pending[$key]);
            }
            $metas[] = $copy;
        }
        foreach ($pending as [$identifier, $newValue]) {
            $metas[] = new Meta($identifier, $newValue, $this->metasConfig->getFieldType($identifier));
        }

        return new MetasValue($metas);
    }

    /**
     * Boolean metas are compared on their meaning: an unchecked box is stored as '' (or missing) and written as
     * '0', a checked one is '1'. Any other meta is compared as a string.
     */
    private function comparable(string $identifier, mixed $value): string
    {
        $value = (string) $value;
        if (SeoMetadataBooleanFieldType::IDENTIFIER !== $this->metasConfig->getFieldType($identifier)) {
            return $value;
        }

        return self::BOOLEAN_TRUE === trim($value) ? self::BOOLEAN_TRUE : '0';
    }
}
