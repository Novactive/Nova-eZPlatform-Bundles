<?php

/**
 * NovaeZSEOBundle BulkEditMessageProviderTest.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\BulkEdit;

use Ibexa\Contracts\Messenger\Transport\MessageProviderInterface;
use Novactive\Bundle\eZSEOBundle\Message\AnalyseBulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Message\ApplyBulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Message\PruneBulkEditRequests;
use Novactive\Bundle\eZSEOBundle\Messenger\BulkEditMessageProvider;
use PHPUnit\Framework\TestCase;

class BulkEditMessageProviderTest extends TestCase
{
    public function testProviderReturnsEveryMessage(): void
    {
        $provider = new BulkEditMessageProvider();
        $this->assertInstanceOf(MessageProviderInterface::class, $provider);
        $this->assertSame(
            [AnalyseBulkEditRequest::class, ApplyBulkEditRequest::class, PruneBulkEditRequests::class],
            iterator_to_array($provider->getHandledClasses(), false)
        );
    }

    public function testMessagesSurviveSerialization(): void
    {
        $analyse = unserialize(serialize(new AnalyseBulkEditRequest(12)));
        $apply = unserialize(serialize(new ApplyBulkEditRequest(34)));
        $this->assertSame(12, $analyse->getRequestId());
        $this->assertSame(34, $apply->getRequestId());
        $this->assertInstanceOf(PruneBulkEditRequests::class, unserialize(serialize(new PruneBulkEditRequests())));
    }
}
