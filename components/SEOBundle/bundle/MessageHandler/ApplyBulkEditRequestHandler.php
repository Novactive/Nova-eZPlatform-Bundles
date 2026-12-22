<?php

/**
 * NovaeZSEOBundle ApplyBulkEditRequestHandler.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Ibexa\Bundle\Messenger\Stamp\DeduplicateStamp;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Apply\RequestApplier;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestNotifier;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestStateMachine;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\RowReason;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Message\ApplyBulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Message\PruneBulkEditRequests;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Handler\MessageHandlerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;
use Throwable;

/**
 * Applies a confirmed bulk edit request in the background, one batch per message.
 *
 * - Rows remain: a new ApplyBulkEditRequest is dispatched with the per-request DeduplicateStamp key used on
 *   confirmation AND a DispatchAfterCurrentBusStamp. The Ibexa
 *   DeduplicateMiddleware keeps the lock of the message being handled until its handling is over: dispatched
 *   immediately, the next message would be silently dropped (lock still held). With DispatchAfterCurrentBusStamp it
 *   is sent once the current message is fully handled and its lock released, so at most one message per request
 *   is queued or running. When the batch made no progress (rows deferred behind an older request or a content
 *   lock, see RequestApplier) the next message also gets a DelayStamp, to avoid a busy loop.
 * - Finished: the author is notified (done for completed / partially failed, failed otherwise) and
 *   PruneBulkEditRequests is dispatched with its DeduplicateStamp.
 * - Unexpected exception: logged, the request goes to `failed` (with an error message), the author is notified and
 *   the prune message dispatched. The exception is NOT rethrown: a Messenger retry would re-run the same failing
 *   batch, and rows already treated are kept anyway. Only when the entity manager is closed (database failure,
 *   nothing can be recorded) the exception is rethrown so Messenger retries the message; applying is idempotent
 *   (rows no longer `matched` are skipped), so a retry never applies a row twice.
 */
class ApplyBulkEditRequestHandler implements MessageHandlerInterface
{
    public const NO_PROGRESS_DELAY = 10000;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RequestApplier $applier,
        private readonly RequestStateMachine $stateMachine,
        private readonly RequestNotifier $notifier,
        private readonly MessageBusInterface $bus,
        private readonly LoggerInterface $logger
    ) {
    }

    public function __invoke(ApplyBulkEditRequest $message): void
    {
        $requestId = $message->getRequestId();
        $request = $this->entityManager->find(BulkEditRequest::class, $requestId);
        if (
            !$request instanceof BulkEditRequest ||
            !\in_array($request->getStatus(), BulkEditRequest::APPLY_STATUSES, true)
        ) {
            $this->logger->warning(
                sprintf('Bulk edit request #%d ignored: not found or not queued/processing.', $requestId)
            );

            return;
        }

        try {
            $treatedBefore = $this->countTreatedRows($request);
            if (($this->applier)($request)) {
                $this->dispatchNextBatch($requestId, $this->countTreatedRows($request) > $treatedBefore);

                return;
            }
            $this->finish($request);
        } catch (Throwable $exception) {
            $this->logger->error(
                sprintf('Application of bulk edit request #%d failed: %s', $requestId, $exception->getMessage()),
                ['exception' => $exception]
            );
            if (!$this->entityManager->isOpen()) {
                throw $exception;
            }
            $this->fail($requestId);
        }
    }

    private function countTreatedRows(BulkEditRequest $request): int
    {
        return $request->getAppliedRows() + $request->getUnchangedRows() + $request->getFailedRows();
    }

    private function dispatchNextBatch(int $requestId, bool $progressed): void
    {
        $message = new ApplyBulkEditRequest($requestId);
        $stamps = [
            new DeduplicateStamp($message->getDeduplicationKey()),
            new DispatchAfterCurrentBusStamp(),
        ];
        if (!$progressed) {
            $stamps[] = new DelayStamp(self::NO_PROGRESS_DELAY);
        }
        $this->bus->dispatch($message, $stamps);
    }

    /**
     * The request is in a terminal state (completed, partially_failed or failed) or was left untouched.
     */
    private function finish(BulkEditRequest $request): void
    {
        if (!$request->isTerminal()) {
            return;
        }
        try {
            $this->notifier->notify($request);
        } catch (Throwable $exception) {
            // the request itself is finished: a notification failure must not turn it into a failed request
            $this->logger->error(
                sprintf(
                    'Unable to notify the author of bulk edit request #%d: %s',
                    $request->getId(),
                    $exception->getMessage()
                ),
                ['exception' => $exception]
            );
        }
        $this->dispatchPrune();
    }

    /**
     * Never throws: a failure while handling a failure is only logged.
     */
    private function fail(int $requestId): void
    {
        try {
            $request = $this->entityManager->find(BulkEditRequest::class, $requestId);
            if (!$request instanceof BulkEditRequest) {
                return;
            }
            if (\in_array($request->getStatus(), BulkEditRequest::APPLY_STATUSES, true)) {
                $this->stateMachine->transition($request, BulkEditRequest::STATUS_FAILED);
                $request->setErrorMessage(RowReason::encode('bulk_edit.error.application_failed'));
                $this->entityManager->flush();
            }
            if (BulkEditRequest::STATUS_FAILED !== $request->getStatus()) {
                return;
            }
            $this->notifier->notify($request);
            $this->dispatchPrune();
        } catch (Throwable $exception) {
            $this->logger->critical(
                sprintf('Unable to mark bulk edit request #%d as failed: %s', $requestId, $exception->getMessage()),
                ['exception' => $exception]
            );
        }
    }

    private function dispatchPrune(): void
    {
        $this->bus->dispatch(
            new PruneBulkEditRequests(),
            [new DeduplicateStamp(PruneBulkEditRequests::DEDUPLICATION_KEY)]
        );
    }
}
