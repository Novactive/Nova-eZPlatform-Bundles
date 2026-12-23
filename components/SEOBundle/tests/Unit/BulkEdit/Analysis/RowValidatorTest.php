<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\BulkEdit\Analysis;

use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Analysis\RowValidator;
use Novactive\Bundle\eZSEOBundle\Core\FieldType\MetaFieldConverter\SeoMetadataBooleanFieldType;
use Novactive\Bundle\eZSEOBundle\Core\FieldType\MetaFieldConverter\SeoMetadataChoiceFieldType;
use Novactive\Bundle\eZSEOBundle\Core\FieldType\MetaFieldConverter\SeoMetadataDefaultFieldType;
use Novactive\Bundle\eZSEOBundle\Core\FieldType\MetaFieldConverter\SeoMetadataFieldTypeRegistry;
use Novactive\Bundle\eZSEOBundle\Core\FieldType\MetaFieldConverter\SeoMetadataJsonLdFieldType;
use Novactive\Bundle\eZSEOBundle\Core\MetasConfig;
use Novactive\Bundle\eZSEOBundle\Form\Type\MetaType;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\Extension\Csrf\CsrfExtension;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\Forms;
use Symfony\Component\Form\PreloadedExtension;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Component\Validator\Validation;

/**
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)
 */
class RowValidatorTest extends TestCase
{
    private function validator(): RowValidator
    {
        $resolver = $this->createStub(ConfigResolverInterface::class);
        $resolver->method('getParameter')->willReturn([
            'title' => ['label' => 'Title', 'maxLength' => 10],
            'og:title' => ['label' => 'OG title'],
            'robots' => [
                'label' => 'Robots',
                'type' => 'select',
                'params' => ['choices' => ['all' => 'all', 'noindex' => 'noindex']],
            ],
            'jsonld' => ['label' => 'JSON-LD', 'type' => 'jsonld'],
            'custom_note' => ['label' => 'Custom', 'type' => 'text'],
            'custom_flag' => ['label' => 'Flag', 'type' => 'boolean'],
            'custom_choice' => [
                'label' => 'Choice',
                'type' => 'select',
                'params' => ['choices' => ['a' => 'a', 'b' => 'b']],
            ],
        ]);
        $config = new MetasConfig($resolver);
        $registry = new SeoMetadataFieldTypeRegistry([
            new SeoMetadataDefaultFieldType(),
            new SeoMetadataBooleanFieldType(),
            new SeoMetadataChoiceFieldType(),
            new SeoMetadataJsonLdFieldType(),
        ]);
        $registry->setMetasConfig($config);
        // CSRF protection enabled like in the application, with a token manager that never validates a token
        // (the worker has no session): the validator must not depend on it
        $csrfTokenManager = $this->createStub(CsrfTokenManagerInterface::class);
        $csrfTokenManager->method('getToken')->willReturn(new CsrfToken('id', 'value'));
        $csrfTokenManager->method('isTokenValid')->willReturn(false);
        $factory = Forms::createFormFactoryBuilder()
            ->addExtension(new PreloadedExtension([new MetaType($config, $registry)], []))
            ->addExtension(new CsrfExtension($csrfTokenManager))
            ->addExtension(new ValidatorExtension(Validation::createValidator()))
            ->getFormFactory();

        return new RowValidator($config, $factory);
    }

    public function testValidValues(): void
    {
        $result = ($this->validator())([
            'title' => 'Hello',
            'robots' => 'noindex',
            'jsonld' => '{"@context":"https://schema.org","@type":"Thing"}',
        ]);
        $this->assertTrue($result->isValid());
        $this->assertSame([], $result->getErrors());
        $this->assertSame('noindex', $result->getValues()['robots']);
        $this->assertCount(3, $result->getValues());
    }

