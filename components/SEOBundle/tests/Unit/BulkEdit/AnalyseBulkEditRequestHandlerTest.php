<?php

/**
 * NovaeZSEOBundle AnalyseBulkEditRequestHandlerTest.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\BulkEdit;

use Doctrine\ORM\EntityManagerInterface;
use Exception;
use Ibexa\Bundle\Messenger\Stamp\DeduplicateStamp;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Analysis\RequestAnalyser;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestNotifier;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestStateMachine;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Message\AnalyseBulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Message\PruneBulkEditRequests;
use Novactive\Bundle\eZSEOBundle\MessageHandler\AnalyseBulkEditRequestHandler;
use Novactive\Bundle\eZSEOBundle\Tests\Support\BulkEditSettingsTrait;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

#[AllowMockObjectsWithoutExpectations]
class AnalyseBulkEditRequestHandlerTest extends TestCase
{
    use BulkEditSettingsTrait;

    private EntityManagerInterface&MockObject $entityManager;
    private RequestAnalyser&MockObject $analyser;
    private RequestNotifier&MockObject $notifier;
    private MessageBusInterface&MockObject $bus;
    private AnalyseBulkEditRequestHandler $handler;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->analyser = $this->createMock(RequestAnalyser::class);
        $this->notifier = $this->createMock(RequestNotifier::class);
        $this->bus = $this->createMock(MessageBusInterface::class);
        $this->handler = new AnalyseBulkEditRequestHandler(
            $this->entityManager,
            $this->analyser,
            new RequestStateMachine(),
            $this->notifier,
            $this->bus,
            $this->settings(['expire_after_days' => 3]),
            $this->createMock(LoggerInterface::class)
        );
    }

    public function testSuccessNotifiesAndDispatchesDelayedPrune(): void
    {
        $request = $this->createRequest(BulkEditRequest::STATUS_PENDING_ANALYSIS);
        $this->entityManager->method('find')->willReturn($request);
        $this->analyser->expects(self::once())->method('__invoke')->with($request)->willReturnCallback(
            static function (BulkEditRequest $request): void {
                $request->setStatus(BulkEditRequest::STATUS_AWAITING_CONFIRMATION);
            }
        );
        $this->notifier->expects(self::once())->method('notify')->with($request);
        $this->bus->expects(self::once())->method('dispatch')->with(
            self::isInstanceOf(PruneBulkEditRequests::class),
            self::callback(static function (array $stamps): bool {
                return 1 === \count($stamps) &&
                    $stamps[0] instanceof DelayStamp &&
                    3 * 86400 * 1000 === $stamps[0]->getDelay();
            })
        )->willReturn(new Envelope(new PruneBulkEditRequests()));

        ($this->handler)(new AnalyseBulkEditRequest(5));
    }

    public function testFailureMarksFailedNotifiesAndPrunesWithoutRethrow(): void
    {
        $request = $this->createRequest(BulkEditRequest::STATUS_ANALYSING);
        $this->entityManager->method('find')->willReturn($request);
        $this->analyser->method('__invoke')->willThrowException(new Exception('secret SQL details'));
        $this->entityManager->expects(self::once())->method('flush');
        $this->notifier->expects(self::once())->method('notify')->with($request);
        $this->bus->expects(self::once())->method('dispatch')->with(
            self::isInstanceOf(PruneBulkEditRequests::class),
            self::callback(static function (array $stamps): bool {
                return 1 === \count($stamps) && $stamps[0] instanceof DeduplicateStamp;
            })
        )->willReturn(new Envelope(new PruneBulkEditRequests()));

        ($this->handler)(new AnalyseBulkEditRequest(5));

        self::assertSame(BulkEditRequest::STATUS_FAILED, $request->getStatus());
        self::assertNotNull($request->getErrorMessage());
        self::assertStringNotContainsString('secret', (string) $request->getErrorMessage());
    }

    public function testMissingRequestIsIgnored(): void
    {
        $this->entityManager->method('find')->willReturn(null);
        $this->analyser->expects(self::never())->method('__invoke');
        $this->bus->expects(self::never())->method('dispatch');
        $this->notifier->expects(self::never())->method('notify');

        ($this->handler)(new AnalyseBulkEditRequest(5));
    }

    public function testRequestInOtherStatusIsIgnored(): void
    {
        $this->entityManager->method('find')->willReturn(
            $this->createRequest(BulkEditRequest::STATUS_AWAITING_CONFIRMATION)
        );
        $this->analyser->expects(self::never())->method('__invoke');
        $this->bus->expects(self::never())->method('dispatch');

        ($this->handler)(new AnalyseBulkEditRequest(5));
    }

    private function createRequest(string $status): BulkEditRequest
    {
        $request = new BulkEditRequest(1, 'file.xlsx');
        $request->setStatus($status);

        return $request;
    }
}
