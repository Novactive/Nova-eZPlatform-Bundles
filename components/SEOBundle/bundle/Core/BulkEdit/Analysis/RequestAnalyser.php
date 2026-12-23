<?php

/**
 * NovaeZSEOBundle RequestAnalyser.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Analysis;

use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Ibexa\Contracts\Core\Repository\ContentService;
use Ibexa\Contracts\Core\Repository\Exceptions\NotFoundException;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use InvalidArgumentException;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\BulkEditSettings;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestStateMachine;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\RowReason;
use Novactive\Bundle\eZSEOBundle\Core\FieldType\Metas\MetasFieldLocator;
use Novactive\Bundle\eZSEOBundle\Core\Url\UrlMatcher;
use Novactive\Bundle\eZSEOBundle\Core\Url\UrlMatchResult;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRow;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRowRepository;

/**
 * Analyses the rows of a bulk edit request: resumable and idempotent.
 *
 * pending_analysis -> analysing, then every row still `pending` is classified in batches (each batch flushed, then
 * the entity manager is cleared so memory stays flat): `invalid` / `unmatched` (UrlMatcher), `invalid` (RowValidator,
 * content without a metas field) or `matched` with siteaccess, content id, language, content name and old values.
 * Duplicates are then detected with a request-wide query, counters are computed from the database and the request
 * moves to awaiting_confirmation with its expiry date. A re-run after a crash continues over the rows still
 * `pending` and yields the same result.
 *
 * Reasons are stored with RowReason::encode() (translation key + parameters, translated only when rendered).
 * Never uses the request stack nor the current siteaccess (safe in a Messenger worker).
 * Note: as the entity manager is cleared between batches, the given BulkEditRequest may be detached and stale when
 * this method returns: read it again.
 */
