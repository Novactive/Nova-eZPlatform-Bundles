<?php

/**
 * NovaeZSEOBundle BulkEditMessageProvider.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Messenger;

use Ibexa\Contracts\Messenger\Transport\MessageProviderInterface;
use Novactive\Bundle\eZSEOBundle\Message\AnalyseBulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Message\ApplyBulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Message\PruneBulkEditRequests;

/**
 * Routes every bulk edit message to the Ibexa Messenger background transport.
 */
final class BulkEditMessageProvider implements MessageProviderInterface
{
    public function getHandledClasses(): iterable
    {
        return [
            AnalyseBulkEditRequest::class,
            ApplyBulkEditRequest::class,
            PruneBulkEditRequests::class,
        ];
    }
}
