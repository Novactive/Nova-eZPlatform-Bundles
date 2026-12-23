<?php

/**
 * NovaeZSEOBundle RequestStateMachine.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request;

use DateTime;
use LogicException;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;

/**
 * Enforces the BulkEditRequest.status transitions. Pure logic: never flushes.
 */
class RequestStateMachine
{
    public function canTransition(BulkEditRequest $request, string $to): bool
    {
        $transitions = [
            BulkEditRequest::STATUS_PENDING_ANALYSIS => [
                BulkEditRequest::STATUS_ANALYSING,
                BulkEditRequest::STATUS_FAILED,
            ],
            BulkEditRequest::STATUS_ANALYSING => [
                BulkEditRequest::STATUS_AWAITING_CONFIRMATION,
                BulkEditRequest::STATUS_FAILED,
            ],
            BulkEditRequest::STATUS_AWAITING_CONFIRMATION => [
                BulkEditRequest::STATUS_QUEUED,
                BulkEditRequest::STATUS_CANCELLED,
                BulkEditRequest::STATUS_EXPIRED,
            ],
            BulkEditRequest::STATUS_QUEUED => [
                BulkEditRequest::STATUS_PROCESSING,
                BulkEditRequest::STATUS_FAILED,
            ],
            BulkEditRequest::STATUS_PROCESSING => [
                BulkEditRequest::STATUS_COMPLETED,
                BulkEditRequest::STATUS_PARTIALLY_FAILED,
                BulkEditRequest::STATUS_FAILED,
            ],
        ];

        return \in_array($to, $transitions[$request->getStatus()] ?? [], true);
    }

    /**
     * @throws LogicException
     */
    public function transition(BulkEditRequest $request, string $to): void
    {
        if (!$this->canTransition($request, $to)) {
            throw new LogicException(
                sprintf('Bulk edit request cannot move from status "%s" to "%s".', $request->getStatus(), $to)
            );
        }
        $request->setStatus($to);
        $request->setUpdatedAt(new DateTime());
    }
}
