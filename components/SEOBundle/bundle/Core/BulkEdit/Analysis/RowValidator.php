<?php

/**
 * NovaeZSEOBundle RowValidator.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Analysis;

use Novactive\Bundle\eZSEOBundle\Core\FieldType\MetaFieldConverter\SeoMetadataBooleanFieldType;
use Novactive\Bundle\eZSEOBundle\Core\Meta;
use Novactive\Bundle\eZSEOBundle\Core\MetasConfig;
use Novactive\Bundle\eZSEOBundle\Form\Type\MetaType;
use Symfony\Component\Form\FormFactoryInterface;

/**
 * Validates the new values of a bulk edit row (meta identifier => value).
 *
 * Each value goes through the very same form type as the content edit form (MetaType, hence the meta field type
 * and its constraints: select choices, JSON-LD validity, min/max length), so the rules are never duplicated.
 * Independent of Doctrine and of any request: usable from a Messenger worker.
 *
 * Empty values (empty or whitespace-only string) are ignored: they are neither validated nor kept in the
 * result, consistently with "empty cell = key absent".
 */
class RowValidator
{
    public const ERROR_INVALID_VALUE = 'bulk_edit.error.invalid_value';
    public const ERROR_INVALID_BOOLEAN = 'bulk_edit.error.invalid_boolean';

    public function __construct(private MetasConfig $metasConfig, private FormFactoryInterface $formFactory)
    {
    }

    /**
     * @param array<string, string> $newValues meta identifier (case-insensitive) => value
     */
    public function __invoke(array $newValues): RowValidationResult
    {
        $identifiers = [];
        foreach (array_keys($this->metasConfig->getAll()) as $identifier) {
            $identifiers[mb_strtolower((string) $identifier)] = (string) $identifier;
        }

        $values = [];
        $errors = [];
        foreach ($newValues as $key => $value) {
            $key = (string) $key;
            $identifier = $identifiers[mb_strtolower(trim($key))] ?? null;
            if (null === $identifier) {
                $errors[] = $this->error($key, 'bulk_edit.error.unknown_meta', ['%meta%' => $key]);

                continue;
            }
            if ('' === trim($value)) {
                continue;
            }
            if ($this->isBoolean($identifier)) {
                // kept canonical ('1' or '0') so it compares with the stored checkbox value
                $value = trim($value);
            }

            // checkbox meta: the form type maps a bool onto the string content of Meta, so it is checked here
            if ($this->isBoolean($identifier) && !\in_array($value, ['0', '1'], true)) {
                $errors[] = $this->error($identifier, self::ERROR_INVALID_BOOLEAN, ['%meta%' => $identifier]);

                continue;
            }

            $detail = $this->isBoolean($identifier) ? null : $this->validateValue($identifier, $value);
            if (null !== $detail) {
                $errors[] = $this->error($identifier, self::ERROR_INVALID_VALUE, [
                    '%meta%' => $identifier,
                    '%detail%' => $detail,
                ]);

                continue;
            }
            $values[$identifier] = $value;
        }

        return new RowValidationResult($values, $errors);
    }

    /**
     * Returns null when valid, otherwise the first violation message.
     */
    private function validateValue(string $identifier, string $value): ?string
    {
        $form = $this->formFactory->createNamed(
            $identifier,
            MetaType::class,
            new Meta($identifier, null, $this->metasConfig->getFieldType($identifier)),
            // validation runs in the Messenger worker: no session, so no CSRF token
            ['csrf_protection' => false]
        );
        $form->submit(['name' => $identifier, 'content' => $value]);
        if ($form->isValid()) {
            return null;
        }
        foreach ($form->getErrors(true) as $error) {
            return $error->getMessage();
        }

        return 'invalid value';
    }

    private function isBoolean(string $identifier): bool
    {
        return SeoMetadataBooleanFieldType::IDENTIFIER === $this->metasConfig->getFieldType($identifier);
    }

    /**
     * @param array<string, string> $params
     *
     * @return array{meta: string, key: string, params: array<string, string>}
     */
    private function error(string $meta, string $key, array $params): array
    {
        return ['meta' => $meta, 'key' => $key, 'params' => $params];
    }
}
