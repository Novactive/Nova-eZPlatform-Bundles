<?php

/**
 * NovaeZSEOBundle RequestAnalyserTest.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\BulkEdit\Analysis;

use DateTime;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Ibexa\Contracts\Core\Repository\ContentService;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\Values\Content\ContentInfo;
use Ibexa\Contracts\Core\Repository\Values\Content\Field;
use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Core\Base\Exceptions\NotFoundException;
use Ibexa\Core\Repository\Values\Content\Content;
use Ibexa\Core\Repository\Values\Content\VersionInfo;
use Ibexa\Core\Repository\Values\ContentType\ContentType;
use Ibexa\Core\Repository\Values\ContentType\FieldDefinition;
use Ibexa\Core\Repository\Values\ContentType\FieldDefinitionCollection;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Analysis\RequestAnalyser;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Analysis\RowValidationResult;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Analysis\RowValidator;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestStateMachine;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\RowReason;
use Novactive\Bundle\eZSEOBundle\Core\FieldType\Metas\MetasFieldLocator;
use Novactive\Bundle\eZSEOBundle\Core\FieldType\Metas\Value as MetasValue;
use Novactive\Bundle\eZSEOBundle\Core\Meta;
use Novactive\Bundle\eZSEOBundle\Core\Url\UrlMatcher;
use Novactive\Bundle\eZSEOBundle\Core\Url\UrlMatchResult;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRow;
use Novactive\Bundle\eZSEOBundle\Tests\Support\BulkEditSettingsTrait;
use PHPUnit\Framework\TestCase;

/**
 * Ibexa services are mocked; Doctrine runs on an in-memory SQLite database so the batch / keyset / duplicate
 * queries are really executed. No RequestStack nor Request is involved at all (as in a worker).
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)
 */
class RequestAnalyserTest extends TestCase
{
    use BulkEditSettingsTrait;

    private const BATCH_SIZE = 2;

    /** url => [contentId, languageCode] for matched urls */
    private const MATCHES = [
        'https://site.test/article-1' => [101, 'eng-GB'],
        'https://site.test/article-1-alias' => [101, 'eng-GB'],
        'https://site.test/article-2' => [102, 'eng-GB'],
        'https://site.test/article-2-fr' => [102, 'fre-FR'],
        'https://site.test/folder' => [103, 'eng-GB'],
        'https://site.test/deleted' => [104, 'eng-GB'],
    ];

    private EntityManagerInterface $entityManager;

    /** @var string[] urls given to the matcher */
    private array $matchedUrls = [];

    protected function setUp(): void
    {
        $config = ORMSetup::createAnnotationMetadataConfiguration([__DIR__.'/../../../../bundle/Entity'], true);
        // same naming strategy as SiteAccessAwareEntityManagerFactory
        $config->setNamingStrategy(new UnderscoreNamingStrategy());
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
        $this->entityManager = new EntityManager($connection, $config);
        (new SchemaTool($this->entityManager))->createSchema([
            $this->entityManager->getClassMetadata(BulkEditRequest::class),
            $this->entityManager->getClassMetadata(BulkEditRow::class),
        ]);
        $this->matchedUrls = [];
    }

    public function testMatchedRow(): void
    {
        $request = $this->createRequest([['https://site.test/article-1/', ['title' => 'New title', 'robots' => 'x']]]);

        $this->createAnalyser()->__invoke($request);
        $request = $this->entityManager->find(BulkEditRequest::class, $request->getId());

        $row = $this->getRows()[0];
        self::assertSame(BulkEditRow::STATUS_MATCHED, $row->getStatus());
        self::assertNull($row->getReason());
        self::assertSame('site', $row->getSiteaccess());
        self::assertSame(101, $row->getContentId());
        self::assertSame('eng-GB', $row->getLanguageCode());
        self::assertSame('Article 1 (eng-GB)', $row->getContentName());
        // normalised by the validator: canonical identifier case
        self::assertSame(['title' => 'New title', 'robots' => 'x'], $row->getNewValues());
        // current value per meta present in newValues, '' when the meta has no value yet
        self::assertSame(['title' => 'Old title 101', 'robots' => ''], $row->getOldValues());
    }

