<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit;

use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Novactive\Bundle\eZSEOBundle\Core\MetasConfig;
use PHPUnit\Framework\TestCase;

class MetasConfigTest extends TestCase
{
    private function config(?array $metas): MetasConfig
    {
        $resolver = $this->createMock(ConfigResolverInterface::class);
        $resolver->expects(self::atLeastOnce())
                 ->method('getParameter')
                 ->with('fieldtype_metas', 'nova_ezseo')
                 ->willReturn($metas);

        return new MetasConfig($resolver);
    }

    public function testGetFieldType(): void
    {
        $config = $this->config([
            'jsonld' => ['label' => 'JSON-LD', 'type' => 'jsonld'],
            'robots' => ['label' => 'Robots', 'type' => 'select'],
            'title' => ['label' => 'Title'],
        ]);
        $this->assertSame('jsonld', $config->getFieldType('jsonld'));
        $this->assertSame('select', $config->getFieldType('robots'));
        $this->assertSame('text', $config->getFieldType('title'));
        $this->assertSame('text', $config->getFieldType('unknown'));
    }

    public function testGet(): void
    {
        $config = $this->config(['title' => ['label' => 'Title']]);
        $this->assertSame(['label' => 'Title'], $config->get('title'));
        $this->assertSame([], $config->get('unknown'));
        $this->assertSame(['title' => ['label' => 'Title']], $config->getAll());
        $this->assertSame([], $this->config(null)->getAll());
    }
}
