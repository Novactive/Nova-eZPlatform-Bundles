<?php

/**
 * NovaeZSEOBundle MetasFieldLocator.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\FieldType\Metas;

use Ibexa\Contracts\Core\Repository\Values\ContentType\ContentType;
use Ibexa\Contracts\Core\Repository\Values\ContentType\FieldDefinition;
use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Novactive\Bundle\eZSEOBundle\Core\FieldType\Metas\Type as MetasType;
use Novactive\Bundle\eZSEOBundle\Core\FieldType\Metas\Value as MetasValue;

/**
 * Finds the SEO metas field definition of any content type (no hard-coded content type).
 *
 * The field is detected by its field type (`novaseometas`), whatever its identifier in the content type is. When a
 * content type carries several such fields, the one named by the `fieldtype_metas_identifier` setting (the identifier
 * the bundle uses when it adds the field) wins, otherwise the first one is used. Content types without the field
 * type yield null (the row is then reported as invalid). Shared by the analyser and the applier.
 */
final class MetasFieldLocator
{
    public const CONFIG_NAMESPACE = 'nova_ezseo';
    public const CONFIG_PARAMETER = 'fieldtype_metas_identifier';

    public function __construct(private readonly ConfigResolverInterface $configResolver)
    {
    }

    public function __invoke(ContentType $contentType): ?FieldDefinition
    {
        $candidates = [];
        foreach ($contentType->getFieldDefinitions() as $definition) {
            if (MetasType::IDENTIFIER === $definition->fieldTypeIdentifier) {
                $candidates[] = $definition;
            }
        }
        if ([] === $candidates) {
            return null;
        }
        if (\count($candidates) > 1) {
            $preferred = $this->preferredIdentifier();
            foreach ($candidates as $candidate) {
                if (null !== $preferred && $candidate->identifier === $preferred) {
                    return $candidate;
                }
            }
        }

        return $candidates[0];
    }

    /**
     * @param mixed $value value of a metas field
     *
     * @return array<string, string> lower-cased meta name => content
     */
    public function indexByName(mixed $value): array
    {
        $values = [];
        if ($value instanceof MetasValue) {
            foreach ($value->metas as $meta) {
                $values[mb_strtolower($meta->getName())] = $meta->getContent();
            }
        }

        return $values;
    }

    private function preferredIdentifier(): ?string
    {
        if (!$this->configResolver->hasParameter(self::CONFIG_PARAMETER, self::CONFIG_NAMESPACE)) {
            return null;
        }
        $value = $this->configResolver->getParameter(self::CONFIG_PARAMETER, self::CONFIG_NAMESPACE);

        return \is_string($value) && '' !== $value ? $value : null;
    }
}
