<?php

/**
 * NovaeZSEOBundle PruneBulkEditRequestHandler.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\History\HistoryPruner;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\History\StalledRequestDetector;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Message\PruneBulkEditRequests;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Handler\MessageHandlerInterface;

class PruneBulkEditRequestHandler implements MessageHandlerInterface
{
    public function __construct(
        private readonly HistoryPruner $historyPruner,
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
        private readonly StalledRequestDetector $stalledDetector
    ) {
    }

    public function __invoke(PruneBulkEditRequests $message): void
    {
        $counters = ($this->historyPruner)();
        $this->logger->info('SEO bulk edit history pruned.', $counters);
        $this->warnAboutStalledRequests();
    }

    private function warnAboutStalledRequests(): void
    {
        $active = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(BulkEditRequest::class, 'r')
            ->where('r.status IN (:statuses)')
            ->setParameter('statuses', BulkEditRequest::WORKER_STATUSES)
            ->getQuery()
            ->getResult();
        $stalledIds = $this->stalledDetector->stalledIds($active);
        if ([] !== $stalledIds) {
            $this->logger->warning(
                'SEO bulk edit requests are stalled: is a Messenger worker running?',
                ['stalled_ids' => $stalledIds]
            );
        }
    }
}
