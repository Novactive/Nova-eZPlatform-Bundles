<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit;

use Novactive\Bundle\eZSEOBundle\Core\FieldType\MetaFieldConverter\SeoMetadataJsonLdFieldType;
use Novactive\Bundle\eZSEOBundle\Validator\Constraints\ValidJsonLd;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;

class SeoMetadataJsonLdFieldTypeTest extends TestCase
{
    public function testSupport(): void
    {
        $type = new SeoMetadataJsonLdFieldType();
        $this->assertTrue($type->support('jsonld'));
        $this->assertFalse($type->support('text'));
        $this->assertFalse($type->support('select'));
    }

    public function testFromHash(): void
    {
        $meta = (new SeoMetadataJsonLdFieldType())->fromHash(
            ['meta_name' => 'jsonld', 'meta_content' => '{"@type":"Thing"}']
        );
        $this->assertSame('jsonld', $meta->getName());
        $this->assertSame('jsonld', $meta->getFieldType());
        $this->assertSame('{"@type":"Thing"}', $meta->getContent());
    }

    public function testMapFormAddsTextareaWithConstraint(): void
    {
        $builder = $this->createMock(FormBuilderInterface::class);
        $builder->expects($this->once())
            ->method('add')
            ->with(
                'content',
                TextareaType::class,
                $this->callback(function (array $options): bool {
                    $classes = array_map('get_class', $options['constraints']);

                    return \in_array(ValidJsonLd::class, $classes, true) && '' === $options['empty_data'];
                })
            );
        (new SeoMetadataJsonLdFieldType())->mapForm($builder, ['constraints' => []]);
    }
}
