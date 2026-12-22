<?php

/**
 * NovaeZSEOBundle MetasFieldLocatorTest.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\FieldType\Metas;

use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Core\Repository\Values\ContentType\ContentType;
use Ibexa\Core\Repository\Values\ContentType\FieldDefinition;
use Ibexa\Core\Repository\Values\ContentType\FieldDefinitionCollection;
use Novactive\Bundle\eZSEOBundle\Core\FieldType\Metas\MetasFieldLocator;
use PHPUnit\Framework\TestCase;

class MetasFieldLocatorTest extends TestCase
{
    /**
     * @param array<string, string> $fields identifier => field type identifier
     */
    private function contentType(array $fields): ContentType
    {
        $definitions = [];
        foreach ($fields as $identifier => $type) {
            $definitions[] = new FieldDefinition(['identifier' => $identifier, 'fieldTypeIdentifier' => $type]);
        }

        return new ContentType(['fieldDefinitions' => new FieldDefinitionCollection($definitions)]);
    }

    private function locator(?string $identifier): MetasFieldLocator
    {
        $resolver = $this->createStub(ConfigResolverInterface::class);
        $resolver->method('hasParameter')->willReturn(null !== $identifier);
        $resolver->method('getParameter')->willReturn($identifier);

        return new MetasFieldLocator($resolver);
    }

    public function testFieldIsFoundByTypeWhateverItsIdentifier(): void
    {
        $definition = ($this->locator(null))(
            $this->contentType(['title' => 'ezstring', 'my_seo' => 'novaseometas'])
        );

        $this->assertSame('my_seo', $definition?->identifier);
    }

    public function testContentTypeWithoutTheFieldGivesNull(): void
    {
        // a field merely named like the configured identifier but of another type is not a metas field
        $this->assertNull(($this->locator('metas'))($this->contentType(['metas' => 'ezstring'])));
    }

    public function testConfiguredIdentifierWinsWhenSeveralFields(): void
    {
        $type = $this->contentType(['seo_a' => 'novaseometas', 'metas' => 'novaseometas']);

        foreach (['metas' => 'metas', 'other' => 'seo_a', '' => 'seo_a'] as $configured => $expected) {
            $locate = $this->locator('' === $configured ? null : $configured);
            $this->assertSame($expected, $locate($type)?->identifier);
        }
    }
}
