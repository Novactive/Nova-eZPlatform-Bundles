<?php

/**
 * NovaeZSEOBundle RequestPager.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRow;
use Pagerfanta\Doctrine\ORM\QueryAdapter;
use Pagerfanta\Pagerfanta;

/**
 * Paginated lists of the back-office pages: the requests history and the rows of a request.
 */
class RequestPager
{
    public function __construct(private readonly EntityManagerInterface $entityManager)
    {
    }

    /**
     * Newest first; only the requests of the given author when one is given.
     *
     * @return Pagerfanta<BulkEditRequest>
     */
    public function getRequests(?int $authorId, int $page): Pagerfanta
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(BulkEditRequest::class, 'r')
            ->orderBy('r.createdAt', 'DESC')
            ->addOrderBy('r.id', 'DESC');
        if (null !== $authorId) {
            $queryBuilder->andWhere('r.authorId = :author')->setParameter('author', $authorId);
        }

        return $this->paginate($queryBuilder, 20, $page);
    }

    /**
     * In file order; only the rows of the given status when one is given.
     *
     * @return Pagerfanta<BulkEditRow>
     */
    public function getRows(BulkEditRequest $request, ?string $status, int $page): Pagerfanta
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('w')
            ->from(BulkEditRow::class, 'w')
            ->where('w.request = :request')
            ->setParameter('request', $request)
            ->orderBy('w.lineNumber', 'ASC');
        if (null !== $status) {
            $queryBuilder->andWhere('w.status = :status')->setParameter('status', $status);
        }

        return $this->paginate($queryBuilder, 50, $page);
    }

    private function paginate(QueryBuilder $queryBuilder, int $perPage, int $page): Pagerfanta
    {
        $pager = new Pagerfanta(new QueryAdapter($queryBuilder, false));
        $pager->setMaxPerPage($perPage);
        $pager->setNormalizeOutOfRangePages(true);
        $pager->setCurrentPage($page);

        return $pager;
    }
}
