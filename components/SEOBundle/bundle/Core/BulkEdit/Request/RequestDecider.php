<?php

/**
 * NovaeZSEOBundle RequestDecider.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request;

use Doctrine\ORM\EntityManagerInterface;
use Ibexa\Bundle\Messenger\Stamp\DeduplicateStamp;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Message\ApplyBulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Message\PruneBulkEditRequests;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Applies the author's decision on an analysed request: confirm (queue the update) or cancel.
 */
class RequestDecider
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RequestStateMachine $stateMachine,
        private readonly MessageBusInterface $bus
    ) {
    }

    /**
     * Queues the request and dispatches its application. False when the request can no longer be confirmed.
     */
    public function confirm(BulkEditRequest $request): bool
    {
        $message = new ApplyBulkEditRequest((int) $request->getId());

        return $this->decide($request, BulkEditRequest::STATUS_QUEUED, $message, $message->getDeduplicationKey());
    }

    /**
     * Cancels the request and dispatches a history pruning. False when the request can no longer be cancelled.
     */
    public function cancel(BulkEditRequest $request): bool
    {
        return $this->decide(
            $request,
            BulkEditRequest::STATUS_CANCELLED,
            new PruneBulkEditRequests(),
            PruneBulkEditRequests::DEDUPLICATION_KEY
        );
    }

    private function decide(BulkEditRequest $request, string $status, object $message, string $deduplicationKey): bool
    {
        if (!$this->stateMachine->canTransition($request, $status)) {
            return false;
        }
        $this->stateMachine->transition($request, $status);
        $this->entityManager->flush();
        $this->bus->dispatch($message, [new DeduplicateStamp($deduplicationKey)]);

        return true;
    }
}
