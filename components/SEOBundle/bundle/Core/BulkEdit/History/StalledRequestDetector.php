<?php

/**
 * NovaeZSEOBundle StalledRequestDetector.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\BulkEdit\History;

use DateTimeImmutable;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\BulkEditSettings;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;

/**
 * Flags the requests a worker should be processing but that did not progress for too long (a derived state, never
 * stored). Pure computation on the entity: safe in a worker.
 */
class StalledRequestDetector
{
    public function __construct(private readonly BulkEditSettings $settings)
    {
    }

    public function isStalled(BulkEditRequest $request, ?DateTimeImmutable $now = null): bool
    {
        if (!\in_array($request->getStatus(), BulkEditRequest::WORKER_STATUSES, true)) {
            return false;
        }
        $now ??= new DateTimeImmutable();
        $threshold = $now->modify(sprintf('-%d minutes', $this->settings->getStalledAfterMinutes()));

        return DateTimeImmutable::createFromMutable($request->getUpdatedAt()) < $threshold;
    }

    /**
     * @param iterable<BulkEditRequest> $requests
     *
     * @return int[]
     */
    public function stalledIds(iterable $requests, ?DateTimeImmutable $now = null): array
    {
        $ids = [];
        foreach ($requests as $request) {
            if (null !== $request->getId() && $this->isStalled($request, $now)) {
                $ids[] = $request->getId();
            }
        }

        return $ids;
    }
}
