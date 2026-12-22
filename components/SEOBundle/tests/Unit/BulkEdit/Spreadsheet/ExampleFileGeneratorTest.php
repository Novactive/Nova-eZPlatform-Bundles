<?php

/**
 * NovaeZSEOBundle ExampleFileGeneratorTest.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\BulkEdit\Spreadsheet;

use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Spreadsheet\ExampleFileGenerator;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Spreadsheet\RequestFileReader;
use Novactive\Bundle\eZSEOBundle\Core\MetasConfig;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

class ExampleFileGeneratorTest extends TestCase
{
    private const METAS = [
        'title' => ['label' => 'Title'],
        'robots' => [
            'label' => 'Robots',
            'type' => 'select',
            'params' => ['choices' => ['all' => 'all', 'noindex' => 'noindex']],
        ],
        'jsonld' => ['label' => 'JSON-LD', 'type' => 'jsonld'],
        'flag' => ['label' => '=Dangerous label', 'type' => 'boolean'],
        'custom:meta' => ['label' => 'Custom'],
    ];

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

    private function generator(array $matchConfig = []): ExampleFileGenerator
    {
        $resolver = $this->createStub(ConfigResolverInterface::class);
        $resolver->method('getParameter')->willReturn(self::METAS);
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            static fn (string $id, array $parameters = []): string => $id.('' === ($parameters['%values%'] ?? '')
                ? '' : ' '.$parameters['%values%'])
        );

        return new ExampleFileGenerator(new MetasConfig($resolver), $translator, $matchConfig);
    }

    private function load(ExampleFileGenerator $generator): Spreadsheet
    {
        $path = tempnam(sys_get_temp_dir(), 'seo_ex_').'.xlsx';
        $this->files[] = $path;
        $generator->writeTo($path);

        return IOFactory::load($path);
    }

    public function testMetasSheetLayout(): void
    {
        $sheet = $this->load($this->generator())->getSheet(0);
        $this->assertSame(ExampleFileGenerator::METAS_SHEET, $sheet->getTitle());

        $this->assertSame(
            ['url', 'title', 'robots', 'jsonld', 'flag', 'custom:meta'],
            $sheet->rangeToArray('A1:F1')[0]
        );
        $hint = $sheet->rangeToArray('A2:F2')[0];
        $this->assertSame(RequestFileReader::HINT_MARKER, $hint[0]);
        $this->assertSame('Title', $hint[1]);
        $this->assertSame('=Dangerous label', $hint[4]);
        $this->assertTrue($sheet->getStyle('E2')->getQuotePrefix());
        $this->assertSame(\PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING, $sheet->getCell('E2')->getDataType());

        foreach ([3, 4] as $row) {
            $url = (string) $sheet->getCell('A'.$row)->getValue();
            $this->assertStringStartsWith('https://www.example.com/', $url);
            $this->assertNotFalse(parse_url($url, PHP_URL_HOST));
        }
        $this->assertSame('all', $sheet->getCell('C3')->getValue());
        $this->assertSame('noindex', $sheet->getCell('C4')->getValue());
        $this->assertSame(ExampleFileGenerator::SAMPLE_JSONLD, $sheet->getCell('D4')->getValue());
    }

    public function testBaseUrlUsesConfiguredHost(): void
    {
        $generator = $this->generator([
            'Compound\LogicalAnd' => [['matchers' => ['Map\Host' => ['shop.acme.test' => 'shop']], 'match' => 'shop']],
        ]);
        $sheet = $this->load($generator)->getSheet(0);

        $this->assertStringStartsWith('https://shop.acme.test/', (string) $sheet->getCell('A3')->getValue());
    }

    public function testHelpSheetListsAllMetas(): void
    {
        $sheet = $this->load($this->generator())->getSheetByName(ExampleFileGenerator::HELP_SHEET);
        $this->assertNotNull($sheet);

        $identifiers = [];
        foreach ($sheet->toArray() as $row) {
            $identifiers[] = $row[0];
        }
        foreach (array_keys(self::METAS) as $identifier) {
            $this->assertContains($identifier, $identifiers);
        }
        $robotsRow = $sheet->rangeToArray('A3:D3')[0];
        $this->assertSame('robots', $robotsRow[0]);
        $this->assertSame('select', $robotsRow[2]);
        $this->assertStringContainsString('all, noindex', $robotsRow[3]);
    }

    public function testRoundTripWithRequestFileReader(): void
    {
        $generator = $this->generator();
        $path = tempnam(sys_get_temp_dir(), 'seo_ex_').'.xlsx';
        $this->files[] = $path;
        file_put_contents($path, $generator->generate());

        $rows = iterator_to_array((new RequestFileReader())($path, array_keys(self::METAS), 100), false);
        $this->assertCount(2, $rows);
        $this->assertSame(3, $rows[0]->lineNumber);
        $this->assertSame('https://www.example.com/example-page', $rows[0]->url);
    }
}
