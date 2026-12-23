<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit;

use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Contracts\Core\Repository\Values\Content\Field;
use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Core\MVC\Symfony\Locale\LocaleConverterInterface;
use Novactive\Bundle\eZSEOBundle\Core\FieldType\Metas\Value;
use Novactive\Bundle\eZSEOBundle\Core\Meta;
use Novactive\Bundle\eZSEOBundle\Core\MetaNameSchema;
use Novactive\Bundle\eZSEOBundle\Core\MetasConfig;
use Novactive\Bundle\eZSEOBundle\Twig\NovaeZSEOExtension;
use PHPUnit\Framework\TestCase;

class JsonLdComputeMetasTest extends TestCase
{
    public function testJsonLdIsNotResolvedNorTruncated(): void
    {
        $json = '{"@type":"Article","description":"<a|b> '.str_repeat('x', 500).'"}';

        $metasConfig = $this->createStub(MetasConfig::class);
        $metasConfig->method('getAll')->willReturn(['jsonld' => ['type' => 'jsonld']]);
        $metasConfig->method('getFieldType')->willReturn('jsonld');

        $nameSchema = $this->createMock(MetaNameSchema::class);
        $nameSchema->expects(self::never())->method('resolveMeta');

        $extension = new NovaeZSEOExtension(
            $this->createStub(Repository::class),
            $nameSchema,
            $this->createStub(ConfigResolverInterface::class),
            $this->createStub(LocaleConverterInterface::class),
            $metasConfig
        );
        $field = new Field([
            'fieldDefIdentifier' => 'metas',
            'value' => new Value(['jsonld' => new Meta('jsonld', $json, 'jsonld')]),
        ]);

        $extension->computeMetas($field, $this->createStub(Content::class));

        self::assertSame($json, $field->value->metas['jsonld']->getContent());
    }
}
