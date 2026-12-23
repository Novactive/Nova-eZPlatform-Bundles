<?php

/**
 * NovaeZSEOBundle RequestCreatorTest.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\BulkEdit\Request;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestCreator;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Spreadsheet\InvalidRequestFileException;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Spreadsheet\RequestFileReader;
use Novactive\Bundle\eZSEOBundle\Core\MetasConfig;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Message\AnalyseBulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Tests\Support\BulkEditSettingsTrait;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

#[AllowMockObjectsWithoutExpectations]
class RequestCreatorTest extends TestCase
{
    use BulkEditSettingsTrait;

    /** @var string[] */
    private array $files = [];

    /** @var string[] */
    private array $events = [];

    private Connection&MockObject $connection;

    private EntityManagerInterface&MockObject $em;

    private MessageBusInterface&MockObject $bus;

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    /**
     * @param array<int, array<int, string>> $rows
     */
    private function build(array $rows): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        foreach ($rows as $r => $row) {
            foreach ($row as $c => $value) {
                $sheet->getCell([$c + 1, $r + 1])->setValueExplicit($value, DataType::TYPE_STRING);
            }
        }
        $path = tempnam(sys_get_temp_dir(), 'seo_rc_').'.xlsx';
        $this->files[] = $path;
        (new Xlsx($spreadsheet))->save($path);

        return $path;
    }

    /**
     * @param array<int, array<int, string>> $dataRows
     */
    private function fileWithRows(array $dataRows): string
    {
        return $this->build(array_merge([['url', 'title', 'description']], $dataRows));
    }

    private function creator(
        int $maxRows = 100
    ): RequestCreator {
        $metas = $this->createStub(MetasConfig::class);
        $metas->method('getAll')->willReturn(['title' => [], 'description' => []]);

        $this->connection = $this->createMock(Connection::class);
        $this->connection->method('beginTransaction')->willReturnCallback(function (): bool {
            $this->events[] = 'begin';

            return true;
        });
        $this->connection->method('commit')->willReturnCallback(function (): bool {
            $this->events[] = 'commit';

            return true;
        });
        $this->connection->method('rollBack')->willReturnCallback(function (): bool {
            $this->events[] = 'rollback';

            return true;
        });

        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->em->method('getConnection')->willReturn($this->connection);
        $this->em->method('persist')->willReturnCallback(static function (BulkEditRequest $request): void {
            $property = new ReflectionProperty(BulkEditRequest::class, 'id');
            $property->setAccessible(true);
            $property->setValue($request, 42);
        });

        $this->bus = $this->createMock(MessageBusInterface::class);

        $settings = $this->settings(['max_rows' => $maxRows]);

        return new RequestCreator($settings, new RequestFileReader(), $metas, $this->em, $this->bus);
    }

    public function testCreatesRequestInsertsRowsInBatchesAndDispatchesAfterCommit(): void
    {
        $data = [];
        for ($i = 1; $i <= 1201; ++$i) {
            $data[] = ["https://example.com/p$i/?x=1#f", "T$i", $i % 2 ? '' : 'é'];
        }
        $creator = $this->creator(5000);

        $batches = [];
        $this->connection->expects($this->exactly(3))->method('executeStatement')->willReturnCallback(
            function (string $sql, array $params) use (&$batches): int {
                $this->events[] = 'insert';
                $batches[] = [$sql, $params];

                return 1;
            }
        );
        $this->bus->expects($this->once())->method('dispatch')->willReturnCallback(
            function (object $message): Envelope {
                $this->events[] = 'dispatch';
                $this->assertInstanceOf(AnalyseBulkEditRequest::class, $message);
                $this->assertSame(42, $message->getRequestId());

                return new Envelope($message);
            }
        );

        $request = $creator($this->fileWithRows($data), 'seo.xlsx', 7);

        $this->assertSame(['begin', 'insert', 'insert', 'insert', 'commit', 'dispatch'], $this->events);
        $this->assertSame(1201, $request->getTotalRows());
        $this->assertSame(7, $request->getAuthorId());
        $this->assertSame('seo.xlsx', $request->getOriginalFileName());
        $this->assertSame(BulkEditRequest::STATUS_PENDING_ANALYSIS, $request->getStatus());

        $this->assertCount(7 * 500, $batches[0][1]);
        $this->assertCount(7 * 500, $batches[1][1]);
        $this->assertCount(201 * 7, $batches[2][1]);
        $this->assertStringContainsString('INSERT INTO novaseo_bulk_row', $batches[0][0]);
        $this->assertSame(500, substr_count($batches[0][0], '(?, ?, ?, ?, ?, ?, ?)'));
        $this->assertSame(
            [42, 2, 'https://example.com/p1/?x=1#f', '{"title":"T1"}', '[]', 0, 'pending'],
            \array_slice($batches[0][1], 0, 7)
        );
        // row 2 has a non-ascii description, kept unescaped
        $this->assertSame('{"title":"T2","description":"é"}', $batches[0][1][7 + 3]);
    }

    public function testInvalidHeaderCreatesNothing(): void
    {
        $creator = $this->creator();
        $this->connection->expects($this->never())->method('beginTransaction');
        $this->connection->expects($this->never())->method('executeStatement');
        $this->em->expects($this->never())->method('persist');
        $this->bus->expects($this->never())->method('dispatch');

        try {
            $creator($this->build([['url', 'bogus'], ['https://example.com/a', 'x']]), 'f.xlsx', 1);
            $this->fail('Expected InvalidRequestFileException');
        } catch (InvalidRequestFileException $exception) {
            $this->assertSame('bulk_edit.error.unknown_columns', $exception->getTranslationKey());
        }
        $this->assertSame([], $this->events);
    }

    public function testNoDataRowRollsBackAndDoesNotDispatch(): void
    {
        $creator = $this->creator();
        $this->connection->expects($this->never())->method('executeStatement');
        $this->bus->expects($this->never())->method('dispatch');

        try {
            $creator($this->fileWithRows([]), 'f.xlsx', 1);
            $this->fail('Expected InvalidRequestFileException');
        } catch (InvalidRequestFileException $exception) {
            $this->assertSame('bulk_edit.error.no_rows', $exception->getTranslationKey());
        }
        $this->assertSame(['begin', 'rollback'], $this->events);
    }

    public function testInsertFailureRollsBackAndDoesNotDispatch(): void
    {
        $creator = $this->creator();
        $this->connection->method('executeStatement')->willThrowException(new RuntimeException('db down'));
        $this->bus->expects($this->never())->method('dispatch');
        $this->em->expects($this->once())->method('clear');

        try {
            $creator($this->fileWithRows([['https://example.com/a', 'x', 'y']]), 'f.xlsx', 1);
            $this->fail('Expected RuntimeException');
        } catch (RuntimeException $exception) {
            $this->assertSame('db down', $exception->getMessage());
        }
        $this->assertSame(['begin', 'rollback'], $this->events);
    }
}
