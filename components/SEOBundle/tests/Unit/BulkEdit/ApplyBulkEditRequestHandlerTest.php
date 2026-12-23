<?php

/**
 * NovaeZSEOBundle ApplyBulkEditRequestHandlerTest.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\BulkEdit;

use Doctrine\ORM\EntityManagerInterface;
use Ibexa\Bundle\Messenger\Stamp\DeduplicateStamp;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Apply\RequestApplier;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestNotifier;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestStateMachine;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Message\ApplyBulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Message\PruneBulkEditRequests;
use Novactive\Bundle\eZSEOBundle\MessageHandler\ApplyBulkEditRequestHandler;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;
use Symfony\Component\Messenger\Stamp\StampInterface;

/**
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
#[AllowMockObjectsWithoutExpectations]
class ApplyBulkEditRequestHandlerTest extends TestCase
{
    private const REQUEST_ID = 7;

    private EntityManagerInterface&MockObject $entityManager;
    private RequestApplier&MockObject $applier;
    private RequestNotifier&MockObject $notifier;
    private MessageBusInterface&MockObject $bus;
    private ApplyBulkEditRequestHandler $handler;

    /** @var list<array{0: object, 1: StampInterface[]}> */
    private array $dispatched = [];

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->applier = $this->createMock(RequestApplier::class);
        $this->notifier = $this->createMock(RequestNotifier::class);
        $this->bus = $this->createMock(MessageBusInterface::class);
        $this->dispatched = [];
        $this->bus->method('dispatch')->willReturnCallback(function (object $message, array $stamps = []): Envelope {
            $this->dispatched[] = [$message, $stamps];

            return new Envelope($message);
        });
        $this->handler = new ApplyBulkEditRequestHandler(
            $this->entityManager,
            $this->applier,
            new RequestStateMachine(),
            $this->notifier,
            $this->bus,
            $this->createStub(LoggerInterface::class)
        );
    }

    public function testMissingOrNotApplicableRequestIsIgnored(): void
    {
        $this->entityManager->method('find')->willReturnOnConsecutiveCalls(
            null,
            $this->createRequest(BulkEditRequest::STATUS_AWAITING_CONFIRMATION),
            $this->createRequest(BulkEditRequest::STATUS_COMPLETED)
        );
        $this->applier->expects(self::never())->method('__invoke');
        $this->notifier->expects(self::never())->method(self::anything());

        for ($i = 0; $i < 3; ++$i) {
            ($this->handler)(new ApplyBulkEditRequest(self::REQUEST_ID));
        }

        self::assertSame([], $this->dispatched);
    }

    public function testRedispatchesItselfWhileRowsRemain(): void
    {
        $request = $this->createRequest(BulkEditRequest::STATUS_QUEUED);
        $this->entityManager->method('find')->willReturn($request);
        $this->applier->expects(self::once())->method('__invoke')->with($request)->willReturnCallback(
            static function (BulkEditRequest $request): bool {
                $request->setStatus(BulkEditRequest::STATUS_PROCESSING);
                $request->setAppliedRows(2);

                return true;
            }
        );
        $this->notifier->expects(self::never())->method(self::anything());

        ($this->handler)(new ApplyBulkEditRequest(self::REQUEST_ID));

        self::assertCount(1, $this->dispatched);
        [$message, $stamps] = $this->dispatched[0];
        self::assertInstanceOf(ApplyBulkEditRequest::class, $message);
        self::assertSame(self::REQUEST_ID, $message->getRequestId());
        self::assertCount(2, $stamps);
        self::assertInstanceOf(DeduplicateStamp::class, $stamps[0]);
        self::assertSame('novaseo_bulk_edit_apply_7', (string) $stamps[0]->getKey());
        self::assertInstanceOf(DispatchAfterCurrentBusStamp::class, $stamps[1]);
    }

    public function testRedispatchIsDelayedWhenTheBatchMadeNoProgress(): void
    {
        $request = $this->createRequest(BulkEditRequest::STATUS_PROCESSING);
        $request->setAppliedRows(3);
        $this->entityManager->method('find')->willReturn($request);
        $this->applier->method('__invoke')->willReturn(true);

        ($this->handler)(new ApplyBulkEditRequest(self::REQUEST_ID));

        $stamps = $this->dispatched[0][1];
        self::assertCount(3, $stamps);
        self::assertInstanceOf(DelayStamp::class, $stamps[2]);
        self::assertSame(ApplyBulkEditRequestHandler::NO_PROGRESS_DELAY, $stamps[2]->getDelay());
    }

    #[DataProvider('provideFinalStatuses')]
    public function testFinishedRequestNotifiesAndPrunes(string $finalStatus, string $notification): void
    {
        $request = $this->createRequest(BulkEditRequest::STATUS_PROCESSING);
        $this->entityManager->method('find')->willReturn($request);
        $this->applier->method('__invoke')->willReturnCallback(
            static function (BulkEditRequest $request) use ($finalStatus): bool {
                $request->setStatus($finalStatus);

                return false;
            }
        );
        $this->notifier->expects(self::once())->method($notification)->with($request);

        ($this->handler)(new ApplyBulkEditRequest(self::REQUEST_ID));

        $this->assertPruneDispatched();
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function provideFinalStatuses(): iterable
    {
        yield 'completed' => [BulkEditRequest::STATUS_COMPLETED, 'notify'];
        yield 'partially failed' => [BulkEditRequest::STATUS_PARTIALLY_FAILED, 'notify'];
        yield 'failed' => [BulkEditRequest::STATUS_FAILED, 'notify'];
    }

    public function testNotificationFailureStillPrunes(): void
    {
        $request = $this->createRequest(BulkEditRequest::STATUS_PROCESSING);
        $this->entityManager->method('find')->willReturn($request);
        $this->applier->method('__invoke')->willReturnCallback(static function (BulkEditRequest $request): bool {
            $request->setStatus(BulkEditRequest::STATUS_COMPLETED);

            return false;
        });
        $this->notifier->method('notify')->willThrowException(new RuntimeException('boom'));

        ($this->handler)(new ApplyBulkEditRequest(self::REQUEST_ID));

        self::assertSame(BulkEditRequest::STATUS_COMPLETED, $request->getStatus());
        $this->assertPruneDispatched();
    }

    public function testUnexpectedExceptionFailsTheRequest(): void
    {
        $request = $this->createRequest(BulkEditRequest::STATUS_PROCESSING);
        $this->entityManager->method('find')->willReturn($request);
        $this->entityManager->method('isOpen')->willReturn(true);
        $this->entityManager->expects(self::once())->method('flush');
        $this->applier->method('__invoke')->willThrowException(new RuntimeException('lock store down'));
        $this->notifier->expects(self::once())->method('notify')->with($request);

        ($this->handler)(new ApplyBulkEditRequest(self::REQUEST_ID));

        self::assertSame(BulkEditRequest::STATUS_FAILED, $request->getStatus());
        self::assertNotNull($request->getErrorMessage());
        $this->assertPruneDispatched();
    }

    public function testExceptionIsRethrownWhenNothingCanBeRecorded(): void
    {
        $request = $this->createRequest(BulkEditRequest::STATUS_PROCESSING);
        $this->entityManager->method('find')->willReturn($request);
        $this->entityManager->method('isOpen')->willReturn(false);
        $this->applier->method('__invoke')->willThrowException(new RuntimeException('database gone'));
        $this->notifier->expects(self::never())->method(self::anything());

        $this->expectException(RuntimeException::class);
        try {
            ($this->handler)(new ApplyBulkEditRequest(self::REQUEST_ID));
        } finally {
            self::assertSame(BulkEditRequest::STATUS_PROCESSING, $request->getStatus());
            self::assertSame([], $this->dispatched);
        }
    }

    private function assertPruneDispatched(): void
    {
        self::assertCount(1, $this->dispatched);
        [$message, $stamps] = $this->dispatched[0];
        self::assertInstanceOf(PruneBulkEditRequests::class, $message);
        self::assertCount(1, $stamps);
        self::assertInstanceOf(DeduplicateStamp::class, $stamps[0]);
        self::assertSame('novaseo_bulk_edit_prune', (string) $stamps[0]->getKey());
    }

    private function createRequest(string $status): BulkEditRequest
    {
        $request = new BulkEditRequest(14, 'seo.xlsx');
        $request->setStatus($status);
        (new ReflectionProperty(BulkEditRequest::class, 'id'))->setValue($request, self::REQUEST_ID);

        return $request;
    }
}
