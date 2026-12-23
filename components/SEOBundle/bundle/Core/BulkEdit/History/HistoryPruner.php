<?php

/**
 * NovaeZSEOBundle HistoryPruner.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\BulkEdit\History;

use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\BulkEditSettings;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestStateMachine;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRow;

/**
 * Expires the overdue unconfirmed requests and bounds the history. Idempotent, pure DB logic (safe in a worker).
 */
class HistoryPruner
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly RequestStateMachine $stateMachine,
        private readonly BulkEditSettings $settings
    ) {
    }

    /**
     * @return array{expired: int, deleted: int}
     */
    public function __invoke(): array
    {
        return [
            'expired' => $this->expireOverdue(),
            'deleted' => $this->deleteBeyondHistorySize(),
        ];
    }

    private function expireOverdue(): int
    {
        /** @var BulkEditRequest[] $overdue */
        $overdue = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(BulkEditRequest::class, 'r')
            ->where('r.status = :status')
            ->andWhere('r.expiresAt IS NOT NULL')
            ->andWhere('r.expiresAt < :now')
            ->setParameter('status', BulkEditRequest::STATUS_AWAITING_CONFIRMATION)
            ->setParameter('now', new DateTime())
            ->getQuery()
            ->getResult();

        foreach ($overdue as $request) {
            $this->stateMachine->transition($request, BulkEditRequest::STATUS_EXPIRED);
        }
        if ([] !== $overdue) {
            $this->entityManager->flush();
        }

        return \count($overdue);
    }

    private function deleteBeyondHistorySize(): int
    {
        // requests older than the N most recent ones (active ones occupy slots but are never deleted)
        $older = $this->entityManager->createQueryBuilder()
            ->select('r.id AS id', 'r.status AS status')
            ->from(BulkEditRequest::class, 'r')
            ->orderBy('r.createdAt', 'DESC')
            ->addOrderBy('r.id', 'DESC')
            ->setFirstResult($this->settings->getHistorySize())
            ->setMaxResults(PHP_INT_MAX)
            ->getQuery()
            ->getArrayResult();

        $ids = [];
        foreach ($older as $item) {
            if (BulkEditRequest::isTerminalStatus($item['status'])) {
                $ids[] = $item['id'];
            }
        }
        foreach (array_chunk($ids, 500) as $chunk) {
            // explicit row deletion: does not depend on the foreign key cascade being enforced by the platform
            $this->entityManager->createQueryBuilder()
                ->delete(BulkEditRow::class, 'row')
                ->where('IDENTITY(row.request) IN (:ids)')
                ->setParameter('ids', $chunk)
                ->getQuery()
                ->execute();
            $this->entityManager->createQueryBuilder()
                ->delete(BulkEditRequest::class, 'r')
                ->where('r.id IN (:ids)')
                ->setParameter('ids', $chunk)
                ->getQuery()
                ->execute();
        }

        return \count($ids);
    }
}