    public function testUnknownMeta(): void
    {
        $result = ($this->validator())(['nope' => 'x', 'title' => 'ok']);
        $this->assertFalse($result->isValid());
        $this->assertSame(
            [['meta' => 'nope', 'key' => 'bulk_edit.error.unknown_meta', 'params' => ['%meta%' => 'nope']]],
            $result->getErrors()
        );
        $this->assertSame(['title' => 'ok'], $result->getValues());
    }

    public function testInvalidRobots(): void
    {
        $result = ($this->validator())(['robots' => 'follow']);
        $this->assertFalse($result->isValid());
        $error = $result->getErrors()[0];
        $this->assertSame('robots', $error['meta']);
        $this->assertSame('bulk_edit.error.invalid_value', $error['key']);
        $this->assertSame('robots', $error['params']['%meta%']);
        $this->assertNotSame('', $error['params']['%detail%']);
        $this->assertSame([], $result->getValues());
    }

    public function testMalformedJsonLd(): void
    {
        $result = ($this->validator())(['jsonld' => '{"@type": ']);
        $this->assertFalse($result->isValid());
        $this->assertSame('bulk_edit.error.invalid_value', $result->getErrors()[0]['key']);
        $this->assertSame('jsonld', $result->getErrors()[0]['params']['%meta%']);
    }

    public function testLengthConstraintOfConfigIsApplied(): void
    {
        $this->assertFalse(($this->validator())(['title' => str_repeat('a', 11)])->isValid());
    }

    public function testEmptyValuesAreIgnored(): void
    {
        $result = ($this->validator())(['title' => '', 'robots' => '  ', 'jsonld' => '']);
        $this->assertTrue($result->isValid());
        $this->assertSame([], $result->getValues());
    }

    public function testIdentifiersAreCaseInsensitiveAndNormalised(): void
    {
        $result = ($this->validator())(['OG:Title' => 'T', 'ROBOTS' => 'all', ' JsonLD ' => '[]']);
        $this->assertTrue($result->isValid());
        $this->assertSame(['og:title' => 'T', 'robots' => 'all', 'jsonld' => '[]'], $result->getValues());
    }

    public function testCustomTextMeta(): void
    {
        $result = ($this->validator())(['Custom_Note' => 'anything goes']);
        $this->assertTrue($result->isValid());
        $this->assertSame(['custom_note' => 'anything goes'], $result->getValues());
    }

    public function testBooleanMeta(): void
    {
        foreach (['1', '0'] as $value) {
            $result = ($this->validator())(['custom_flag' => $value]);
            $this->assertTrue($result->isValid(), $value);
            $this->assertSame(['custom_flag' => $value], $result->getValues());
        }
        $result = ($this->validator())(['custom_flag' => ' 0 ']);
        $this->assertTrue($result->isValid());
        $this->assertSame(['custom_flag' => '0'], $result->getValues());
        $result = ($this->validator())(['custom_flag' => 'yes']);
        $this->assertFalse($result->isValid());
        $this->assertSame('custom_flag', $result->getErrors()[0]['meta']);
    }

    public function testCustomSelectMetaRejectsUnknownChoice(): void
    {
        $this->assertTrue(($this->validator())(['custom_choice' => 'b'])->isValid());
        $result = ($this->validator())(['custom_choice' => 'c']);
        $this->assertFalse($result->isValid());
        $this->assertSame('custom_choice', $result->getErrors()[0]['meta']);
    }

    public function testValidJsonLdIsKeptVerbatim(): void
    {
        $json = '{"@context":"https://schema.org","@type":"Article","name":"x"}';
        $result = ($this->validator())(['jsonld' => $json]);
        $this->assertTrue($result->isValid());
        $this->assertSame(['jsonld' => $json], $result->getValues());
    }

    public function testEmptyCellsNeverReachTheResultEvenForInvalidLookingMetas(): void
    {
        $result = ($this->validator())([
            'robots' => '', 'jsonld' => '   ', 'custom_flag' => '', 'custom_choice' => '', 'title' => 'ok',
        ]);
        $this->assertTrue($result->isValid());
        $this->assertSame(['title' => 'ok'], $result->getValues());
    }
}
