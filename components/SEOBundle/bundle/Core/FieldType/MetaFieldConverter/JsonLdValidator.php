<?php

/**
 * NovaeZSEOBundle JsonLdValidator.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\FieldType\MetaFieldConverter;

use JsonException;

/**
 * Checks that a JSON-LD meta value is valid JSON (object or array).
 * Empty values are valid (nothing is rendered).
 */
class JsonLdValidator
{
    public static function isValid(?string $value): bool
    {
        return null === self::getError($value);
    }

    /**
     * Returns null when valid, or the JSON error message.
     */
    public static function getError(?string $value): ?string
    {
        if (null === $value || '' === trim($value)) {
            return null;
        }

        try {
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return $e->getMessage();
        }

        if (!\is_array($decoded)) {
            return 'JSON-LD must be a JSON object or array';
        }

        return null;
    }

    /**
     * True when the value is valid JSON but lacks @context or @var (non-blocking warning).
     */
    public static function hasMissingKeys(?string $value): bool
    {
        if (!self::isValid($value) || null === $value || '' === trim($value)) {
            return false;
        }
        $decoded = json_decode($value, true);
        $nodes = array_is_list($decoded) ? $decoded : [$decoded];
        foreach ($nodes as $node) {
            if (!\is_array($node) || (!isset($node['@context']) && !isset($node['@graph'])) || (!isset($node['@type']) && !isset($node['@graph']))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Re-encodes the JSON so it can be safely embedded in a <script> block.
     * Returns an empty string when empty or invalid.
     */
    public static function toSafeJson(?string $value): string
    {
        if (!self::isValid($value) || null === $value || '' === trim($value)) {
            return '';
        }

        return (string) json_encode(
            json_decode($value, true),
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
        );
    }
}
