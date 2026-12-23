<?php

/**
 * NovaeZSEOBundle UrlMatchResult.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\Url;

/**
 * Immutable outcome of matching one absolute URL to a content (see UrlMatcher).
 *
 * The status is matched, unmatched or invalid (same values as the BulkEditRow statuses).
 * The reason is a translation key of the `bulk_edit` domain with its parameters.
 */
final class UrlMatchResult
{
    public const STATUS_MATCHED = 'matched';
    public const STATUS_UNMATCHED = 'unmatched';
    public const STATUS_INVALID = 'invalid';

    public const REASON_ABSOLUTE_URL_REQUIRED = 'bulk_edit.error.absolute_url_required';
    public const REASON_UNKNOWN_HOST = 'bulk_edit.error.unknown_host';
    public const REASON_CONTENT_NOT_FOUND = 'bulk_edit.error.content_not_found';

    /**
     * @param array<string, string|int> $reasonParameters
     */
    private function __construct(
        public readonly string $status,
        public readonly ?string $reason = null,
        public readonly array $reasonParameters = [],
        public readonly ?string $siteaccess = null,
        public readonly ?int $contentId = null,
        public readonly ?string $languageCode = null
    ) {
    }

    public static function matched(string $siteaccess, int $contentId, string $languageCode): self
    {
        return new self(self::STATUS_MATCHED, null, [], $siteaccess, $contentId, $languageCode);
    }

    /**
     * @param array<string, string|int> $reasonParameters
     */
    public static function unmatched(string $reason, array $reasonParameters = [], ?string $siteaccess = null): self
    {
        return new self(self::STATUS_UNMATCHED, $reason, $reasonParameters, $siteaccess);
    }

    /**
     * @param array<string, string|int> $reasonParameters
     */
    public static function invalid(string $reason, array $reasonParameters = []): self
    {
        return new self(self::STATUS_INVALID, $reason, $reasonParameters);
    }

    public function isMatched(): bool
    {
        return self::STATUS_MATCHED === $this->status;
    }
}