class RequestAnalyser
{
    public const REASON_CONTENT_NO_METAS = 'bulk_edit.error.content_no_metas';
    public const REASON_DUPLICATE_ROW = 'bulk_edit.error.duplicate_row';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UrlMatcher $urlMatcher,
        private readonly RowValidator $rowValidator,
        private readonly RequestStateMachine $stateMachine,
        private readonly Repository $repository,
        private readonly ContentService $contentService,
        private readonly BulkEditSettings $settings,
        private readonly MetasFieldLocator $metasFieldLocator
    ) {
    }

    /**
     * Does nothing when the request is neither pending analysis nor being analysed (already analysed, terminal...).
     *
     * @throws InvalidArgumentException when the request has not been persisted
     */
    public function __invoke(BulkEditRequest $request): void
    {
        $requestId = $request->getId();
        if (null === $requestId) {
            throw new InvalidArgumentException('The bulk edit request must be persisted before its analysis.');
        }
        if (BulkEditRequest::STATUS_PENDING_ANALYSIS === $request->getStatus()) {
            $this->stateMachine->transition($request, BulkEditRequest::STATUS_ANALYSING);
            $this->entityManager->flush();
        }
        if (BulkEditRequest::STATUS_ANALYSING !== $request->getStatus()) {
            return;
        }

        $this->analysePendingRows($requestId);
        $this->markDuplicates($requestId);

        $managedRequest = $this->entityManager->find(BulkEditRequest::class, $requestId);
        if (!$managedRequest instanceof BulkEditRequest) {
            return;
        }
        $this->finalise($managedRequest);
    }

    private function analysePendingRows(int $requestId): void
    {
        $batchSize = $this->settings->getBatchSize();
        do {
            /** @var BulkEditRow[] $rows */
            $rows = $this->entityManager->createQueryBuilder()
                ->select('r')
                ->from(BulkEditRow::class, 'r')
                ->where('r.request = :request')
                ->andWhere('r.status = :status')
                ->orderBy('r.lineNumber', 'ASC')
                ->addOrderBy('r.id', 'ASC')
                ->setParameter('request', $requestId)
                ->setParameter('status', BulkEditRow::STATUS_PENDING)
                ->setMaxResults($batchSize)
                ->getQuery()
                ->getResult();

            foreach ($rows as $row) {
                $this->analyseRow($row);
            }
            $this->entityManager->flush();
            $this->entityManager->clear();
            $this->touchRequest($requestId);
        } while (\count($rows) >= $batchSize);
    }

    /**
     * Makes the progress visible (stalled detection relies on updatedAt moving while a worker is alive).
     */
    private function touchRequest(int $requestId): void
    {
        $this->entityManager->createQueryBuilder()
            ->update(BulkEditRequest::class, 'r')
            ->set('r.updatedAt', ':now')
            ->where('r.id = :id')
            ->setParameter('now', new DateTime())
            ->setParameter('id', $requestId)
            ->getQuery()
            ->execute();
    }

    private function analyseRow(BulkEditRow $row): void
    {
        $match = ($this->urlMatcher)($row->getUrl());
        $row->setSiteaccess($match->siteaccess);
        if (!$match->isMatched() || null === $match->contentId || null === $match->languageCode) {
            $this->reject(
                $row,
                $match->isMatched() ? BulkEditRow::STATUS_UNMATCHED : $match->status,
                $match->reason ?? UrlMatchResult::REASON_CONTENT_NOT_FOUND,
                $match->reasonParameters
            );

            return;
        }
        $row->setContentId($match->contentId);
        $row->setLanguageCode($match->languageCode);

        $validation = ($this->rowValidator)($row->getNewValues());
        if (!$validation->isValid()) {
            $error = $validation->getErrors()[0];
            $this->reject($row, BulkEditRow::STATUS_INVALID, $error['key'], $error['params']);

            return;
        }
        $newValues = $validation->getValues();
        $row->setNewValues($newValues);

        $content = $this->loadContent($match->contentId, $match->languageCode);
        if (null === $content) {
            $this->reject($row, BulkEditRow::STATUS_UNMATCHED, UrlMatchResult::REASON_CONTENT_NOT_FOUND);

            return;
        }
        $fieldDefinition = ($this->metasFieldLocator)($content->getContentType());
        if (null === $fieldDefinition) {
            $this->reject($row, BulkEditRow::STATUS_INVALID, self::REASON_CONTENT_NO_METAS);

            return;
        }

        $row->setContentName($content->getName($match->languageCode) ?? $content->getName());
        $row->setOldValues(
            $this->readOldValues($content, $fieldDefinition->identifier, $match->languageCode, array_keys($newValues))
        );
        $row->setStatus(BulkEditRow::STATUS_MATCHED);
        $row->setReason(null);
    }

    /**
     * Read as admin: the requester's rights are checked when applying.
     */
    private function loadContent(int $contentId, string $languageCode): ?Content
    {
        try {
            return $this->repository->sudo(
                fn (): Content => $this->contentService->loadContent($contentId, [$languageCode], null, false)
            );
        } catch (NotFoundException) {
            return null;
        }
    }

    /**
     * Current value of each given meta in the matched language ('' when the meta has no value yet).
     *
     * @param string[] $identifiers
     *
     * @return array<string, string>
     */
    private function readOldValues(
        Content $content,
        string $fieldIdentifier,
        string $languageCode,
        array $identifiers
    ): array {
        $currentValues = $this->metasFieldLocator->indexByName(
            $content->getField($fieldIdentifier, $languageCode)?->value
        );

        $oldValues = [];
        foreach ($identifiers as $identifier) {
            $oldValues[$identifier] = $currentValues[mb_strtolower((string) $identifier)] ?? '';
        }

        return $oldValues;
    }

    /**
     * Flags as duplicates all the matched rows sharing a (content, language) with another usable row of the request.
     * Rows already flagged duplicate by an interrupted run are taken into account, so a resumed run gives the same
     * result.
     */
    private function markDuplicates(int $requestId): void
    {
        $pairs = $this->entityManager->createQueryBuilder()
            ->select('r.contentId', 'r.languageCode')
            ->from(BulkEditRow::class, 'r')
            ->where('r.request = :request')
            ->andWhere('r.status IN (:statuses)')
            ->andWhere('r.contentId IS NOT NULL')
            ->groupBy('r.contentId', 'r.languageCode')
            ->having('COUNT(r.id) > 1')
            ->setParameter('request', $requestId)
            ->setParameter('statuses', [BulkEditRow::STATUS_MATCHED, BulkEditRow::STATUS_DUPLICATE])
            ->getQuery()
            ->getArrayResult();

        $reason = RowReason::encode(self::REASON_DUPLICATE_ROW);
        foreach ($pairs as $pair) {
            $this->entityManager->createQueryBuilder()
                ->update(BulkEditRow::class, 'r')
                ->set('r.status', ':duplicate')
                ->set('r.reason', ':reason')
                ->where('r.request = :request')
                ->andWhere('r.status = :matched')
                ->andWhere('r.contentId = :contentId')
                ->andWhere('r.languageCode = :languageCode')
                ->setParameter('duplicate', BulkEditRow::STATUS_DUPLICATE)
                ->setParameter('reason', $reason)
                ->setParameter('request', $requestId)
                ->setParameter('matched', BulkEditRow::STATUS_MATCHED)
                ->setParameter('contentId', (int) $pair['contentId'])
                ->setParameter('languageCode', (string) $pair['languageCode'])
                ->getQuery()
                ->execute();
        }
    }

    private function finalise(BulkEditRequest $request): void
    {
        /** @var BulkEditRowRepository $repository */
        $repository = $this->entityManager->getRepository(BulkEditRow::class);
        $counts = $repository->countByStatus((int) $request->getId());

        $errorRows = 0;
        foreach (BulkEditRow::ERROR_STATUSES as $status) {
            $errorRows += $counts[$status] ?? 0;
        }
        $request->setMatchedRows($counts[BulkEditRow::STATUS_MATCHED] ?? 0);
        $request->setErrorRows($errorRows);
        $expireAfterDays = $this->settings->getExpireAfterDays();
        $request->setExpiresAt(new DateTime(sprintf('+%d days', $expireAfterDays)));
        $this->stateMachine->transition($request, BulkEditRequest::STATUS_AWAITING_CONFIRMATION);
        $this->entityManager->flush();
    }

    /**
     * @param array<string, scalar|null> $params
     */
    private function reject(BulkEditRow $row, string $status, string $reasonKey, array $params = []): void
    {
        $row->setStatus($status);
        $row->setReason(RowReason::encode($reasonKey, $params));
        $row->setOldValues([]);
    }
}
