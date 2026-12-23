<?php

/**
 * NovaeZSEOBundle BulkEditColumnNamingTest.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\BulkEdit;

use Doctrine\Common\Annotations\AnnotationReader;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\DefaultNamingStrategy;
use Doctrine\ORM\Mapping\Driver\AnnotationDriver;
use Doctrine\ORM\Mapping\NamingStrategy;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\Persistence\Mapping\RuntimeReflectionService;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRow;
use Novactive\Bundle\eZSEOBundle\Entity\RedirectImportHistory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The entities are mapped in two entity managers with different naming strategies: the columns must not depend on it.
 */
class BulkEditColumnNamingTest extends TestCase
{
    /**
     * @return iterable<string, array{class-string}>
     */
    public static function entities(): iterable
    {
        yield 'request' => [BulkEditRequest::class];
        yield 'row' => [BulkEditRow::class];
        yield 'redirect import history' => [RedirectImportHistory::class];
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('entities')]
    public function testColumnsDoNotDependOnTheNamingStrategy(string $class): void
    {
        $default = $this->columns($class, new DefaultNamingStrategy());
        $underscore = $this->columns($class, new UnderscoreNamingStrategy(CASE_LOWER, true));

        self::assertSame($underscore, $default);
        foreach ($default as $column) {
            self::assertMatchesRegularExpression('/^[a-z]+(_[a-z]+)*$/', $column);
        }
    }

    /**
     * @param class-string $class
     *
     * @return string[]
     */
    private function columns(string $class, NamingStrategy $namingStrategy): array
    {
        $metadata = new ClassMetadata($class, $namingStrategy);
        $metadata->initializeReflection(new RuntimeReflectionService());
        $driver = new AnnotationDriver(new AnnotationReader(), [__DIR__.'/../../../bundle/Entity']);
        $driver->loadMetadataForClass($class, $metadata);

        $columns = $metadata->getColumnNames();
        foreach ($metadata->getAssociationMappings() as $association) {
            foreach ($association['joinColumns'] ?? [] as $joinColumn) {
                $columns[] = $joinColumn['name'];
            }
        }

        return $columns;
    }
}
