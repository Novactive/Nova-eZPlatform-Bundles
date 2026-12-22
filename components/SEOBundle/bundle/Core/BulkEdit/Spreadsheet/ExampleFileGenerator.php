<?php

/**
 * NovaeZSEOBundle ExampleFileGenerator.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Spreadsheet;

use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\RowReason;
use Novactive\Bundle\eZSEOBundle\Core\FieldType\MetaFieldConverter\SeoMetadataBooleanFieldType;
use Novactive\Bundle\eZSEOBundle\Core\FieldType\MetaFieldConverter\SeoMetadataChoiceFieldType;
use Novactive\Bundle\eZSEOBundle\Core\FieldType\MetaFieldConverter\SeoMetadataJsonLdFieldType;
use Novactive\Bundle\eZSEOBundle\Core\Helper\SpreadsheetHelper;
use Novactive\Bundle\eZSEOBundle\Core\MetasConfig;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Builds the downloadable example XLSX of the bulk edit feature.
 *
 * Sheet "Metas": row 1 = "url" + configured meta identifiers, row 2 = hint row (marker RequestFileReader::HINT_MARKER
 * then the translated meta labels; skipped on import), rows 3-4 = sample pages (absolute URLs on the project's host).
 * Sheet "Help": one line per meta (identifier, label, type, accepted values) and the general rules.
 *
 * Safe in a worker or without request: the site host is read from the siteaccess match configuration
 * (first Map\Host entry found), falling back to https://www.example.com.
 */
class ExampleFileGenerator
{
    public const METAS_SHEET = 'Metas';
    public const HELP_SHEET = 'Help';
    public const SAMPLE_JSONLD = '{"@context":"https://schema.org","@type":"WebPage"}';
    private const SAMPLE_PATHS = ['/example-page', '/example-section/another-page'];

    /**
     * @param array<mixed> $siteAccessMatchConfig value of the `ibexa.site_access.match_config` container parameter
     */
    public function __construct(
        private readonly MetasConfig $metasConfig,
        private readonly TranslatorInterface $translator,
        private readonly array $siteAccessMatchConfig = []
    ) {
    }

    /**
     * Binary contents of the example file.
     */
    public function generate(): string
    {
        return SpreadsheetHelper::toBinary('seo_example_', fn (string $path) => $this->writeTo($path));
    }

    /**
     * Writes the example file (xlsx) to $path.
     */
    public function writeTo(string $path): void
    {
        $metas = $this->metasConfig->getAll();
        $baseUrl = $this->resolveBaseUrl();

        $spreadsheet = new Spreadsheet();
        $this->buildMetasSheet($spreadsheet, $metas, $baseUrl);
        $this->buildHelpSheet($spreadsheet, $metas);
        $spreadsheet->setActiveSheetIndex(0);

        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();
    }

    /**
     * @param array<string, array<string, mixed>> $metas
     */
    private function buildMetasSheet(Spreadsheet $spreadsheet, array $metas, string $baseUrl): void
    {
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(self::METAS_SHEET);

        $header = [RequestFileReader::URL_COLUMN];
        $hint = [RequestFileReader::HINT_MARKER];
        $samples = [[], []];
        foreach (array_keys(self::SAMPLE_PATHS) as $index) {
            $samples[$index][] = $baseUrl.self::SAMPLE_PATHS[$index];
        }
        foreach ($metas as $identifier => $config) {
            $identifier = (string) $identifier;
            $header[] = $identifier;
            $hint[] = $this->label($identifier, $config);
            foreach (array_keys(self::SAMPLE_PATHS) as $index) {
                $samples[$index][] = $this->sampleValue($identifier, $config, $index, $baseUrl);
            }
        }

        foreach (array_merge([$header, $hint], $samples) as $rowIndex => $row) {
            foreach ($row as $columnIndex => $value) {
                SpreadsheetHelper::writeCell($sheet, $columnIndex + 1, $rowIndex + 1, $value);
            }
        }
        $sheet->getStyle([1, 1, \count($header), 2])->getFont()->setBold(true);
        foreach (array_keys($header) as $columnIndex) {
            $sheet->getColumnDimensionByColumn($columnIndex + 1)->setAutoSize(true);
        }
    }

    /**
     * @param array<string, array<string, mixed>> $metas
     */
    private function buildHelpSheet(Spreadsheet $spreadsheet, array $metas): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle(self::HELP_SHEET);

