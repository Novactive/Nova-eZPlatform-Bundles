<?php

/**
 * NovaeZSEOBundle RequestFileReaderTest.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\BulkEdit\Spreadsheet;

use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Spreadsheet\InvalidRequestFileException;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Spreadsheet\ParsedRow;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Spreadsheet\RequestFileReader;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * @SuppressWarnings(PHPMD.TooManyMethods)
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)
 */
class RequestFileReaderTest extends TestCase
{
    private const IDS = ['title', 'description', 'og:title', 'robots'];

    /** @var string[] */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    /**
     * @param array<int, array<int, mixed>> $rows
     */
    private function build(array $rows): string
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        foreach ($rows as $r => $row) {
            foreach ($row as $c => $value) {
                if (null === $value) {
                    continue;
                }
                $sheet->getCell([$c + 1, $r + 1])->setValueExplicit(
                    $value,
                    \is_string($value) ? DataType::TYPE_STRING : DataType::TYPE_NUMERIC
                );
            }
        }
        $path = tempnam(sys_get_temp_dir(), 'seo_rf_').'.xlsx';
        $this->files[] = $path;
        (new Xlsx($spreadsheet))->save($path);

        return $path;
    }

    /**
     * @return ParsedRow[]
     */
    private function rows(string $path, int $maxRows = 100): array
    {
        return iterator_to_array(
            (new RequestFileReader())($path, self::IDS, $maxRows),
            false
        );
    }

    private function assertRejected(string $key, callable $call, array $params = []): void
    {
        try {
            $call();
            $this->fail('Expected InvalidRequestFileException');
        } catch (InvalidRequestFileException $exception) {
            $this->assertSame($key, $exception->getTranslationKey());
            foreach ($params as $name => $value) {
                $this->assertSame($value, $exception->getTranslationParameters()[$name]);
            }
        }
    }

    public function testReadsRowsNormalisesHeadersAndOmitsEmptyCells(): void
    {
        $path = $this->build([
            ['URL', 'Title', 'OG:Title', 'robots', null, 'Description'],
            ['https://a.test/x', '  My title ', '', 'noindex', 'ignored', 123],
            [null, null, null],
            ['https://a.test/y', null, 'OG', null, null, null],
        ]);
        $rows = $this->rows($path);

        $this->assertCount(2, $rows);
        $this->assertSame(2, $rows[0]->lineNumber);
        $this->assertSame('https://a.test/x', $rows[0]->url);
        $this->assertSame(['title' => 'My title', 'robots' => 'noindex', 'description' => '123'], $rows[0]->values);
        $this->assertSame(4, $rows[1]->lineNumber);
        $this->assertSame(['og:title' => 'OG'], $rows[1]->values);
    }

    public function testSkipsHintRowOnlyWithMarker(): void
    {
        $withHint = $this->build([
            ['url', 'title'],
            [RequestFileReader::HINT_MARKER, 'Title label'],
            ['https://a.test/x', 'T'],
        ]);
        $rows = $this->rows($withHint);
        $this->assertCount(1, $rows);
        $this->assertSame(3, $rows[0]->lineNumber);

        $withoutHint = $this->build([
            ['url', 'title'],
            ['https://a.test/x', 'T'],
            ['https://a.test/y', 'U'],
        ]);
        $this->assertCount(2, $this->rows($withoutHint));
    }

    public function testRowTwoWithoutMarkerIsDataAndKeepsRealLineNumber(): void
    {
        $rows = $this->rows($this->build([
            ['url', 'title'],
            ['https://a.test/x', 'T'],
            ['https://a.test/y', 'U'],
        ]));
        $this->assertSame([2, 3], [$rows[0]->lineNumber, $rows[1]->lineNumber]);
        $this->assertSame('https://a.test/x', $rows[0]->url);
    }

    public function testHintRowIsOnlySkippedAtRowTwo(): void
    {
        $rows = $this->rows($this->build([
            ['url', 'title'],
            [RequestFileReader::HINT_MARKER, 'Title label'],
            ['https://a.test/x', 'T'],
            [RequestFileReader::HINT_MARKER, 'Late hint'],
            ['https://a.test/y', 'U'],
        ]));
        $this->assertCount(3, $rows);
        $this->assertSame([3, 4, 5], array_map(static fn (ParsedRow $row) => $row->lineNumber, $rows));
        $this->assertSame(RequestFileReader::HINT_MARKER, $rows[1]->url);
        $this->assertSame(['title' => 'Late hint'], $rows[1]->values);

        $notAtTwo = $this->rows($this->build([
            ['url', 'title'],
            ['https://a.test/x', 'T'],
            [RequestFileReader::HINT_MARKER, 'Late hint'],
        ]));
        $this->assertCount(2, $notAtTwo);
        $this->assertSame(RequestFileReader::HINT_MARKER, $notAtTwo[1]->url);
    }

    public function testHintMarkerTolerance(): void
    {
        // Cells are trimmed, so surrounding whitespace still matches the marker.
        $padded = $this->rows($this->build([
            ['url', 'title'],
            ['  '.RequestFileReader::HINT_MARKER.' ', 'label'],
            ['https://a.test/x', 'T'],
        ]));
        $this->assertCount(1, $padded);
        $this->assertSame(3, $padded[0]->lineNumber);

        // The exact marker text is required: another case is an ordinary data row.
        $otherCase = $this->rows($this->build([
            ['url', 'title'],
            [strtolower(RequestFileReader::HINT_MARKER), 'label'],
            ['https://a.test/x', 'T'],
        ]));
        $this->assertCount(2, $otherCase);
        $this->assertSame(2, $otherCase[0]->lineNumber);
    }

    public function testHintRowWithColumnsInAnyOrder(): void
    {
        $rows = $this->rows($this->build([
            ['title', 'URL'],
            ['Title label', RequestFileReader::HINT_MARKER],
            ['T', 'https://a.test/x'],
        ]));
        $this->assertCount(1, $rows);
        $this->assertSame(3, $rows[0]->lineNumber);
    }

    public function testUnmodifiedSampleRowsAreOrdinaryRowsNotAFailure(): void
    {
        $rows = $this->rows($this->build([
            ['url', 'title'],
            [RequestFileReader::HINT_MARKER, 'Title label'],
            ['https://example.com/path-1', 'Sample title'],
            ['https://example.com/path-2', 'Sample title 2'],
        ]));
        $this->assertCount(2, $rows);
        $this->assertSame([3, 4], [$rows[0]->lineNumber, $rows[1]->lineNumber]);
        $this->assertSame('https://example.com/path-1', $rows[0]->url);
    }

    public function testLineNumbersStayRealAfterHintAndBlankRows(): void
    {
        $rows = $this->rows($this->build([
            ['url', 'title'],
            [RequestFileReader::HINT_MARKER, 'Title label'],
            [null],
            ['https://a.test/x', 'T'],
        ]));
        $this->assertCount(1, $rows);
        $this->assertSame(4, $rows[0]->lineNumber);
    }

    public function testMissingUrlColumn(): void
    {
        $path = $this->build([['title'], ['x']]);
        $this->assertRejected('bulk_edit.error.missing_url_column', fn () => $this->rows($path));
    }

    public function testUnknownColumnsAreAllListed(): void
    {
        $path = $this->build([['url', 'title', 'foo', 'Bar'], ['https://a.test', 'x']]);
        $this->assertRejected(
            'bulk_edit.error.unknown_columns',
            fn () => $this->rows($path),
            ['%columns%' => 'foo, Bar']
        );
    }

    public function testValidationIsEagerBeforeRowsAreConsumed(): void
    {
        $path = $this->build([['url', 'nope'], ['https://a.test', 'x']]);
        $this->assertRejected(
            'bulk_edit.error.unknown_columns',
            fn () => (new RequestFileReader())($path, self::IDS, 10)
        );
    }

    public function testTooManyRows(): void
    {
        $data = [['url', 'title']];
        for ($i = 0; $i < 6; ++$i) {
            $data[] = ['https://a.test/'.$i, 't'];
        }
        $path = $this->build($data);
        $this->assertRejected('bulk_edit.error.too_many_rows', fn () => $this->rows($path, 5), ['%max%' => 5]);
        $this->assertCount(6, $this->rows($path, 6));
    }

    public function testStyledEmptyRowsDoNotCountAsRows(): void
    {
        $path = $this->build([['url', 'title'], ['https://a.test/1', 't'], [null], [null], ['https://a.test/2', 't']]);
        $this->assertCount(2, $this->rows($path, 2));
    }

    public function testChunkedReadingCrossesChunkBoundaries(): void
    {
        $count = RequestFileReader::CHUNK_SIZE * 2 + 7;
        $data = [['url', 'title']];
        for ($i = 1; $i <= $count; ++$i) {
            $data[] = ['https://a.test/'.$i, 't'.$i];
        }
        $rows = $this->rows($this->build($data), $count + 10);
        $this->assertCount($count, $rows);
        $this->assertSame($count + 1, $rows[$count - 1]->lineNumber);
        $this->assertSame('t'.$count, $rows[$count - 1]->values['title']);
    }

    public function testNotAnXlsx(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'seo_rf_');
        $this->files[] = $path;
        file_put_contents($path, "url,title\nfoo,bar\n");
        $this->assertRejected('bulk_edit.error.not_readable_xlsx', fn () => $this->rows($path));
        $this->assertRejected('bulk_edit.error.not_readable_xlsx', fn () => $this->rows($path.'.missing'));
    }

    public function testFormulasAreNotEvaluated(): void
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->fromArray([['url', 'title'], ['https://a.test', '=1+1']]);
        $spreadsheet->getActiveSheet()->setCellValue('B2', '=1+1');
        $path = tempnam(sys_get_temp_dir(), 'seo_rf_').'.xlsx';
        $this->files[] = $path;
        (new Xlsx($spreadsheet))->save($path);

        $rows = $this->rows($path);
        $this->assertCount(1, $rows);
        $this->assertNotSame('2', $rows[0]->values['title'] ?? null);
    }

    public function testReadFilterIsCompatibleWithPhpSpreadsheet1And5(): void
    {
        $filter = (new ReflectionMethod(RequestFileReader::class, 'createRowRangeFilter'))
            ->invoke(new RequestFileReader(), 2, 3);

        self::assertInstanceOf(IReadFilter::class, $filter);
        self::assertFalse($filter->readCell('A', 1));
        self::assertTrue($filter->readCell('A', 2, 'Metas'));
        // 1.x declares untyped parameters: any parameter type here is a fatal error with it
        foreach ((new ReflectionMethod($filter, 'readCell'))->getParameters() as $parameter) {
            self::assertFalse($parameter->hasType(), $parameter->getName());
        }
    }
}
