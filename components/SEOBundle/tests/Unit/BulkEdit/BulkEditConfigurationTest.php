<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\BulkEdit;

use Novactive\Bundle\eZSEOBundle\DependencyInjection\Configuration;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Yaml\Yaml;

class BulkEditConfigurationTest extends TestCase
{
    private function process(array $bulkEdit): array
    {
        $system = ['fieldtype_metas' => [], 'default_metas' => []];
        if ([] !== $bulkEdit) {
            $system['bulk_edit'] = $bulkEdit;
        }

        return (new Processor())->processConfiguration(
            new Configuration(),
            [['system' => ['default' => $system]]]
        );
    }

    public function testDefaultSettingsFileProvidesEverySetting(): void
    {
        $file = __DIR__.'/../../../bundle/Resources/config/default_settings.yml';
        $parameters = Yaml::parse(file_get_contents($file))['parameters'];
        $defaults = [
            'max_rows' => 10000,
            'max_file_size' => '10M',
            'history_size' => 50,
            'expire_after_days' => 7,
            'batch_size' => 50,
            'stalled_after_minutes' => 30,
        ];
        $this->assertSame($defaults, $parameters['nova_ezseo.default.bulk_edit']);
    }

    public function testNotConfiguredKeepsDefaultsUntouched(): void
    {
        $config = $this->process([]);
        $this->assertArrayNotHasKey('bulk_edit', $config['system']['default']);
    }

    public function testOverrides(): void
    {
        $config = $this->process([
            'max_rows' => 500,
            'max_file_size' => '2M',
            'history_size' => 10,
            'expire_after_days' => 3,
            'batch_size' => 20,
            'stalled_after_minutes' => 5,
        ]);
        $this->assertSame(
            ['max_rows' => 500, 'max_file_size' => '2M', 'history_size' => 10, 'expire_after_days' => 3,
                'batch_size' => 20, 'stalled_after_minutes' => 5],
            $config['system']['default']['bulk_edit']
        );
    }

    public function testInvalidSize(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->process(['max_file_size' => 'huge']);
    }

    public function testInvalidRows(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->process(['max_rows' => 0]);
    }
}
