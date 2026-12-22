<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\BulkEdit\Request;

use DateTime;
use LogicException;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestStateMachine;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;
use PHPUnit\Framework\TestCase;

class RequestStateMachineTest extends TestCase
{
    private const ALLOWED = [
        ['pending_analysis', 'analysing'],
        ['pending_analysis', 'failed'],
        ['analysing', 'awaiting_confirmation'],
        ['analysing', 'failed'],
        ['awaiting_confirmation', 'queued'],
        ['awaiting_confirmation', 'cancelled'],
        ['awaiting_confirmation', 'expired'],
        ['queued', 'processing'],
        ['queued', 'failed'],
        ['processing', 'completed'],
        ['processing', 'partially_failed'],
        ['processing', 'failed'],
    ];

    private function request(string $status): BulkEditRequest
    {
        $request = new BulkEditRequest(1, 'file.xlsx');
        $request->setStatus($status);

        return $request;
    }

    public function testAllowedTransitions(): void
    {
        $machine = new RequestStateMachine();
        foreach (self::ALLOWED as [$from, $to]) {
            $request = $this->request($from);
            self::assertTrue($machine->canTransition($request, $to), "$from -> $to");
            $machine->transition($request, $to);
            self::assertSame($to, $request->getStatus());
        }
    }

    public function testEveryOtherTransitionIsForbidden(): void
    {
        $machine = new RequestStateMachine();
        foreach (BulkEditRequest::STATUSES as $from) {
            foreach (BulkEditRequest::STATUSES as $to) {
                if (\in_array([$from, $to], self::ALLOWED, true)) {
                    continue;
                }
                self::assertFalse($machine->canTransition($this->request($from), $to), "$from -> $to");
            }
        }
    }

    public function testForbiddenTransitionThrowsAndKeepsState(): void
    {
        $machine = new RequestStateMachine();
        $request = $this->request(BulkEditRequest::STATUS_PENDING_ANALYSIS);
        $before = $request->getUpdatedAt();
        try {
            $machine->transition($request, BulkEditRequest::STATUS_QUEUED);
            self::fail('Exception expected');
        } catch (LogicException $e) {
            self::assertStringContainsString('pending_analysis', $e->getMessage());
            self::assertStringContainsString('queued', $e->getMessage());
        }
        self::assertSame(BulkEditRequest::STATUS_PENDING_ANALYSIS, $request->getStatus());
        self::assertSame($before, $request->getUpdatedAt());
    }

    public function testUnknownStatusRejected(): void
    {
        $machine = new RequestStateMachine();
        self::assertFalse($machine->canTransition($this->request('analysing'), 'bogus'));
        self::assertFalse($machine->canTransition($this->request('bogus'), 'analysing'));
    }

    public function testTerminalStatesAreImmutable(): void
    {
        $machine = new RequestStateMachine();
        foreach (BulkEditRequest::TERMINAL_STATUSES as $from) {
            $request = $this->request($from);
            foreach (BulkEditRequest::STATUSES as $to) {
                self::assertFalse($machine->canTransition($request, $to), "$from -> $to");
            }
            try {
                $machine->transition($request, BulkEditRequest::STATUS_ANALYSING);
                self::fail("$from must be immutable");
            } catch (LogicException) {
                self::assertSame($from, $request->getStatus());
            }
        }
    }

    public function testTransitionUpdatesUpdatedAt(): void
    {
        $machine = new RequestStateMachine();
        $request = $this->request(BulkEditRequest::STATUS_PENDING_ANALYSIS);
        $request->setUpdatedAt(new DateTime('2000-01-01'));
        $machine->transition($request, BulkEditRequest::STATUS_ANALYSING);
        self::assertGreaterThan(new DateTime('-1 minute'), $request->getUpdatedAt());
    }

    public function testConfirmAndCancelOnlyWhenAwaitingConfirmation(): void
    {
        $machine = new RequestStateMachine();
        foreach (BulkEditRequest::STATUSES as $status) {
            $expected = BulkEditRequest::STATUS_AWAITING_CONFIRMATION === $status;
            self::assertSame(
                $expected,
                $machine->canTransition($this->request($status), BulkEditRequest::STATUS_QUEUED),
                $status
            );
            self::assertSame(
                $expected,
                $machine->canTransition($this->request($status), BulkEditRequest::STATUS_CANCELLED),
                $status
            );
        }
    }
}
