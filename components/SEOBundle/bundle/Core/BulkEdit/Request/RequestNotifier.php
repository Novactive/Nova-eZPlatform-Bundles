<?php

/**
 * NovaeZSEOBundle RequestNotifier.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request;

use Ibexa\Contracts\Core\Repository\NotificationService;
use Ibexa\Contracts\Core\Repository\Values\Notification\CreateStruct;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;

/**
 * Sends back-office notifications to the author of a bulk edit request.
 *
 * Safe to use from a Messenger worker: NotificationService::createNotification()
 * performs no permission check and does not depend on the current user nor on
 * the request. Only the route name data and the request id are stored, the link
 * is generated when the notification is rendered.
 */
class RequestNotifier
{
    public const TYPE_CONFIRM = 'novaseo_bulk_confirm';
    public const TYPE_DONE = 'novaseo_bulk_done';
    public const TYPE_FAILED = 'novaseo_bulk_failed';

    public function __construct(private NotificationService $notificationService)
    {
    }

    /**
     * Tells the author where the request stands: confirmation needed, failed, or done.
     */
    public function notify(BulkEditRequest $request): void
    {
        $struct = new CreateStruct();
        $struct->ownerId = $request->getAuthorId();
        $struct->type = match ($request->getStatus()) {
            BulkEditRequest::STATUS_AWAITING_CONFIRMATION => self::TYPE_CONFIRM,
            BulkEditRequest::STATUS_FAILED => self::TYPE_FAILED,
            default => self::TYPE_DONE,
        };
        $struct->data = ['requestId' => $request->getId()];

        $this->notificationService->createNotification($struct);
    }
}
