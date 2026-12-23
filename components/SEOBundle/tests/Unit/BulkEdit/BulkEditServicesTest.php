<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\BulkEdit;

use Novactive\Bundle\eZSEOBundle\Controller\Admin\BulkEditController;
use Novactive\Bundle\eZSEOBundle\Controller\Admin\RedirectController;
use Novactive\Bundle\eZSEOBundle\DependencyInjection\NovaeZSEOExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

class BulkEditServicesTest extends TestCase
{
    public function testControllerIsNotRegisteredWhenFeatureIsDisabled(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.bundles', []);

        (new NovaeZSEOExtension())->load([], $container);

        self::assertFalse($container->getParameter('novaseo.bulk_edit.enabled'));
        self::assertTrue($container->hasDefinition(RedirectController::class));
        self::assertTrue(
            !$container->hasDefinition(BulkEditController::class) ||
            $container->getDefinition(BulkEditController::class)->hasTag('container.excluded')
        );
    }
}
