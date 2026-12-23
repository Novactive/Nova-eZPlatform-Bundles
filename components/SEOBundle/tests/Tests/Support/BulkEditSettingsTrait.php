<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Support;

use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\BulkEditSettings;

trait BulkEditSettingsTrait
{
    /**
     * @param array<string, int|string> $overrides
     */
    private function settings(array $overrides = []): BulkEditSettings
    {
        $config = $this->createStub(ConfigResolverInterface::class);
        $config->method('getParameter')->willReturn($overrides + [
            'max_rows' => 10000,
            'max_file_size' => '10M',
            'history_size' => 50,
            'expire_after_days' => 7,
            'batch_size' => 50,
            'stalled_after_minutes' => 30,
        ]);

        return new BulkEditSettings($config);
    }
}
