<?php

/**
 * NovaeZSEOBundle StalledRequestDetectorTest.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\BulkEdit\History;

use DateTime;
use DateTimeImmutable;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\History\StalledRequestDetector;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Tests\Support\BulkEditSettingsTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

class StalledRequestDetectorTest extends TestCase
{
    use BulkEditSettingsTrait;

    #[DataProvider('statusProvider')]
    public function testOnlyWorkerStatusesCanBeStalled(string $status, bool $expected): void
    {
        $request = $this->createRequest($status, '2026-06-01 10:00:00');

        self::assertSame($expected, $this->createDetector(null)->isStalled($request, $this->now()));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function statusProvider(): array
    {
        $data = [];
        foreach (BulkEditRequest::STATUSES as $status) {
            $data[$status] = [$status, \in_array($status, [
                BulkEditRequest::STATUS_PENDING_ANALYSIS,
                BulkEditRequest::STATUS_ANALYSING,
                BulkEditRequest::STATUS_QUEUED,
                BulkEditRequest::STATUS_PROCESSING,
            ], true)];
        }

        return $data;
    }

    public function testDefaultThresholdIsThirtyMinutes(): void
    {
        $detector = $this->createDetector(null);

        self::assertFalse($detector->isStalled($this->createRequest('queued', '2026-06-01 11:31:00'), $this->now()));
        self::assertTrue($detector->isStalled($this->createRequest('queued', '2026-06-01 11:29:00'), $this->now()));
    }

    public function testConfiguredThresholdIsUsed(): void
    {
        $detector = $this->createDetector(5);

        $old = $this->createRequest('processing', '2026-06-01 11:50:00');
        self::assertTrue($detector->isStalled($old, $this->now()));
        $recent = $this->createRequest('processing', '2026-06-01 11:58:00');
        self::assertFalse($detector->isStalled($recent, $this->now()));
    }

    public function testStalledIdsKeepsOnlyStalledPersistedRequests(): void
    {
        $stalled = $this->createRequest('processing', '2026-06-01 09:00:00', 4);
        $fresh = $this->createRequest('processing', '2026-06-01 11:59:00', 5);
        $terminal = $this->createRequest('completed', '2026-06-01 09:00:00', 6);
        $unsaved = $this->createRequest('queued', '2026-06-01 09:00:00');

        self::assertSame(
            [4],
            $this->createDetector(null)->stalledIds([$stalled, $fresh, $terminal, $unsaved], $this->now())
        );
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-06-01 12:00:00');
    }

    private function createRequest(string $status, string $updatedAt, ?int $id = null): BulkEditRequest
    {
        $request = new BulkEditRequest(1, 'file.xlsx');
        $request->setStatus($status);
        $request->setUpdatedAt(new DateTime($updatedAt));
        if (null !== $id) {
            $property = new ReflectionProperty(BulkEditRequest::class, 'id');
            $property->setAccessible(true);
            $property->setValue($request, $id);
        }

        return $request;
    }

    private function createDetector(?int $minutes): StalledRequestDetector
    {
        return new StalledRequestDetector(
            $this->settings(null === $minutes ? [] : ['stalled_after_minutes' => $minutes])
        );
    }
}