    public function testUnmatchedInvalidUrlAndInvalidValues(): void
    {
        $request = $this->createRequest([
            ['https://site.test/missing', ['title' => 'a']],
            ['/relative', ['title' => 'a']],
            ['https://unknown.test/x', ['title' => 'a']],
            ['https://site.test/article-2', ['robots' => 'bad']],
            ['https://site.test/deleted', ['title' => 'a']],
        ]);

        $this->createAnalyser()->__invoke($request);
        $request = $this->entityManager->find(BulkEditRequest::class, $request->getId());

        $rows = $this->getRows();
        $this->assertRow($rows[0], BulkEditRow::STATUS_UNMATCHED, UrlMatchResult::REASON_CONTENT_NOT_FOUND);
        $this->assertRow($rows[1], BulkEditRow::STATUS_INVALID, UrlMatchResult::REASON_ABSOLUTE_URL_REQUIRED);
        $this->assertRow(
            $rows[2],
            BulkEditRow::STATUS_INVALID,
            UrlMatchResult::REASON_UNKNOWN_HOST,
            ['%host%' => 'unknown.test']
        );
        $this->assertRow(
            $rows[3],
            BulkEditRow::STATUS_INVALID,
            RowValidator::ERROR_INVALID_VALUE,
            ['%meta%' => 'robots', '%detail%' => 'not allowed']
        );
        self::assertSame(102, $rows[3]->getContentId());
        $this->assertRow($rows[4], BulkEditRow::STATUS_UNMATCHED, UrlMatchResult::REASON_CONTENT_NOT_FOUND);
        self::assertSame(0, $request->getMatchedRows());
        self::assertSame(5, $request->getErrorRows());
    }

    public function testContentWithoutMetasField(): void
    {
        $request = $this->createRequest([['https://site.test/folder', ['title' => 'a']]]);

        $this->createAnalyser()->__invoke($request);
        $request = $this->entityManager->find(BulkEditRequest::class, $request->getId());

        $this->assertRow($this->getRows()[0], BulkEditRow::STATUS_INVALID, RequestAnalyser::REASON_CONTENT_NO_METAS);
    }

    public function testEmptyCellsAreNotPartOfNewAndOldValues(): void
    {
        // the stubbed validator keeps what it is given: the analyser stores exactly the validated values
        $request = $this->createRequest([['https://site.test/article-1', ['title' => 'New title']]]);

        $this->createAnalyser()->__invoke($request);
        $request = $this->entityManager->find(BulkEditRequest::class, $request->getId());

        $row = $this->getRows()[0];
        self::assertSame(['title' => 'New title'], $row->getNewValues());
        self::assertSame(['title' => 'Old title 101'], $row->getOldValues());
    }

    public function testSameContentInTwoLanguagesIsMatchedPerLanguageWithoutDuplicate(): void
    {
        $request = $this->createRequest([
            ['https://site.test/article-2', ['title' => 'English']],
            ['https://site.test/article-2-fr', ['title' => 'Francais']],
        ]);

        $this->createAnalyser()->__invoke($request);
        $request = $this->entityManager->find(BulkEditRequest::class, $request->getId());

        $rows = $this->getRows();
        self::assertSame(BulkEditRow::STATUS_MATCHED, $rows[0]->getStatus());
        self::assertSame(BulkEditRow::STATUS_MATCHED, $rows[1]->getStatus());
        self::assertSame([102, 'eng-GB'], [$rows[0]->getContentId(), $rows[0]->getLanguageCode()]);
        self::assertSame([102, 'fre-FR'], [$rows[1]->getContentId(), $rows[1]->getLanguageCode()]);
        self::assertSame('Article 2 (fre-FR)', $rows[1]->getContentName());
        self::assertSame(2, $request->getMatchedRows());
    }

    public function testDuplicatesAcrossBatches(): void
    {
        // batch size 2: the two rows targeting content 101 / eng-GB are in different batches
        $request = $this->createRequest([
            ['https://site.test/article-1', ['title' => 'a']],
            ['https://site.test/article-2', ['title' => 'b']],
            ['https://site.test/article-2-fr', ['title' => 'c']],
            ['https://site.test/missing', ['title' => 'd']],
            ['https://site.test/article-1-alias', ['title' => 'e']],
        ]);

        $this->createAnalyser()->__invoke($request);
        $request = $this->entityManager->find(BulkEditRequest::class, $request->getId());

        $rows = $this->getRows();
        $this->assertRow($rows[0], BulkEditRow::STATUS_DUPLICATE, RequestAnalyser::REASON_DUPLICATE_ROW);
        self::assertSame(BulkEditRow::STATUS_MATCHED, $rows[1]->getStatus());
        // same content, other language: not a duplicate
        self::assertSame(BulkEditRow::STATUS_MATCHED, $rows[2]->getStatus());
        self::assertSame('Article 2 (fre-FR)', $rows[2]->getContentName());
        self::assertSame(BulkEditRow::STATUS_UNMATCHED, $rows[3]->getStatus());
        $this->assertRow($rows[4], BulkEditRow::STATUS_DUPLICATE, RequestAnalyser::REASON_DUPLICATE_ROW);
        self::assertSame(2, $request->getMatchedRows());
        self::assertSame(3, $request->getErrorRows());
    }

