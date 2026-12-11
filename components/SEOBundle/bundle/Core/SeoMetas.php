<?php

/**
 * NovaeZSEOBundle Metas list provider for Admin UI.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @author    Novactive <novaseobundle@novactive.com>
 * @copyright 2015 Novactive
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

namespace Novactive\Bundle\eZSEOBundle\Core;

use EzSystems\EzPlatformAdminUi\UI\Config\ProviderInterface;

class SeoMetas implements ProviderInterface
{
    protected MetasConfig $metasConfig;

    public function __construct(MetasConfig $metasConfig)
    {
        $this->metasConfig = $metasConfig;
    }

    /**
     * @return mixed Anything that is serializable via json_encode()
     */
    public function getConfig()
    {
        $list = [];
        $metas = $this->metasConfig->getAll();
        foreach ($metas as $metaIdentifier => $meta) {
            $meta['identifier'] = $metaIdentifier;
            $list[] = $meta;
        }

        return $list;
    }
}
