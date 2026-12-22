<?php

/**
 * NovaeZSEOBundle BulkEditRowRepository.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Entity;

use Doctrine\ORM\EntityRepository;

/**
 * @extends EntityRepository<BulkEditRow>
 */
class BulkEditRowRepository extends EntityRepository
{
    /**
     * @return array<string, int> row status => number of rows of the request
     */
    public function countByStatus(int $requestId): array
    {
        $results = $this->createQueryBuilder('r')
            ->select('r.status', 'COUNT(r.id) AS total')
            ->where('r.request = :request')
            ->groupBy('r.status')
            ->setParameter('request', $requestId)
            ->getQuery()
            ->getArrayResult();

        return array_map('intval', array_column($results, 'total', 'status'));
    }
}
