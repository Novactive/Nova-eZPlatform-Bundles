<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\BulkEdit\Request;

use Doctrine\ORM\Configuration;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestPager;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRow;
use Pagerfanta\Doctrine\ORM\QueryAdapter;
use Pagerfanta\Pagerfanta;
use PHPUnit\Framework\TestCase;

class RequestPagerTest extends TestCase
{
    private function pager(): RequestPager
    {
        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getConfiguration')->willReturn(new Configuration());
        $entityManager->method('createQueryBuilder')->willReturnCallback(
            static fn () => new QueryBuilder($entityManager)
        );
        $entityManager->method('createQuery')->willReturnCallback(
            static fn (string $dql) => (new Query($entityManager))->setDQL($dql)
        );

        return new RequestPager($entityManager);
    }

    public function testRequestsOfAllAuthors(): void
    {
        $pager = $this->pager()->getRequests(null, 1);
        $query = $this->query($pager);

        self::assertSame(20, $pager->getMaxPerPage());
        self::assertSame(1, $pager->getCurrentPage());
        self::assertTrue($pager->getNormalizeOutOfRangePages());
        self::assertStringContainsString('FROM '.BulkEditRequest::class.' r', $query->getDQL());
        self::assertStringContainsString('ORDER BY r.createdAt DESC, r.id DESC', $query->getDQL());
        self::assertStringNotContainsString('WHERE', $query->getDQL());
    }

    public function testRequestsOfOneAuthor(): void
    {
        $query = $this->query($this->pager()->getRequests(14, 1));

        self::assertStringContainsString('WHERE r.authorId = :author', $query->getDQL());
        self::assertSame(14, $query->getParameter('author')?->getValue());
    }

    public function testRowsInFileOrderFilteredByStatus(): void
    {
        $request = new BulkEditRequest(14, 'f.xlsx');
        $pager = $this->pager()->getRows($request, BulkEditRow::STATUS_MATCHED, 1);
        $query = $this->query($pager);

        self::assertSame(50, $pager->getMaxPerPage());
        self::assertStringContainsString('FROM '.BulkEditRow::class.' w', $query->getDQL());
        self::assertStringContainsString('w.request = :request AND w.status = :status', $query->getDQL());
        self::assertStringContainsString('ORDER BY w.lineNumber ASC', $query->getDQL());
        self::assertSame($request, $query->getParameter('request')?->getValue());
        self::assertSame(BulkEditRow::STATUS_MATCHED, $query->getParameter('status')?->getValue());
    }

    public function testRowsWithoutFilter(): void
    {
        $query = $this->query($this->pager()->getRows(new BulkEditRequest(14, 'f.xlsx'), null, 1));

        self::assertStringNotContainsString(':status', $query->getDQL());
    }

    private function query(Pagerfanta $pager): Query
    {
        $adapter = $pager->getAdapter();
        self::assertInstanceOf(QueryAdapter::class, $adapter);

        return $adapter->getQuery();
    }
}
