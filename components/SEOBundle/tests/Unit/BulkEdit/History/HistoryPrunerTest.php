<?php

/**
 * NovaeZSEOBundle HistoryPrunerTest.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\BulkEdit\History;

use DateTime;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\History\HistoryPruner;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\History\StalledRequestDetector;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestStateMachine;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRow;
use Novactive\Bundle\eZSEOBundle\Message\PruneBulkEditRequests;
use Novactive\Bundle\eZSEOBundle\MessageHandler\PruneBulkEditRequestHandler;
use Novactive\Bundle\eZSEOBundle\Tests\Support\BulkEditSettingsTrait;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class HistoryPrunerTest extends TestCase
{
    use BulkEditSettingsTrait;

    private EntityManagerInterface $entityManager;

    private int $historySize = 3;

    protected function setUp(): void
    {
        $config = ORMSetup::createAnnotationMetadataConfiguration([__DIR__.'/../../../../bundle/Entity'], true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy());
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
        $connection->executeStatement('PRAGMA foreign_keys = ON');
        $this->entityManager = new EntityManager($connection, $config);
        (new SchemaTool($this->entityManager))->createSchema([
            $this->entityManager->getClassMetadata(BulkEditRequest::class),
            $this->entityManager->getClassMetadata(BulkEditRow::class),
        ]);
    }

    public function testExpiresOnlyOverdueAwaitingConfirmation(): void
    {
        $overdue = $this->createRequest(BulkEditRequest::STATUS_AWAITING_CONFIRMATION, 1, '-1 hour');
        $future = $this->createRequest(BulkEditRequest::STATUS_AWAITING_CONFIRMATION, 2, '+1 day');
        $queued = $this->createRequest(BulkEditRequest::STATUS_QUEUED, 3, '-1 hour');
        $this->entityManager->flush();

        $result = ($this->createPruner())();

        self::assertSame(['expired' => 1, 'deleted' => 0], $result);
        self::assertSame(BulkEditRequest::STATUS_EXPIRED, $overdue->getStatus());
        self::assertSame(BulkEditRequest::STATUS_AWAITING_CONFIRMATION, $future->getStatus());
        self::assertSame(BulkEditRequest::STATUS_QUEUED, $queued->getStatus());
    }

    public function testKeepsNewestRequestsAndDeletesOlderTerminalOnes(): void
    {
        for ($i = 1; $i <= 5; ++$i) {
            $this->createRequest(BulkEditRequest::STATUS_COMPLETED, $i);
        }
        $this->entityManager->flush();

        $result = ($this->createPruner())();

        self::assertSame(2, $result['deleted']);
        self::assertSame(['5', '4', '3'], $this->getRemainingNames());
    }

    public function testNeverDeletesActiveRequests(): void
    {
        $this->createRequest(BulkEditRequest::STATUS_PROCESSING, 1);
        $this->createRequest(BulkEditRequest::STATUS_COMPLETED, 2);
        $this->createRequest(BulkEditRequest::STATUS_AWAITING_CONFIRMATION, 3);
        $this->createRequest(BulkEditRequest::STATUS_FAILED, 4);
        $this->createRequest(BulkEditRequest::STATUS_CANCELLED, 5);
        $this->createRequest(BulkEditRequest::STATUS_PENDING_ANALYSIS, 6);
        $this->entityManager->flush();

        $result = ($this->createPruner())();

        // kept: 6, 5, 4 ; older: 3 (active, kept), 2 (deleted), 1 (active, kept)
        self::assertSame(1, $result['deleted']);
        self::assertSame(['6', '5', '4', '3', '1'], $this->getRemainingNames());
    }

    public function testRowsAreRemovedWithTheirRequest(): void
    {
        for ($i = 1; $i <= 4; ++$i) {
            $request = $this->createRequest(BulkEditRequest::STATUS_COMPLETED, $i);
            $this->addRow($request);
            $this->addRow($request);
        }
        $this->entityManager->flush();

        ($this->createPruner())();

        $rowCount = (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM novaseo_bulk_row');
        self::assertSame(6, $rowCount);
        $orphans = (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM novaseo_bulk_row WHERE request_id NOT IN (SELECT id FROM novaseo_bulk_request)'
        );
        self::assertSame(0, $orphans);
    }

    public function testIsIdempotent(): void
    {
        $this->createRequest(BulkEditRequest::STATUS_AWAITING_CONFIRMATION, 1, '-1 hour');
        for ($i = 2; $i <= 6; ++$i) {
            $this->createRequest(BulkEditRequest::STATUS_COMPLETED, $i);
        }
        $this->entityManager->flush();
        $pruner = $this->createPruner();

        self::assertSame(['expired' => 1, 'deleted' => 3], $pruner());
        $remaining = $this->getRemainingNames();
        self::assertSame(['expired' => 0, 'deleted' => 0], $pruner());
        self::assertSame($remaining, $this->getRemainingNames());
    }

    public function testHandlerPrunesFlushesAndLogs(): void
    {
        $this->createRequest(BulkEditRequest::STATUS_AWAITING_CONFIRMATION, 1, '-1 hour');
        $this->entityManager->flush();
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::anything(), ['expired' => 1, 'deleted' => 0]);

        (new PruneBulkEditRequestHandler(
            $this->createPruner(),
            $this->entityManager,
            $logger,
            new StalledRequestDetector($this->settings())
        ))(
            new PruneBulkEditRequests()
        );

        $status = $this->entityManager->getConnection()->fetchOne('SELECT status FROM novaseo_bulk_request');
        self::assertSame(BulkEditRequest::STATUS_EXPIRED, $status);
    }

    public function testHandlerWarnsAboutStalledRequestsOnly(): void
    {
        $stalled = $this->createRequest(BulkEditRequest::STATUS_PROCESSING, 1);
        $stalled->setUpdatedAt(new DateTime('-2 hours'));
        $fresh = $this->createRequest(BulkEditRequest::STATUS_QUEUED, 2);
        $old = $this->createRequest(BulkEditRequest::STATUS_COMPLETED, 3);
        $old->setUpdatedAt(new DateTime('-2 hours'));
        $this->entityManager->flush();
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with(
            self::anything(),
            ['stalled_ids' => [$stalled->getId()]]
        );

        (new PruneBulkEditRequestHandler(
            $this->createPruner(),
            $this->entityManager,
            $logger,
            new StalledRequestDetector($this->settings())
        ))(new PruneBulkEditRequests());

        self::assertNotNull($fresh->getId());
    }

    private function createPruner(): HistoryPruner
    {
        return new HistoryPruner(
            $this->entityManager,
            new RequestStateMachine(),
            $this->settings(['history_size' => $this->historySize])
        );
    }

    /**
     * The original file name is the creation order (1 = oldest).
     */
    private function createRequest(string $status, int $order, ?string $expiresAt = null): BulkEditRequest
    {
        $request = new BulkEditRequest(1, (string) $order);
        $request->setStatus($status);
        $request->setCreatedAt(new DateTime(sprintf('2026-01-01 00:00:%02d', $order)));
        $request->setExpiresAt(null !== $expiresAt ? new DateTime($expiresAt) : null);
        $this->entityManager->persist($request);

        return $request;
    }

    private function addRow(BulkEditRequest $request): void
    {
        $row = new BulkEditRow($request, 2, 'https://site.test/a', ['title' => 'a']);
        $this->entityManager->persist($row);
    }

    /**
     * @return string[]
     */
    private function getRemainingNames(): array
    {
        return array_map('strval', $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT original_file_name FROM novaseo_bulk_request ORDER BY created_at DESC, id DESC'
        ));
    }
}
