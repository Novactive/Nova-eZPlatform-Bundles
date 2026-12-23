<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit;

use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Core\MVC\Symfony\Locale\LocaleConverterInterface;
use Novactive\Bundle\eZSEOBundle\Core\MetaNameSchema;
use Novactive\Bundle\eZSEOBundle\Core\MetasConfig;
use Novactive\Bundle\eZSEOBundle\Twig\NovaeZSEOExtension;
use PHPUnit\Framework\TestCase;

class JsonLdTwigFilterTest extends TestCase
{
    private function extension(): NovaeZSEOExtension
    {
        return new NovaeZSEOExtension(
            $this->createStub(Repository::class),
            $this->createStub(MetaNameSchema::class),
            $this->createStub(ConfigResolverInterface::class),
            $this->createStub(LocaleConverterInterface::class),
            new MetasConfig($this->createStub(ConfigResolverInterface::class))
        );
    }

    public function testFilterRegistered(): void
    {
        $names = array_map(static fn ($filter) => $filter->getName(), $this->extension()->getFilters());
        $this->assertContains('jsonld_novaseometas', $names);
    }

    public function testSafeOutput(): void
    {
        $out = $this->extension()->getSafeJsonLd('{"name":"</script>"}');
        $this->assertStringNotContainsString('</script>', $out);
        $this->assertSame('', $this->extension()->getSafeJsonLd(''));
        $this->assertSame('', $this->extension()->getSafeJsonLd('{bad'));
        $this->assertSame('', $this->extension()->getSafeJsonLd(null));
    }
}
