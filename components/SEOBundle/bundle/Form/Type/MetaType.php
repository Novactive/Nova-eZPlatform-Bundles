<?php

/**
 * NovaeZSEOBundle MetaType.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @author    Novactive <novaseobundle@novactive.com>
 * @copyright 2015 Novactive
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

namespace Novactive\Bundle\eZSEOBundle\Form\Type;

use Novactive\Bundle\eZSEOBundle\Core\FieldType\MetaFieldConverter\SeoMetadataFieldTypeRegistry;
use Novactive\Bundle\eZSEOBundle\Core\Meta;
use Novactive\Bundle\eZSEOBundle\Core\MetasConfig;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Form Type representing meta field type.
 */
class MetaType extends AbstractType
{
    protected SeoMetadataFieldTypeRegistry $metadataFieldTypeRegistry;
    protected MetasConfig $metasConfig;

    /**
     * Constructor.
     */
    public function __construct(
        MetasConfig $metasConfig,
        SeoMetadataFieldTypeRegistry $metadataFieldTypeRegistry
    ) {
        $this->metadataFieldTypeRegistry = $metadataFieldTypeRegistry;
        $this->metasConfig = $metasConfig;
    }

    public function getName(): string
    {
        return $this->getBlockPrefix();
    }

    public function getBlockPrefix(): string
    {
        return 'novaseo_fieldtype_metas_meta';
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $type = 'text';
        $options = [
            'label' => ucfirst($builder->getName()),
            'label_attr' => ['style' => 'font-weight:700'],
        ];

        $config = $this->metasConfig->get($builder->getName());
        if ([] !== $config) {
            $type = $this->metasConfig->getFieldType($builder->getName());
            if ('select' === $type) {
                $options = array_merge($options, $config['params']);
            }
        }

        $constraints = $this->getConstraints($config);
        $options['constraints'] = $constraints;

        $builder
            ->add('name', HiddenType::class);
        $this->metadataFieldTypeRegistry->mapForm($builder, $options, $type);
    }

    private function getConstraints(array $config)
    {
        $constraints = [];

        if (isset($config['minLength']) || isset($config['maxLength'])) {
            $constraints[] = new Length([
                'min' => $config['minLength'] ?? null,
                'max' => $config['maxLength'] ?? null,
            ]);
        }

        if (isset($config['required'])) {
            $constraints[] = new NotBlank();
        }

        return $constraints;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Meta::class,
            'cascade_validation' => false,
        ]);
    }
}
