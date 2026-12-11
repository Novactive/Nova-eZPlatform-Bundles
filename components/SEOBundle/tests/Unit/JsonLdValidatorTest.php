<?php

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit;

use Novactive\Bundle\eZSEOBundle\Core\FieldType\MetaFieldConverter\JsonLdValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class JsonLdValidatorTest extends TestCase
{
    #[DataProvider('validProvider')]
    public function testValid(?string $value): void
    {
        $this->assertTrue(JsonLdValidator::isValid($value));
        $this->assertNull(JsonLdValidator::getError($value));
    }

    public static function validProvider(): array
    {
        return [
            'null' => [null],
            'empty' => [''],
            'blank' => ["  \n"],
            'object' => ['{"@context":"https://schema.org","@type":"Article"}'],
            'array' => ['[{"@type":"Thing"}]'],
        ];
    }

    #[DataProvider('invalidProvider')]
    public function testInvalid(string $value): void
    {
        $this->assertFalse(JsonLdValidator::isValid($value));
        $this->assertNotEmpty(JsonLdValidator::getError($value));
    }

    public static function invalidProvider(): array
    {
        return [
            'malformed' => ['{"a":'],
            'scalar string' => ['"hello"'],
            'scalar number' => ['42'],
            'not json' => ['hello'],
            'trailing comma' => ['{"a":1,}'],
        ];
    }

    public function testMissingKeysWarning(): void
    {
        $this->assertFalse(JsonLdValidator::hasMissingKeys('{"@context":"https://schema.org","@type":"Article"}'));
        $this->assertFalse(JsonLdValidator::hasMissingKeys('{"@context":"https://schema.org","@graph":[]}'));
        $this->assertTrue(JsonLdValidator::hasMissingKeys('{"name":"x"}'));
        $this->assertTrue(JsonLdValidator::hasMissingKeys('{"@type":"Thing"}'));
        $this->assertFalse(JsonLdValidator::hasMissingKeys(''));
        $this->assertFalse(JsonLdValidator::hasMissingKeys('{"a":'));
    }

    public function testSafeJsonEscapesScriptBreakout(): void
    {
        $out = JsonLdValidator::toSafeJson('{"@type":"Thing","name":"</script><script>alert(1)</script> & \'x\' é /"}');
        $this->assertStringNotContainsString('</script>', $out);
        $this->assertStringNotContainsString('<', $out);
        $this->assertStringNotContainsString('&', $out);
        $this->assertStringContainsString('\u003C/script\u003E', $out);
        $this->assertStringContainsString('é', $out);
        $decoded = json_decode($out, true);
        $this->assertSame('</script><script>alert(1)</script> & \'x\' é /', $decoded['name']);
    }

    public function testSafeJsonEmptyOrInvalid(): void
    {
        $this->assertSame('', JsonLdValidator::toSafeJson(null));
        $this->assertSame('', JsonLdValidator::toSafeJson(''));
        $this->assertSame('', JsonLdValidator::toSafeJson('{"a":'));
    }
}
