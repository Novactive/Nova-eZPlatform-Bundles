<?php

/**
 * NovaeZSEOBundle AnalyseBulkEditRequestHandler.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Ibexa\Bundle\Messenger\Stamp\DeduplicateStamp;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Analysis\RequestAnalyser;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\BulkEditSettings;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestNotifier;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestStateMachine;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\RowReason;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Message\AnalyseBulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Message\PruneBulkEditRequests;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Handler\MessageHandlerInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Throwable;

/**
 * Runs the analysis of a bulk edit request in the background.
 *
 * Success: the author is notified and a PruneBulkEditRequests message is dispatched with a DelayStamp of
 * `expire_after_days`, so the request expires without any cron. No DeduplicateStamp on this delayed message: the
 * lock is taken at dispatch with a short TTL (5 minutes by default) and released only once the message is handled,
 * so for a message delayed several days it would be meaningless, and its key would make the immediate prune
 * messages (same key) be silently dropped. PruneBulkEditRequests is idempotent anyway.
 *
 * Failure (any Throwable): the request moves to `failed`, the author is notified and an immediate prune message
 * is dispatched. The exception is logged and NOT rethrown: rethrowing would make Messenger retry an analysis
 * that is resumable but whose error is most likely permanent, and the request is already in a terminal state.
 *
 * The analyser clears the entity manager, so the request is always re-read before being used.
 */
class AnalyseBulkEditRequestHandler implements MessageHandlerInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RequestAnalyser $analyser,
        private readonly RequestStateMachine $stateMachine,
        private readonly RequestNotifier $notifier,
        private readonly MessageBusInterface $bus,
        private readonly BulkEditSettings $settings,
        private readonly LoggerInterface $logger
    ) {
    }

    public function __invoke(AnalyseBulkEditRequest $message): void
    {
        $requestId = $message->getRequestId();
        $request = $this->entityManager->find(BulkEditRequest::class, $requestId);
        if (
            !$request instanceof BulkEditRequest ||
            !\in_array($request->getStatus(), BulkEditRequest::ANALYSIS_STATUSES, true)
        ) {
            $this->logger->warning(
                sprintf('Bulk edit request #%d ignored: not found or not waiting for analysis.', $requestId)
            );

            return;
        }

        try {
            ($this->analyser)($request);
            $request = $this->entityManager->find(BulkEditRequest::class, $requestId);
            if ($request instanceof BulkEditRequest && $request->isAwaitingConfirmation()) {
                $this->notifier->notify($request);
                $this->bus->dispatch(new PruneBulkEditRequests(), [new DelayStamp($this->getExpirationDelay())]);
            }
        } catch (Throwable $exception) {
            $this->logger->error(
                sprintf('Analysis of bulk edit request #%d failed: %s', $requestId, $exception->getMessage()),
                ['exception' => $exception]
            );
            $this->fail($requestId);
        }
    }

    private function getExpirationDelay(): int
    {
        return $this->settings->getExpireAfterDays() * 86400000;
    }

    /**
     * Never throws: a failure while handling a failure is only logged.
     */
    private function fail(int $requestId): void
    {
        try {
            $request = $this->entityManager->find(BulkEditRequest::class, $requestId);
            if (
                !$request instanceof BulkEditRequest ||
                !\in_array($request->getStatus(), BulkEditRequest::ANALYSIS_STATUSES, true)
            ) {
                return;
            }
            $this->stateMachine->transition($request, BulkEditRequest::STATUS_FAILED);
            $request->setErrorMessage(RowReason::encode('bulk_edit.error.analysis_failed'));
            $this->entityManager->flush();
            $this->notifier->notify($request);
            $this->bus->dispatch(
                new PruneBulkEditRequests(),
                [new DeduplicateStamp(PruneBulkEditRequests::DEDUPLICATION_KEY)]
            );
        } catch (Throwable $exception) {
            $this->logger->critical(
                sprintf('Unable to mark bulk edit request #%d as failed: %s', $requestId, $exception->getMessage()),
                ['exception' => $exception]
            );
        }
    }
}