        $line = 1;
        $columns = ['identifier', 'label', 'type', 'accepted'];
        foreach ($columns as $index => $column) {
            SpreadsheetHelper::writeCell($sheet, $index + 1, $line, $this->trans('example.help.column.'.$column));
        }
        $sheet->getStyle([1, 1, \count($columns), 1])->getFont()->setBold(true);

        foreach ($metas as $identifier => $config) {
            ++$line;
            $identifier = (string) $identifier;
            $type = $this->metasConfig->getFieldType($identifier);
            SpreadsheetHelper::writeCell($sheet, 1, $line, $identifier);
            SpreadsheetHelper::writeCell($sheet, 2, $line, $this->label($identifier, $config));
            SpreadsheetHelper::writeCell($sheet, 3, $line, $type);
            SpreadsheetHelper::writeCell($sheet, 4, $line, $this->acceptedValues($type, $config));
        }

        $line += 2;
        SpreadsheetHelper::writeCell($sheet, 1, $line, $this->trans('example.help.rules'));
        $sheet->getStyle([1, $line, 1, $line])->getFont()->setBold(true);
        foreach (['absolute_url', 'empty_cell', 'headers', 'hint_row'] as $rule) {
            SpreadsheetHelper::writeCell($sheet, 1, ++$line, $this->trans('example.help.rule.'.$rule));
        }
        foreach ([1, 2, 3, 4] as $column) {
            $sheet->getColumnDimensionByColumn($column)->setAutoSize(true);
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function label(string $identifier, array $config): string
    {
        $label = (string) ($config['label'] ?? '');
        if ('' === $label) {
            return $identifier;
        }

        return $this->translator->trans($label);
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return string[]
     */
    private function choices(array $config): array
    {
        return array_values(array_map('strval', (array) ($config['params']['choices'] ?? [])));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function sampleValue(string $identifier, array $config, int $index, string $baseUrl): string
    {
        $type = $this->metasConfig->getFieldType($identifier);
        if (SeoMetadataBooleanFieldType::IDENTIFIER === $type) {
            return 0 === $index ? '1' : '0';
        }
        if (SeoMetadataChoiceFieldType::IDENTIFIER === $type) {
            $choices = $this->choices($config);

            return $choices[$index] ?? $choices[0] ?? '';
        }
        if (SeoMetadataJsonLdFieldType::IDENTIFIER === $type) {
            return 0 === $index ? '' : self::SAMPLE_JSONLD;
        }
        if ('canonical' === $identifier) {
            return 0 === $index ? $baseUrl.'/canonical-page' : '';
        }
        if (str_ends_with($identifier, 'image')) {
            return 0 === $index ? $baseUrl.'/images/example.jpg' : '';
        }

        return sprintf('Example %s %d', $identifier, $index + 1);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function acceptedValues(string $type, array $config): string
    {
        if (SeoMetadataBooleanFieldType::IDENTIFIER === $type) {
            return $this->trans('example.help.accepted.boolean');
        }
        if (SeoMetadataChoiceFieldType::IDENTIFIER === $type) {
            return $this->trans('example.help.accepted.select', ['%values%' => implode(', ', $this->choices($config))]);
        }
        if (SeoMetadataJsonLdFieldType::IDENTIFIER === $type) {
            return $this->trans('example.help.accepted.jsonld');
        }

        return $this->trans('example.help.accepted.text');
    }

    /**
     * @param array<string, string> $parameters
     */
    private function trans(string $key, array $parameters = []): string
    {
        return $this->translator->trans('bulk_edit.'.$key, $parameters, RowReason::TRANSLATION_DOMAIN);
    }

    /**
     * https://first-configured-host, or the fallback when the siteaccess match config has no host map.
     */
    private function resolveBaseUrl(): string
    {
        $host = $this->findHost($this->siteAccessMatchConfig);

        return null === $host ? 'https://www.example.com' : 'https://'.$host;
    }

    /**
     * Depth-first search for the first `Map\Host` (or `Map\Host` inside compound matchers) entry.
     *
     * @param array<mixed> $config
     */
    private function findHost(array $config): ?string
    {
        foreach ($config as $key => $value) {
            if (!\is_array($value)) {
                continue;
            }
            if (\is_string($key) && str_ends_with($key, 'Map\\Host')) {
                foreach (array_keys($value) as $host) {
                    $host = trim((string) $host);
                    if ('' !== $host && preg_match('/^[a-z0-9.\-]+(:\d+)?$/i', $host)) {
                        return $host;
                    }
                }
            }
            $found = $this->findHost($value);
            if (null !== $found) {
                return $found;
            }
        }

        return null;
    }
}
