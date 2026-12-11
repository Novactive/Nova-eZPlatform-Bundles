<?php

/**
 * NovaeZSEOBundle MetasConfig.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core;

use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Novactive\Bundle\eZSEOBundle\Core\FieldType\MetaFieldConverter\SeoMetadataDefaultFieldType;

/**
 * Single access point to the `fieldtype_metas` configuration (siteaccess aware).
 */
class MetasConfig
{
    public function __construct(private ConfigResolverInterface $configResolver)
    {
    }

    /**
     * Whole `fieldtype_metas` configuration, indexed by meta name.
     */
    public function getAll(): array
    {
        return $this->configResolver->getParameter('fieldtype_metas', 'nova_ezseo') ?? [];
    }

    /**
     * Configuration of one meta (empty array when the meta is not configured).
     */
    public function get(string $metaName): array
    {
        return $this->getAll()[$metaName] ?? [];
    }

    /**
     * Meta field type identifier of a meta ('text' when not configured or no type given).
     */
    public function getFieldType(string $metaName): string
    {
        return $this->get($metaName)['type'] ?? SeoMetadataDefaultFieldType::IDENTIFIER;
    }
}