    public function testResumeDoesNotReprocessAnalysedRows(): void
    {
        $request = $this->createRequest([
            ['https://site.test/article-1', ['title' => 'a']],
            ['https://site.test/article-2', ['title' => 'b']],
            ['https://site.test/article-1-alias', ['title' => 'c']],
        ]);
        // simulate an interrupted run: request analysing, first row already matched
        $requestId = $request->getId();
        $first = $this->getRows()[0];
        $first->setStatus(BulkEditRow::STATUS_MATCHED);
        $first->setContentId(101);
        $first->setLanguageCode('eng-GB');
        $first->setContentName('kept');
        $first->getRequest()->setStatus(BulkEditRequest::STATUS_ANALYSING);
        $this->entityManager->flush();
        $this->entityManager->clear();
        $request = $this->entityManager->find(BulkEditRequest::class, $requestId);

        $this->createAnalyser()->__invoke($request);
        $request = $this->entityManager->find(BulkEditRequest::class, $request->getId());

        self::assertSame(['https://site.test/article-2', 'https://site.test/article-1-alias'], $this->matchedUrls);
        $rows = $this->getRows();
        self::assertSame('kept', $rows[0]->getContentName());
        // the already matched row and the new one target the same content: both are duplicates
        self::assertSame(BulkEditRow::STATUS_DUPLICATE, $rows[0]->getStatus());
        self::assertSame(BulkEditRow::STATUS_MATCHED, $rows[1]->getStatus());
        self::assertSame(BulkEditRow::STATUS_DUPLICATE, $rows[2]->getStatus());
        self::assertSame(BulkEditRequest::STATUS_AWAITING_CONFIRMATION, $request->getStatus());
        self::assertSame(1, $request->getMatchedRows());
        self::assertSame(2, $request->getErrorRows());
    }

    public function testFinalStateCountersAndExpiry(): void
    {
        $request = $this->createRequest([
            ['https://site.test/article-1', ['title' => 'a']],
            ['https://site.test/article-2', ['title' => 'b']],
            ['https://site.test/missing', ['title' => 'c']],
        ]);
        $requestId = $request->getId();

        $this->createAnalyser()->__invoke($request);
        $request = $this->entityManager->find(BulkEditRequest::class, $request->getId());

        $this->entityManager->clear();
        $stored = $this->entityManager->find(BulkEditRequest::class, $requestId);
        foreach ([$request, $stored] as $instance) {
            self::assertSame(BulkEditRequest::STATUS_AWAITING_CONFIRMATION, $instance->getStatus());
            self::assertSame(2, $instance->getMatchedRows());
            self::assertSame(1, $instance->getErrorRows());
            $expected = (new DateTime('+3 days'))->getTimestamp();
            self::assertEqualsWithDelta($expected, $instance->getExpiresAt()->getTimestamp(), 5);
        }
    }

    public function testAlreadyAnalysedRequestIsLeftUntouched(): void
    {
        $request = $this->createRequest([['https://site.test/article-1', ['title' => 'a']]]);
        $request->setStatus(BulkEditRequest::STATUS_AWAITING_CONFIRMATION);
        $this->entityManager->flush();

        $this->createAnalyser()->__invoke($request);
        $request = $this->entityManager->find(BulkEditRequest::class, $request->getId());

        self::assertSame([], $this->matchedUrls);
        self::assertSame(BulkEditRow::STATUS_PENDING, $this->getRows()[0]->getStatus());
        self::assertSame(BulkEditRequest::STATUS_AWAITING_CONFIRMATION, $request->getStatus());
    }

    public function testRowReasonDecode(): void
    {
        self::assertNull(RowReason::decode(null));
        self::assertSame(['key' => 'plain text', 'params' => []], RowReason::decode('plain text'));
        self::assertSame(
            ['key' => 'k', 'params' => ['%a%' => '1']],
            RowReason::decode(RowReason::encode('k', ['%a%' => 1]))
        );
        self::assertSame('{"key":"k","params":{}}', RowReason::encode('k'));
    }

    /**
     * @param array<string, string> $params
     */
    private function assertRow(BulkEditRow $row, string $status, string $reasonKey, array $params = []): void
    {
        self::assertSame($status, $row->getStatus(), $row->getUrl());
        self::assertSame(['key' => $reasonKey, 'params' => $params], RowReason::decode($row->getReason()));
        if (BulkEditRow::STATUS_DUPLICATE !== $status) {
            self::assertSame([], $row->getOldValues());
        }
    }

