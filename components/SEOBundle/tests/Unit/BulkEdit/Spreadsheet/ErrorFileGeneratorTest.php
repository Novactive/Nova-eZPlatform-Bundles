<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\BulkEdit\Spreadsheet;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\RowReason;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Spreadsheet\ErrorFileGenerator;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRow;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

class ErrorFileGeneratorTest extends TestCase
{
    /** @var array<array{int, string, string, ?string}> */
    private array $rows = [];

    private EntityManager $entityManager;

    protected function setUp(): void
    {
        $config = ORMSetup::createAnnotationMetadataConfiguration([__DIR__.'/../../../../bundle/Entity'], true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy());
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
        $this->entityManager = new EntityManager($connection, $config);
        (new SchemaTool($this->entityManager))->createSchema([
            $this->entityManager->getClassMetadata(BulkEditRequest::class),
            $this->entityManager->getClassMetadata(BulkEditRow::class),
        ]);
    }

    private function generator(): ErrorFileGenerator
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static fn (string $key, array $params = []) => '['.$key.($params ? ' '.json_encode($params) : '').']'
        );

        return new ErrorFileGenerator($this->entityManager, $translator);
    }

    private function generate(): string
    {
        $request = new BulkEditRequest(1, 'f.xlsx');
        $this->entityManager->persist($request);
        foreach ($this->rows as [$line, $url, $status, $reason]) {
            $row = new BulkEditRow($request, $line, $url);
            $row->setStatus($status);
            $row->setReason($reason);
            $this->entityManager->persist($row);
        }
        $this->entityManager->flush();

        return ($this->generator())($request);
    }

    private function row(int $line, string $url, string $status, ?string $reason): array
    {
        return [$line, $url, $status, $reason];
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    private function read(string $binary): array
    {
        $path = tempnam(sys_get_temp_dir(), 'errtest');
        file_put_contents($path, $binary);
        try {
            $sheet = IOFactory::load($path)->getActiveSheet();
            $data = $sheet->toArray(null, false, false, false);
        } finally {
            unlink($path);
        }

        return $data;
    }

    public function testWritesHeaderAndOneLinePerErrorRow(): void
    {
        $this->rows = [
            $this->row(
                2,
                'https://a.test/x',
                'unmatched',
                RowReason::encode('bulk_edit.error.content_not_found')
            ),
            $this->row(
                5,
                'https://a.test/y',
                'failed',
                RowReason::encode('bulk_edit.error.apply_failed', ['%detail%' => 'boom'])
            ),
            $this->row(6, 'https://a.test/z', 'duplicate', null),
        ];
        $data = $this->read($this->generate());

        self::assertCount(4, $data);
        self::assertSame(
            [
                '[bulk_edit.show.column.line]',
                '[bulk_edit.show.column.url]',
                '[bulk_edit.list.column.status]',
                '[bulk_edit.show.column.reason]',
            ],
            $data[0]
        );
        self::assertSame(2, $data[1][0]);
        self::assertSame('https://a.test/x', $data[1][1]);
        self::assertSame('[bulk_edit.row_status.unmatched]', $data[1][2]);
        self::assertSame('[bulk_edit.error.content_not_found]', $data[1][3]);
        self::assertSame('[bulk_edit.error.apply_failed {"%detail%":"boom"}]', $data[2][3]);
        self::assertSame('', (string) $data[3][3]);
    }

    public function testFormulaLikeCellsAreWrittenAsStrings(): void
    {
        $this->rows = [$this->row(2, '=HYPERLINK("http://evil")', 'invalid', '@SUM(1)')];
        $binary = $this->generate();

        $path = tempnam(sys_get_temp_dir(), 'errtest');
        file_put_contents($path, $binary);
        try {
            $sheet = IOFactory::load($path)->getActiveSheet();
        } finally {
            unlink($path);
        }
        $url = $sheet->getCell('B2');
        self::assertSame(DataType::TYPE_STRING, $url->getDataType());
        self::assertSame('=HYPERLINK("http://evil")', $url->getValue());
        self::assertTrue($url->getStyle()->getQuotePrefix());
        self::assertSame(DataType::TYPE_STRING, $sheet->getCell('D2')->getDataType());
    }

    public function testEmptyRequestProducesHeaderOnly(): void
    {
        $data = $this->read($this->generate());

        self::assertCount(1, $data);
    }
}
