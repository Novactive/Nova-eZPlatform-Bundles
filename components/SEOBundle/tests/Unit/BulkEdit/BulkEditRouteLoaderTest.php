<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\BulkEdit;

use Novactive\Bundle\eZSEOBundle\Routing\BulkEditRouteLoader;
use PHPUnit\Framework\TestCase;

class BulkEditRouteLoaderTest extends TestCase
{
    public function testSupportsOnlyItsType(): void
    {
        $loader = new BulkEditRouteLoader(true);
        self::assertTrue($loader->supports('.', 'novaseo_bulk_edit'));
        self::assertFalse($loader->supports('.', 'annotation'));
        self::assertFalse($loader->supports('.'));
    }

    public function testDisabledReturnsEmptyCollection(): void
    {
        self::assertCount(0, (new BulkEditRouteLoader(false))->load('.', 'novaseo_bulk_edit'));
    }
}
