<?php

/**
 * NovaeZSEOBundle RequestApplier.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Apply;

use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Ibexa\Contracts\Core\Repository\PermissionResolver;
use Ibexa\Contracts\Core\Repository\Values\User\User;
use InvalidArgumentException;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\BulkEditSettings;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\AuthorResolver;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestStateMachine;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\RowReason;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRow;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRowRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;

/**
 * Applies the confirmed rows of a bulk edit request, one batch per call.
 *
 * - queued -> processing on the first call; any other status is left untouched.
 * - Up to `bulk_edit.batch_size` rows still `matched` are processed (ordered by id) by RowApplier, as the author of
 *   the request (PermissionResolver::setCurrentUserReference(); the previous user reference is ALWAYS restored
 *   afterwards, so no identity leaks into the worker). A row failure never stops the batch.
 * - Each row status is flushed right after the row (Ibexa operations are transactional on their own). Rows that are
 *   no longer `matched` are never selected again, so a re-run after a crash never re-applies a row; in the tiny
 *   window between a publication and the flush of its row, a re-run finds the new values already in place and marks
 *   the row `unchanged` (no second version).
 * - Counters (applied/unchanged/failed) are recomputed from the database after each batch; once no `matched` row is
 *   left the request is finalised: `completed` (no failed row; analysis errors are only reported in the counts),
 *   `partially_failed` (failed rows and at least one applied/unchanged row) or `failed` (only failed rows).
 *
 * Concurrency (two requests targeting the same content are processed in order, the later one wins):
 * - ordering: a row is not selected while an OLDER request (smaller id, i.e. uploaded before) still `queued` or
 *   `processing` has a `matched` row on the same content; it stays `matched` and is applied by a later batch, after
 *   the older request, so the newer request wins;
 * - mutual exclusion: when a LockFactory is given, a non-blocking lock `novaseo_bulk_edit_content_<contentId>` is
 *   taken around the draft/update/publish of each row; a row whose content is locked is left `matched` for a later
 *   batch. This covers the race the ordering rule cannot see (an older request queued while a newer one is applying
 *   the same content). Wire a lock factory shared by all the workers (e.g. the Ibexa Messenger DBAL one).
 * A batch may therefore make no progress (every selected row deferred); the applier still returns true and the
 * caller is expected to retry later (see ApplyBulkEditRequestHandler).
 *
 * Never uses the request stack, the current siteaccess nor URL generation (it runs in a worker).
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class RequestApplier
{
    public const REASON_AUTHOR_NOT_FOUND = 'bulk_edit.error.author_not_found';
    public const REASON_ALL_ROWS_FAILED = 'bulk_edit.error.all_rows_failed';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RequestStateMachine $stateMachine,
        private readonly AuthorResolver $authorResolver,
        private readonly PermissionResolver $permissionResolver,
        private readonly RowApplier $rowApplier,
        private readonly BulkEditSettings $settings,
        private readonly PermissionResolver $authorPermissionResolver,
        private readonly ?LockFactory $lockFactory = null,
        private readonly LoggerInterface $logger = new NullLogger()
    ) {
    }

    /**
     * Processes one batch of matched rows. Returns true when `matched` rows remain (another batch is needed), false
     * when the request is finalised or not applicable (not queued/processing).
     *
     * @throws InvalidArgumentException when the request has not been persisted
     */
    public function __invoke(BulkEditRequest $request): bool
    {
        $requestId = $request->getId();
        if (null === $requestId) {
            throw new InvalidArgumentException('The bulk edit request must be persisted before being applied.');
        }
        if (BulkEditRequest::STATUS_QUEUED === $request->getStatus()) {
            $this->stateMachine->transition($request, BulkEditRequest::STATUS_PROCESSING);
            $this->entityManager->flush();
        }
        if (BulkEditRequest::STATUS_PROCESSING !== $request->getStatus()) {
            return false;
        }

        $rows = $this->findBatch($requestId);
        if ([] !== $rows) {
            $author = $this->authorResolver->load($request->getAuthorId());
            if (null === $author) {
                $this->failRequest(
                    $request,
                    RowReason::encode(self::REASON_AUTHOR_NOT_FOUND, ['%id%' => $request->getAuthorId()])
                );

                return false;
            }
            $this->applyRowsAs($author, $rows);
        }

        $counts = $this->updateCounters($request);
        if (($counts[BulkEditRow::STATUS_MATCHED] ?? 0) > 0) {
            $this->entityManager->flush();

            return true;
        }
        $this->finalise($request);

        return false;
    }

    /**
     * @param BulkEditRow[] $rows
     */
    private function applyRowsAs(User $author, array $rows): void
    {
        $previousUser = $this->permissionResolver->getCurrentUserReference();
        $this->permissionResolver->setCurrentUserReference($author);
        $this->authorPermissionResolver->setCurrentUserReference($author);
        try {
            foreach ($rows as $row) {
                if ($this->applyRowLocked($row)) {
                    $this->entityManager->flush();
                }
            }
        } finally {
            $this->permissionResolver->setCurrentUserReference($previousUser);
        }
    }

    /**
     * @return BulkEditRow[]
     */
    private function findBatch(int $requestId): array
    {
        $olderMatchedRows = $this->entityManager->createQueryBuilder()
            ->select('o.id')
            ->from(BulkEditRow::class, 'o')
            ->join('o.request', 'q')
            ->where('o.contentId = r.contentId')
            ->andWhere('o.status = :matched')
            ->andWhere('q.id < :request')
            ->andWhere('q.status IN (:active)');

        return $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(BulkEditRow::class, 'r')
            ->where('r.request = :request')
            ->andWhere('r.status = :matched')
            ->andWhere(sprintf('NOT EXISTS (%s)', $olderMatchedRows->getDQL()))
            ->orderBy('r.id', 'ASC')
            ->setParameter('request', $requestId)
            ->setParameter('matched', BulkEditRow::STATUS_MATCHED)
            ->setParameter('active', BulkEditRequest::APPLY_STATUSES)
            ->setMaxResults($this->settings->getBatchSize())
            ->getQuery()
            ->getResult();
    }

    /**
     * @return bool false when the content is locked by another process (row left `matched` for a later batch)
     */
    private function applyRowLocked(BulkEditRow $row): bool
    {
        if (null === $this->lockFactory || null === $row->getContentId()) {
            ($this->rowApplier)($row);

            return true;
        }
        $lock = $this->lockFactory->createLock('novaseo_bulk_edit_content_'.$row->getContentId(), 300.0);
        if (!$lock->acquire()) {
            $this->logger->info(
                sprintf('Bulk edit row #%d deferred: content #%d is locked.', $row->getId(), $row->getContentId())
            );

            return false;
        }
        try {
            ($this->rowApplier)($row);
        } finally {
            $lock->release();
        }

        return true;
    }

    /**
     * @return array<string, int> row status => number of rows of the request
     */
    private function updateCounters(BulkEditRequest $request): array
    {
        /** @var BulkEditRowRepository $repository */
        $repository = $this->entityManager->getRepository(BulkEditRow::class);
        $counts = $repository->countByStatus((int) $request->getId());
        $request->setAppliedRows($counts[BulkEditRow::STATUS_APPLIED] ?? 0);
        $request->setUnchangedRows($counts[BulkEditRow::STATUS_UNCHANGED] ?? 0);
        $request->setFailedRows($counts[BulkEditRow::STATUS_FAILED] ?? 0);
        // progress marker: stalled detection relies on updatedAt moving while a worker is alive
        $request->setUpdatedAt(new DateTime());

        return $counts;
    }

    private function finalise(BulkEditRequest $request): void
    {
        $succeeded = $request->getAppliedRows() + $request->getUnchangedRows();
        if (0 === $request->getFailedRows()) {
            $this->stateMachine->transition($request, BulkEditRequest::STATUS_COMPLETED);
        } elseif ($succeeded > 0) {
            $this->stateMachine->transition($request, BulkEditRequest::STATUS_PARTIALLY_FAILED);
        } else {
            $request->setErrorMessage(RowReason::encode(self::REASON_ALL_ROWS_FAILED));
            $this->stateMachine->transition($request, BulkEditRequest::STATUS_FAILED);
        }
        $this->entityManager->flush();
    }

    private function failRequest(BulkEditRequest $request, string $message): void
    {
        $this->updateCounters($request);
        $request->setErrorMessage($message);
        $this->stateMachine->transition($request, BulkEditRequest::STATUS_FAILED);
        $this->entityManager->flush();
    }
}
