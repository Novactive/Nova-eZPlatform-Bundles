<?php

/**
 * NovaeZSEOBundle RequestNotifierTest.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\BulkEdit\Request;

use Ibexa\Contracts\Core\Repository\NotificationService;
use Ibexa\Contracts\Core\Repository\Values\Notification\CreateStruct;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestNotifier;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RequestNotifierTest extends TestCase
{
    #[DataProvider('provideMethods')]
    public function testNotificationStruct(string $status, string $type): void
    {
        $request = $this->createMock(BulkEditRequest::class);
        $request->method('getId')->willReturn(12);
        $request->method('getAuthorId')->willReturn(42);
        $request->method('getStatus')->willReturn($status);

        $service = $this->createMock(NotificationService::class);
        $service->expects(self::once())->method('createNotification')->with(
            self::callback(static function (CreateStruct $struct) use ($type): bool {
                return 42 === $struct->ownerId &&
                    $type === $struct->type &&
                    ['requestId' => 12] === $struct->data;
            })
        );

        (new RequestNotifier($service))->notify($request);
    }

    public static function provideMethods(): array
    {
        return [
            ['awaiting_confirmation', 'novaseo_bulk_confirm'],
            ['completed', 'novaseo_bulk_done'],
            ['partially_failed', 'novaseo_bulk_done'],
            ['failed', 'novaseo_bulk_failed'],
        ];
    }
}
