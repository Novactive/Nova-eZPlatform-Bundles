<?php

/**
 * NovaeZSEOBundle ApplyBulkEditRequest.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Message;

final class ApplyBulkEditRequest
{
    public function __construct(private readonly int $requestId)
    {
    }

    public function getRequestId(): int
    {
        return $this->requestId;
    }

    /**
     * At most one application message per request is queued or running.
     */
    public function getDeduplicationKey(): string
    {
        return 'novaseo_bulk_edit_apply_'.$this->requestId;
    }
}
