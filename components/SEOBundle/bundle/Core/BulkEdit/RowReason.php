<?php

/**
 * NovaeZSEOBundle RowReason.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\BulkEdit;

use JsonException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Storage format of BulkEditRow.reason: an untranslated translation key (domain "bulk_edit") and its parameters,
 * stored as compact JSON {"key": "bulk_edit.error.xxx", "params": {"%name%": "value"}}.
 * Translation happens only when rendering (templates, error file), never in background handlers.
 */
final class RowReason
{
    public const TRANSLATION_DOMAIN = 'bulk_edit';

    /**
     * @param array<string, scalar|null> $params
     */
    public static function encode(string $key, array $params = []): string
    {
        return json_encode(
            ['key' => $key, 'params' => (object) $params],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        );
    }

    /**
     * Decodes a stored reason. A value that is not an encoded reason (e.g. plain text or a bare key) is returned as
     * the key, without parameters, so it is still displayable (the translator returns unknown keys untouched).
     *
     * @return array{key: string, params: array<string, string>}|null null when there is no reason
     */
    public static function decode(?string $reason): ?array
    {
        if (null === $reason || '' === $reason) {
            return null;
        }
        try {
            $data = json_decode($reason, true, 4, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $data = null;
        }
        if (!\is_array($data) || !isset($data['key']) || !\is_string($data['key'])) {
            return ['key' => $reason, 'params' => []];
        }
        $params = [];
        foreach ((array) ($data['params'] ?? []) as $name => $value) {
            $params[(string) $name] = \is_scalar($value) ? (string) $value : '';
        }

        return ['key' => $data['key'], 'params' => $params];
    }

    /**
     * Translated text of a stored reason; empty when there is no reason.
     */
    public static function translate(TranslatorInterface $translator, ?string $reason): string
    {
        $decoded = self::decode($reason);
        if (null === $decoded) {
            return '';
        }

        return $translator->trans($decoded['key'], $decoded['params'], self::TRANSLATION_DOMAIN);
    }
}
