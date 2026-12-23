<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Routing;

use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Routing\RouteCollection;

/**
 * Loads the bulk metadata edit routes only when the optional feature is enabled.
 */
class BulkEditRouteLoader extends Loader
{
    public function __construct(private bool $enabled, ?string $env = null)
    {
        parent::__construct($env);
    }

    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        $collection = new RouteCollection();
        if (!$this->enabled) {
            return $collection;
        }

        $imported = $this->import('@NovaeZSEOBundle/Controller/Admin/BulkEditController.php', 'annotation');
        if ($imported instanceof RouteCollection) {
            $imported->addPrefix('/novaseo/bulk-edit');
            $collection->addCollection($imported);
        }

        return $collection;
    }

    public function supports(mixed $resource, ?string $type = null): bool
    {
        return 'novaseo_bulk_edit' === $type;
    }
}
