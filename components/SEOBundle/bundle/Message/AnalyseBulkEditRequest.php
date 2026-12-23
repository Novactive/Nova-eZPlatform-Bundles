<?php

/**
 * NovaeZSEOBundle AnalyseBulkEditRequest.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Message;

final class AnalyseBulkEditRequest
{
    public function __construct(private readonly int $requestId)
    {
    }

    public function getRequestId(): int
    {
        return $this->requestId;
    }
}
