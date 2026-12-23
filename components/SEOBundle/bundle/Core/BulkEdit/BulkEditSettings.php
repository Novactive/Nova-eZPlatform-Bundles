<?php

/**
 * NovaeZSEOBundle BulkEditSettings.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\BulkEdit;

use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;

/**
 * Reads the `bulk_edit` settings (defaults in default_settings.yml, values validated by the configuration tree).
 */
class BulkEditSettings
{
    public const CONFIG_NAMESPACE = 'nova_ezseo';

    public function __construct(private readonly ConfigResolverInterface $configResolver)
    {
    }

    public function getMaxRows(): int
    {
        return (int) $this->get('max_rows');
    }

    public function getMaxFileSize(): string
    {
        return (string) $this->get('max_file_size');
    }

    public function getHistorySize(): int
    {
        return (int) $this->get('history_size');
    }

    public function getBatchSize(): int
    {
        return (int) $this->get('batch_size');
    }

    public function getExpireAfterDays(): int
    {
        return (int) $this->get('expire_after_days');
    }

    public function getStalledAfterMinutes(): int
    {
        return (int) $this->get('stalled_after_minutes');
    }

    private function get(string $key): mixed
    {
        return $this->configResolver->getParameter('bulk_edit', self::CONFIG_NAMESPACE)[$key];
    }
}
