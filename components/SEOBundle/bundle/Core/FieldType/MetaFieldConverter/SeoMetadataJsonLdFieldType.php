<?php

/**
 * NovaeZSEOBundle SeoMetadataJsonLdFieldType.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\FieldType\MetaFieldConverter;

use Novactive\Bundle\eZSEOBundle\Core\Meta;
use Novactive\Bundle\eZSEOBundle\Validator\Constraints\ValidJsonLd;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;

class SeoMetadataJsonLdFieldType extends SeoMetadataDefaultFieldType
{
    public const IDENTIFIER = 'jsonld';

    public function fromHash($hash): Meta
    {
        $meta = parent::fromHash($hash);
        $meta->setFieldType(self::IDENTIFIER);

        return $meta;
    }

    public function mapForm(FormBuilderInterface &$builder, array $params)
    {
        $params['empty_data'] = '';
        $params['constraints'] = array_merge($params['constraints'] ?? [], [new ValidJsonLd()]);
        $params['attr'] = array_merge($params['attr'] ?? [], [
            'rows' => 12,
            'class' => 'form-control novaseo-jsonld',
            'spellcheck' => 'false',
            'style' => 'font-family:monospace;',
        ]);
        $builder->add(
            'content',
            TextareaType::class,
            $params
        );
    }
}