    /**
     * @param list<array{0: string, 1: array<string, string>}> $lines
     */
    private function createRequest(array $lines): BulkEditRequest
    {
        $request = new BulkEditRequest(14, 'seo.xlsx');
        $request->setTotalRows(\count($lines));
        $this->entityManager->persist($request);
        foreach ($lines as $index => [$url, $values]) {
            $this->entityManager->persist(new BulkEditRow($request, $index + 3, $url, $values));
        }
        $this->entityManager->flush();

        return $request;
    }

    /**
     * @return BulkEditRow[]
     */
    private function getRows(): array
    {
        $this->entityManager->clear();

        return $this->entityManager->getRepository(BulkEditRow::class)->findBy([], ['lineNumber' => 'ASC']);
    }

    private function createAnalyser(): RequestAnalyser
    {
        $urlMatcher = $this->createStub(UrlMatcher::class);
        $urlMatcher->method('__invoke')->willReturnCallback(function (string $url): UrlMatchResult {
            $this->matchedUrls[] = $url;
            $normalized = rtrim($url, '/');
            if (!str_starts_with($url, 'https://')) {
                return UrlMatchResult::invalid(UrlMatchResult::REASON_ABSOLUTE_URL_REQUIRED);
            }
            if (!str_starts_with($url, 'https://site.test/')) {
                return UrlMatchResult::invalid(
                    UrlMatchResult::REASON_UNKNOWN_HOST,
                    ['%host%' => (string) parse_url($url, PHP_URL_HOST)]
                );
            }
            if (!isset(self::MATCHES[$normalized])) {
                return UrlMatchResult::unmatched(UrlMatchResult::REASON_CONTENT_NOT_FOUND, [], 'site');
            }
            [$contentId, $languageCode] = self::MATCHES[$normalized];

            return UrlMatchResult::matched('site', $contentId, $languageCode);
        });

        $rowValidator = $this->createStub(RowValidator::class);
        $rowValidator->method('__invoke')->willReturnCallback(static function (array $values): RowValidationResult {
            if ('bad' === ($values['robots'] ?? null)) {
                return new RowValidationResult([], [[
                    'meta' => 'robots',
                    'key' => RowValidator::ERROR_INVALID_VALUE,
                    'params' => ['%meta%' => 'robots', '%detail%' => 'not allowed'],
                ]]);
            }

            return new RowValidationResult(array_change_key_case($values), []);
        });

        $repository = $this->createStub(Repository::class);
        $repository->method('sudo')->willReturnCallback(
            static fn (callable $callback) => $callback($repository)
        );

        $contentService = $this->createStub(ContentService::class);
        $contentService->method('loadContent')->willReturnCallback(
            fn (int $contentId, array $languages) => $this->buildContent($contentId, $languages[0])
        );

        $configResolver = $this->createStub(ConfigResolverInterface::class);
        $configResolver->method('hasParameter')->willReturn(true);

        return new RequestAnalyser(
            $this->entityManager,
            $urlMatcher,
            $rowValidator,
            new RequestStateMachine(),
            $repository,
            $contentService,
            $this->settings(['batch_size' => self::BATCH_SIZE, 'expire_after_days' => 3]),
            new MetasFieldLocator($configResolver)
        );
    }

    private function buildContent(int $contentId, string $languageCode): Content
    {
        if (104 === $contentId) {
            throw new NotFoundException('Content', $contentId);
        }
        $hasMetas = 103 !== $contentId;
        $fieldDefinitions = [new FieldDefinition(['identifier' => 'title', 'fieldTypeIdentifier' => 'ezstring'])];
        $fields = [new Field([
            'fieldDefIdentifier' => 'title',
            'value' => 'x',
            'languageCode' => $languageCode,
            'fieldTypeIdentifier' => 'ezstring',
        ])];
        if ($hasMetas) {
            // the field identifier is free: it is found through its field type
            $fieldDefinitions[] = new FieldDefinition([
                'identifier' => 'my_seo',
                'fieldTypeIdentifier' => 'novaseometas',
            ]);
            $fields[] = new Field([
                'fieldDefIdentifier' => 'my_seo',
                'value' => new MetasValue([
                    new Meta('title', 'Old title '.$contentId),
                    new Meta('description', 'Old description'),
                ]),
                'languageCode' => $languageCode,
                'fieldTypeIdentifier' => 'novaseometas',
            ]);
        }

        return new Content([
            'internalFields' => $fields,
            'contentType' => new ContentType([
                'fieldDefinitions' => new FieldDefinitionCollection($fieldDefinitions),
            ]),
            'versionInfo' => new VersionInfo([
                'names' => [$languageCode => 'Article '.($contentId - 100).' ('.$languageCode.')'],
                'contentInfo' => new ContentInfo(['id' => $contentId, 'mainLanguageCode' => 'eng-GB']),
            ]),
        ]);
    }
}
