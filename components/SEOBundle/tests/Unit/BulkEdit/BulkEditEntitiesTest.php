<?php

/**
 * NovaeZSEOBundle BulkEditEntitiesTest.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @author    Novactive <m.bouchaala@novactive.com>
 * @copyright 2015 Novactive
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\BulkEdit;

use Doctrine\Common\Annotations\AnnotationReader;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\Driver\AnnotationDriver;
use Doctrine\ORM\Mapping\MappingException;
use Doctrine\Persistence\Mapping\RuntimeReflectionService;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRow;
use PHPUnit\Framework\TestCase;

class BulkEditEntitiesTest extends TestCase
{
    public function testRequestDefaults(): void
    {
        $request = new BulkEditRequest(42, 'seo.xlsx');
        self::assertNull($request->getId());
        self::assertSame(42, $request->getAuthorId());
        self::assertSame('seo.xlsx', $request->getOriginalFileName());
        self::assertSame(BulkEditRequest::STATUS_PENDING_ANALYSIS, $request->getStatus());
        self::assertSame(0, $request->getTotalRows());
        self::assertSame(0, $request->getMatchedRows());
        self::assertSame(0, $request->getErrorRows());
        self::assertSame(0, $request->getAppliedRows());
        self::assertSame(0, $request->getUnchangedRows());
        self::assertSame(0, $request->getFailedRows());
        self::assertNull($request->getExpiresAt());
        self::assertNull($request->getErrorMessage());
    }

    public function testRequestStatusHelpers(): void
    {
        $request = new BulkEditRequest(1, 'f.xlsx');
        foreach (BulkEditRequest::STATUSES as $status) {
            $request->setStatus($status);
            $terminal = in_array($status, [
                'completed', 'partially_failed', 'failed', 'cancelled', 'expired',
            ], true);
            self::assertSame($terminal, $request->isTerminal(), $status);
            self::assertSame('awaiting_confirmation' === $status, $request->isAwaitingConfirmation(), $status);
        }
        self::assertCount(10, BulkEditRequest::STATUSES);
    }

    public function testRowDefaults(): void
    {
        $request = new BulkEditRequest(1, 'f.xlsx');
        $row = new BulkEditRow($request, 3, 'https://a.test/x', ['title' => 'T']);
        self::assertNull($row->getId());
        self::assertSame($request, $row->getRequest());
        self::assertSame(3, $row->getLineNumber());
        self::assertSame(['title' => 'T'], $row->getNewValues());
        self::assertSame([], $row->getOldValues());
        self::assertSame(BulkEditRow::STATUS_PENDING, $row->getStatus());
        self::assertFalse($row->isChangedSinceAnalysis());
        self::assertNull($row->getSiteaccess());
        self::assertNull($row->getContentId());
        self::assertNull($row->getLanguageCode());
        self::assertNull($row->getContentName());
        self::assertNull($row->getReason());
        self::assertCount(8, BulkEditRow::STATUSES);
    }

    public function testMappingIsValid(): void
    {
        $driver = new AnnotationDriver(new AnnotationReader(), [__DIR__.'/../../../bundle/Entity']);
        foreach ([BulkEditRequest::class, BulkEditRow::class] as $class) {
            $metadata = new ClassMetadata($class);
            $metadata->initializeReflection(new RuntimeReflectionService());
            try {
                $driver->loadMetadataForClass($class, $metadata);
            } catch (MappingException $e) {
                self::fail($e->getMessage());
            }
            self::assertContains('id', $metadata->getIdentifier());
        }
        $metadata = new ClassMetadata(BulkEditRow::class);
        $metadata->initializeReflection(new RuntimeReflectionService());
        $driver->loadMetadataForClass(BulkEditRow::class, $metadata);
        self::assertSame('novaseo_bulk_row', $metadata->getTableName());
        self::assertSame('CASCADE', $metadata->getAssociationMapping('request')['joinColumns'][0]['onDelete']);
        self::assertCount(2, $metadata->table['indexes']);
    }
}
