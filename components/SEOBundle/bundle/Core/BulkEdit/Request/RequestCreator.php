<?php

/**
 * NovaeZSEOBundle RequestCreator.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\BulkEditSettings;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Spreadsheet\InvalidRequestFileException;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Spreadsheet\ParsedRow;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Spreadsheet\RequestFileReader;
use Novactive\Bundle\eZSEOBundle\Core\MetasConfig;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRow;
use Novactive\Bundle\eZSEOBundle\Message\AnalyseBulkEditRequest;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;

/**
 * Creates a BulkEditRequest from an uploaded XLSX file.
 *
 * The file is validated eagerly (nothing is created when invalid), then parsed once: the request and one pending
 * BulkEditRow per line are stored in a single transaction (multi-row DBAL inserts), and the analysis message is
 * dispatched after commit. The file is NOT kept nor copied: the caller (controller) owns the temporary upload and
 * must delete it once the creation returned or threw.
 */
class RequestCreator
{
    public const BATCH_SIZE = 500;

    private const MAX_URL_LENGTH = 2048;

    private const ROW_COLUMNS = [
        'request_id',
        'line_number',
        'url',
        'new_values',
        'old_values',
        'changed_since_analysis',
        'status',
    ];

    public function __construct(
        private readonly BulkEditSettings $settings,
        private readonly RequestFileReader $reader,
        private readonly MetasConfig $metasConfig,
        private readonly EntityManagerInterface $entityManager,
        private readonly MessageBusInterface $bus
    ) {
    }

    /**
     * @throws InvalidRequestFileException invalid header/structure/limits, or no data row
     */
    public function __invoke(string $filePath, string $originalFileName, int $authorId): BulkEditRequest
    {
        $maxRows = $this->settings->getMaxRows();

        // eager validation: throws before anything is created
        $identifiers = array_map('strval', array_keys($this->metasConfig->getAll()));
        $rows = ($this->reader)($filePath, $identifiers, $maxRows);

        $request = new BulkEditRequest($authorId, $originalFileName);
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();

        try {
            $this->entityManager->persist($request);
            $this->entityManager->flush();

            $total = $this->insertRows($connection, (int) $request->getId(), $rows);
            if (0 === $total) {
                throw new InvalidRequestFileException('bulk_edit.error.no_rows');
            }

            $request->setTotalRows($total);
            $this->entityManager->flush();
            $connection->commit();
        } catch (Throwable $exception) {
            $connection->rollBack();
            $this->entityManager->clear();

            throw $exception;
        }

        $this->bus->dispatch(new AnalyseBulkEditRequest((int) $request->getId()));

        return $request;
    }

    /**
     * @param iterable<ParsedRow> $rows
     */
    private function insertRows(Connection $connection, int $requestId, iterable $rows): int
    {
        $total = 0;
        $batch = [];
        foreach ($rows as $row) {
            $batch[] = $row;
            if (self::BATCH_SIZE === \count($batch)) {
                $this->insertBatch($connection, $requestId, $batch);
                $total += \count($batch);
                $batch = [];
            }
        }
        if ([] !== $batch) {
            $this->insertBatch($connection, $requestId, $batch);
            $total += \count($batch);
        }

        return $total;
    }

    /**
     * @param ParsedRow[] $batch
     */
    private function insertBatch(Connection $connection, int $requestId, array $batch): void
    {
        $placeholders = '('.implode(', ', array_fill(0, \count(self::ROW_COLUMNS), '?')).')';
        $parameters = [];
        foreach ($batch as $row) {
            $url = mb_substr($row->url, 0, self::MAX_URL_LENGTH);
            array_push(
                $parameters,
                $requestId,
                $row->lineNumber,
                $url,
                json_encode($row->values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                '[]',
                0,
                BulkEditRow::STATUS_PENDING
            );
        }

        $connection->executeStatement(
            sprintf(
                'INSERT INTO novaseo_bulk_row (%s) VALUES %s',
                implode(', ', self::ROW_COLUMNS),
                implode(', ', array_fill(0, \count($batch), $placeholders))
            ),
            $parameters
        );
    }
}
