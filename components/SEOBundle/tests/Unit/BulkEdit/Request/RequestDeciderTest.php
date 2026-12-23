<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\BulkEdit\Request;

use Doctrine\ORM\EntityManagerInterface;
use Ibexa\Bundle\Messenger\Stamp\DeduplicateStamp;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestDecider;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestStateMachine;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Message\ApplyBulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Message\PruneBulkEditRequests;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

#[AllowMockObjectsWithoutExpectations]
class RequestDeciderTest extends TestCase
{
    private MockObject&EntityManagerInterface $entityManager;
    private MockObject&MessageBusInterface $bus;

    /** @var list<array{object, list<object>}> */
    private array $dispatched = [];

    protected function setUp(): void
    {
        $this->dispatched = [];
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->bus = $this->createMock(MessageBusInterface::class);
        $this->bus->method('dispatch')->willReturnCallback(
            function (object $message, array $stamps): Envelope {
                $this->dispatched[] = [$message, $stamps];

                return new Envelope($message);
            }
        );
    }

    private function decider(): RequestDecider
    {
        return new RequestDecider($this->entityManager, new RequestStateMachine(), $this->bus);
    }

    public function testConfirmQueuesAndDispatchesApply(): void
    {
        $request = $this->request(BulkEditRequest::STATUS_AWAITING_CONFIRMATION);
        $this->entityManager->expects(self::once())->method('flush');

        self::assertTrue($this->decider()->confirm($request));
        self::assertSame(BulkEditRequest::STATUS_QUEUED, $request->getStatus());
        self::assertCount(1, $this->dispatched);
        [$message, $stamps] = $this->dispatched[0];
        self::assertInstanceOf(ApplyBulkEditRequest::class, $message);
        self::assertSame(5, $message->getRequestId());
        self::assertInstanceOf(DeduplicateStamp::class, $stamps[0]);
        self::assertSame('novaseo_bulk_edit_apply_5', (string) $stamps[0]->getKey());
    }

    public function testCancelCancelsAndDispatchesPrune(): void
    {
        $request = $this->request(BulkEditRequest::STATUS_AWAITING_CONFIRMATION);
        $this->entityManager->expects(self::once())->method('flush');

        self::assertTrue($this->decider()->cancel($request));
        self::assertSame(BulkEditRequest::STATUS_CANCELLED, $request->getStatus());
        [$message, $stamps] = $this->dispatched[0];
        self::assertInstanceOf(PruneBulkEditRequests::class, $message);
        self::assertSame('novaseo_bulk_edit_prune', (string) $stamps[0]->getKey());
    }

    public function testNothingHappensInAFinalState(): void
    {
        $request = $this->request(BulkEditRequest::STATUS_COMPLETED);
        $this->entityManager->expects(self::never())->method('flush');

        self::assertFalse($this->decider()->confirm($request));
        self::assertFalse($this->decider()->cancel($request));
        self::assertSame(BulkEditRequest::STATUS_COMPLETED, $request->getStatus());
        self::assertSame([], $this->dispatched);
    }

    private function request(string $status): BulkEditRequest
    {
        $request = new BulkEditRequest(14, 'f.xlsx');
        $request->setStatus($status);
        (new ReflectionProperty(BulkEditRequest::class, 'id'))->setValue($request, 5);

        return $request;
    }
}
