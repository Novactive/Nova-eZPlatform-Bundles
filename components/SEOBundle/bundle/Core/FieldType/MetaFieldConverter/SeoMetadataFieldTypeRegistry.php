<?php

/**
 * NovaeZSEOBundle SeoMetadataFieldTypeRegistry.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @author    Novactive <novaseobundle@novactive.com>
 * @copyright 2021 Novactive
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

namespace Novactive\Bundle\eZSEOBundle\Core\FieldType\MetaFieldConverter;

use Novactive\Bundle\eZSEOBundle\Core\MetasConfig;
use Symfony\Component\Form\FormBuilderInterface;

class SeoMetadataFieldTypeRegistry
{
    /** @var SeoMetadataFieldTypeInterface[] */
    protected $metaFieldTypes;

    protected MetasConfig $metasConfig;

    /**
     * SeoMetadataFieldTypeRegistry constructor.
     *
     * @param SeoMetadataFieldTypeInterface[] $metaFieldTypes
     */
    public function __construct(iterable $metaFieldTypes)
    {
        foreach ($metaFieldTypes as $metaFieldType) {
            $this->addMetaFieldType($metaFieldType);
        }
    }

    /**
     * @required
     */
    public function setMetasConfig(MetasConfig $metasConfig): void
    {
        $this->metasConfig = $metasConfig;
    }

    public function addMetaFieldType(SeoMetadataFieldTypeInterface $metaFieldType): void
    {
        $this->metaFieldTypes[] = $metaFieldType;
    }

    public function fromHash($hash): array
    {
        $metas = [];
        foreach ($hash as $hashItem) {
            if (!is_array($hashItem)) {
                continue;
            }
            $fieldType = $this->metasConfig->getFieldType($hashItem['meta_name']);
            foreach ($this->metaFieldTypes as $metaFieldType) {
                if (!$metaFieldType->support($fieldType)) {
                    continue;
                }
                $metas[] = $metaFieldType->fromHash($hashItem);
            }
        }

        return $metas;
    }

    public function mapForm(FormBuilderInterface &$builder, array $params, string $fieldType)
    {
        foreach ($this->metaFieldTypes as $metaFieldType) {
            if (!$metaFieldType->support($fieldType)) {
                continue;
            }
            $metaFieldType->mapForm($builder, $params);
        }
    }
}
