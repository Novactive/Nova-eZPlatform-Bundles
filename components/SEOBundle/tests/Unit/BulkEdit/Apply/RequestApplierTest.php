<?php

/**
 * NovaeZSEOBundle RequestApplierTest.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Tests\Unit\BulkEdit\Apply;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Ibexa\Contracts\Core\Repository\ContentService;
use Ibexa\Contracts\Core\Repository\PermissionResolver;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\UserService;
use Ibexa\Contracts\Core\Repository\Values\Content\ContentInfo;
use Ibexa\Contracts\Core\Repository\Values\Content\ContentUpdateStruct as APIContentUpdateStruct;
use Ibexa\Contracts\Core\Repository\Values\Content\Field;
use Ibexa\Contracts\Core\Repository\Values\Content\VersionInfo as APIVersionInfo;
use Ibexa\Contracts\Core\Repository\Values\User\UserReference as APIUserReference;
use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Core\Base\Exceptions\ContentFieldValidationException;
use Ibexa\Core\Base\Exceptions\NotFoundException;
use Ibexa\Core\Base\Exceptions\UnauthorizedException;
use Ibexa\Core\FieldType\ValidationError;
use Ibexa\Core\Repository\Values\Content\Content;
use Ibexa\Core\Repository\Values\Content\ContentUpdateStruct;
use Ibexa\Core\Repository\Values\Content\VersionInfo;
use Ibexa\Core\Repository\Values\ContentType\ContentType;
use Ibexa\Core\Repository\Values\ContentType\FieldDefinition;
use Ibexa\Core\Repository\Values\ContentType\FieldDefinitionCollection;
use Ibexa\Core\Repository\Values\User\User;
use Ibexa\Core\Repository\Values\User\UserReference;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Analysis\RequestAnalyser;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Apply\MetasValueUpdater;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Apply\RequestApplier;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Apply\RowApplier;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\AuthorResolver;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Request\RequestStateMachine;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\RowReason;
use Novactive\Bundle\eZSEOBundle\Core\FieldType\Metas\MetasFieldLocator;
use Novactive\Bundle\eZSEOBundle\Core\FieldType\Metas\Value as MetasValue;
use Novactive\Bundle\eZSEOBundle\Core\Meta;
use Novactive\Bundle\eZSEOBundle\Core\MetasConfig;
use Novactive\Bundle\eZSEOBundle\Core\Url\UrlMatchResult;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRequest;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRow;
use Novactive\Bundle\eZSEOBundle\Tests\Support\BulkEditSettingsTrait;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use TypeError;

/**
 * Ibexa services are faked; Doctrine runs on an in-memory SQLite database so the batch / ordering / counter
 * queries are really executed. No RequestStack nor Request is involved at all (as in a worker).
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)
 * @SuppressWarnings(PHPMD.TooManyMethods)
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 */
class RequestApplierTest extends TestCase
{
    use BulkEditSettingsTrait;

    private const AUTHOR_ID = 14;
    private const WORKER_USER_ID = 10;
    private const BATCH_SIZE = 2;

    private EntityManagerInterface $entityManager;

    /** @var array<int, string> contentId => behaviour for the fake content service */
    private array $behaviours = [];

    /** @var list<array{0: string, 1: mixed}> calls made to the content service: [method, detail] */
    private array $calls = [];

    /** @var array<string, int> user id current during each content service call: "method#contentId" => user id */
    private array $usersDuringCalls = [];

    private APIUserReference $currentUser;

    private ?InMemoryStore $lockStore = null;

    /**
     * @var array<int, string> contentId => title of version 2, published in the database while the persistence
     *                         cache still serves version 1
     */
    private array $publishedTitles = [];

    /** @var array<int, Meta[]> contentId => extra metas stored on the content */
    private array $storedMetas = [];

    /** @var array<int, int|null> contentId => version number the draft was created from */
    private array $draftSources = [];

    protected function setUp(): void
    {
        $config = ORMSetup::createAnnotationMetadataConfiguration([__DIR__.'/../../../../bundle/Entity'], true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy());
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
        $this->entityManager = new EntityManager($connection, $config);
        (new SchemaTool($this->entityManager))->createSchema([
            $this->entityManager->getClassMetadata(BulkEditRequest::class),
            $this->entityManager->getClassMetadata(BulkEditRow::class),
        ]);
        $this->behaviours = [];
        $this->calls = [];
        $this->usersDuringCalls = [];
        $this->currentUser = new UserReference(self::WORKER_USER_ID);
        $this->lockStore = null;
        $this->publishedTitles = [];
        $this->storedMetas = [];
        $this->draftSources = [];
    }

    public function testAppliedRowUpdatesOnlyChangedMetasAsTheAuthor(): void
    {
        $request = $this->createRequest([
            [101, 'eng-GB', ['title' => 'New title', 'robots' => 'noindex'], ['title' => 'Old title', 'robots' => '']],
        ]);

        self::assertFalse(($this->createApplier())($request));

        $row = $this->getRows()[0];
        self::assertSame(BulkEditRow::STATUS_APPLIED, $row->getStatus());
        self::assertNull($row->getReason());
        self::assertFalse($row->isChangedSinceAnalysis());

        [$method, $struct] = $this->findCall('updateContent');
        self::assertSame('updateContent', $method);
        self::assertInstanceOf(APIContentUpdateStruct::class, $struct['struct']);
        self::assertSame('eng-GB', $struct['struct']->initialLanguageCode);
        self::assertSame(['my_seo'], $struct['validate']);
        self::assertCount(1, $struct['struct']->fields);
        $field = $struct['struct']->fields[0];
        self::assertSame('my_seo', $field->fieldDefIdentifier);
        self::assertSame('eng-GB', $field->languageCode);
        self::assertInstanceOf(MetasValue::class, $field->value);
        self::assertSame(
            ['title' => 'New title', 'description' => 'Old description', 'robots' => 'noindex'],
            array_map(static fn (Meta $meta): string => $meta->getContent(), $field->value->metas)
        );
        self::assertSame('select', $field->value->metas['robots']->getFieldType());
        self::assertSame(['eng-GB'], $this->findCall('publishVersion')[1]);
        // the loaded content is never mutated
        self::assertSame('Old title', $this->buildContent(101, 'eng-GB')->getFieldValue('my_seo')->metas['title']
            ->getContent());

        // run as the author, then the previous user is restored
        self::assertSame(self::AUTHOR_ID, $this->usersDuringCalls['createContentDraft#101']);
        self::assertSame(self::AUTHOR_ID, $this->usersDuringCalls['publishVersion#101']);
        self::assertSame(self::WORKER_USER_ID, $this->currentUser->getUserId());

        self::assertSame(BulkEditRequest::STATUS_COMPLETED, $request->getStatus());
        self::assertSame(1, $request->getAppliedRows());
        self::assertSame(0, $request->getUnchangedRows());
        self::assertSame(0, $request->getFailedRows());
        self::assertNull($request->getErrorMessage());
    }

    public function testUnchangedRowCreatesNoVersion(): void
    {
        $request = $this->createRequest([
            [101, 'eng-GB', ['title' => 'Old title'], ['title' => 'Old title']],
            // meta identifiers are matched case-insensitively
            [102, 'eng-GB', ['TITLE' => 'Old title'], ['TITLE' => 'Old title']],
        ]);

        self::assertFalse(($this->createApplier(batchSize: 10))($request));

        foreach ($this->getRows() as $row) {
            self::assertSame(BulkEditRow::STATUS_UNCHANGED, $row->getStatus());
            self::assertFalse($row->isChangedSinceAnalysis());
        }
        self::assertNull($this->findCall('createContentDraft'));
        self::assertSame(BulkEditRequest::STATUS_COMPLETED, $request->getStatus());
        self::assertSame(2, $request->getUnchangedRows());
    }

    public function testStaleCachedContentWithTheNewValuesAlreadyPublishedIsUnchanged(): void
    {
        // a worker was killed after publishing version 2 but before the cache invalidation and the row flush
        $this->publishedTitles[101] = 'New title';
        $request = $this->createRequest([[101, 'eng-GB', ['title' => 'New title'], ['title' => 'Old title']]]);

        self::assertFalse(($this->createApplier())($request));

        $row = $this->getRows()[0];
        self::assertSame(BulkEditRow::STATUS_UNCHANGED, $row->getStatus());
        self::assertTrue($row->isChangedSinceAnalysis());
        self::assertSame(['loadVersions', APIVersionInfo::STATUS_PUBLISHED], $this->findCall('loadVersions'));
        self::assertSame([101, 101], $this->loadedContentIds());
        self::assertNull($this->findCall('createContentDraft'));
        self::assertNull($this->findCall('publishVersion'));
        self::assertSame(BulkEditRequest::STATUS_COMPLETED, $request->getStatus());
    }

    public function testStaleCachedContentIsUpdatedFromTheLatestPublishedVersion(): void
    {
        $this->publishedTitles[101] = 'Title published meanwhile';
        $request = $this->createRequest([[101, 'eng-GB', ['title' => 'New title'], ['title' => 'Old title']]]);

        ($this->createApplier())($request);

        self::assertSame(BulkEditRow::STATUS_APPLIED, $this->getRows()[0]->getStatus());
        self::assertSame(2, $this->draftSources[101]);
    }

    public function testUpToDateContentIsLoadedOnceAndDraftedFromItsVersion(): void
    {
        $request = $this->createRequest([[101, 'eng-GB', ['title' => 'New title'], ['title' => 'Old title']]]);

        ($this->createApplier())($request);

        self::assertSame([101], $this->loadedContentIds());
        self::assertSame(1, $this->draftSources[101]);
    }

    public function testBooleanMetasAreComparedOnTheirMeaning(): void
    {
        $this->storedMetas[101] = [new Meta('custom_flag', '')];
        $this->storedMetas[102] = [new Meta('custom_flag', '1')];
        $this->storedMetas[104] = [new Meta('custom_flag', '')];
        $request = $this->createRequest([
            // unchecked, stored as an empty string
            [101, 'eng-GB', ['custom_flag' => '0'], ['custom_flag' => '']],
            [102, 'eng-GB', ['custom_flag' => '1'], ['custom_flag' => '1']],
            // never stored at all
            [103, 'eng-GB', ['custom_flag' => '0'], []],
            [104, 'eng-GB', ['custom_flag' => '1'], ['custom_flag' => '']],
        ]);

        ($this->createApplier(batchSize: 10))($request);

        $rows = $this->getRows();
        foreach ([0, 1, 2] as $index) {
            self::assertSame(BulkEditRow::STATUS_UNCHANGED, $rows[$index]->getStatus(), (string) $index);
            self::assertFalse($rows[$index]->isChangedSinceAnalysis(), (string) $index);
        }
        self::assertSame(BulkEditRow::STATUS_APPLIED, $rows[3]->getStatus());
        self::assertSame(['createContentDraft#104'], array_values(array_filter(
            array_keys($this->usersDuringCalls),
            static fn (string $key): bool => str_starts_with($key, 'createContentDraft')
        )));
        self::assertSame('1', $this->findCall('updateContent')[1]['struct']->fields[0]->value->metas['custom_flag']
            ->getContent());
    }

    public function testEveryMetaTypeIsWrittenWithItsConfiguredFieldType(): void
    {
        $jsonLd = '{"@context":"https://schema.org","@type":"Thing"}';
        $request = $this->createRequest([[101, 'eng-GB', [
            'robots' => 'noindex',
            'jsonld' => $jsonLd,
            'custom_flag' => '1',
            'custom_note' => 'custom text',
        ], ['robots' => '', 'jsonld' => '', 'custom_flag' => '', 'custom_note' => '']]]);

        ($this->createApplier())($request);

        self::assertSame(BulkEditRow::STATUS_APPLIED, $this->getRows()[0]->getStatus());
        $metas = $this->findCall('updateContent')[1]['struct']->fields[0]->value->metas;
        self::assertSame('noindex', $metas['robots']->getContent());
        self::assertSame('select', $metas['robots']->getFieldType());
        self::assertSame($jsonLd, $metas['jsonld']->getContent());
        self::assertSame('jsonld', $metas['jsonld']->getFieldType());
        self::assertSame('1', $metas['custom_flag']->getContent());
        self::assertSame('boolean', $metas['custom_flag']->getFieldType());
        self::assertSame('custom text', $metas['custom_note']->getContent());
        self::assertSame('text', $metas['custom_note']->getFieldType());
        // untouched metas are preserved
        self::assertSame('Old title', $metas['title']->getContent());
        self::assertSame('Old description', $metas['description']->getContent());
    }

    public function testEmptyCellsAreUnchangedAndCreateNoVersion(): void
    {
        $request = $this->createRequest([
            // nothing but empty values (even if they slipped through the analysis): the metas are never blanked
            [101, 'eng-GB', ['title' => '', 'robots' => '  ', 'jsonld' => ''], ['title' => 'Old title']],
            [102, 'eng-GB', [], []],
        ]);

        ($this->createApplier(batchSize: 10))($request);

        foreach ($this->getRows() as $row) {
            self::assertSame(BulkEditRow::STATUS_UNCHANGED, $row->getStatus());
        }
        self::assertNull($this->findCall('createContentDraft'));
        self::assertNull($this->findCall('updateContent'));
        self::assertNull($this->findCall('publishVersion'));
        self::assertSame(2, $request->getUnchangedRows());
    }

    public function testEmptyCellsDoNotBlankMetasWhenOthersAreUpdated(): void
    {
        $request = $this->createRequest([
            [101, 'eng-GB', ['title' => '', 'robots' => 'noindex'], ['robots' => '']],
        ]);

        ($this->createApplier())($request);

        $metas = $this->findCall('updateContent')[1]['struct']->fields[0]->value->metas;
        self::assertSame('Old title', $metas['title']->getContent());
        self::assertSame('noindex', $metas['robots']->getContent());
    }

    public function testEachLanguageOfTheSameContentIsWrittenOnlyInItsOwnLanguage(): void
    {
        $request = $this->createRequest([
            [101, 'eng-GB', ['title' => 'English title'], ['title' => 'Old title']],
            [101, 'fre-FR', ['title' => 'Titre francais'], ['title' => 'Old title']],
        ]);

        ($this->createApplier(batchSize: 10))($request);

        foreach ($this->getRows() as $row) {
            self::assertSame(BulkEditRow::STATUS_APPLIED, $row->getStatus());
        }
        $updates = array_values(array_filter(
            $this->calls,
            static fn (array $call): bool => 'updateContent' === $call[0]
        ));
        self::assertCount(2, $updates);
        $expected = ['eng-GB' => 'English title', 'fre-FR' => 'Titre francais'];
        foreach ($updates as [, $detail]) {
            $struct = $detail['struct'];
            self::assertCount(1, $struct->fields);
            $language = $struct->fields[0]->languageCode;
            self::assertSame($language, $struct->initialLanguageCode);
            self::assertSame(
                $expected[$language],
                $struct->fields[0]->value->metas['title']->getContent()
            );
            unset($expected[$language]);
        }
        self::assertSame([], $expected);
        $published = array_values(array_filter(
            $this->calls,
            static fn (array $call): bool => 'publishVersion' === $call[0]
        ));
        self::assertSame([['eng-GB'], ['fre-FR']], array_map(static fn (array $call): array => $call[1], $published));
    }

    public function testMetasFieldOfAnyContentTypeIsFoundByFieldType(): void
    {
        // content 101 declares the field as "my_seo": the identifier is not hard-coded anywhere
        $request = $this->createRequest([[101, 'eng-GB', ['title' => 'New'], ['title' => 'Old title']]]);

        ($this->createApplier())($request);

        self::assertSame('my_seo', $this->findCall('updateContent')[1]['struct']->fields[0]->fieldDefIdentifier);
    }

    public function testStaleValueIsFlaggedButStillApplied(): void
    {
        $request = $this->createRequest([
            // the analysis saw "Title seen at analysis", someone changed it since
            [101, 'eng-GB', ['title' => 'New title'], ['title' => 'Title seen at analysis']],
            // stale but the new value is already in place: unchanged and flagged
            [102, 'eng-GB', ['title' => 'Old title'], ['title' => 'Something else']],
        ]);

        ($this->createApplier())($request);

        $rows = $this->getRows();
        self::assertSame(BulkEditRow::STATUS_APPLIED, $rows[0]->getStatus());
        self::assertTrue($rows[0]->isChangedSinceAnalysis());
        self::assertSame(BulkEditRow::STATUS_UNCHANGED, $rows[1]->getStatus());
        self::assertTrue($rows[1]->isChangedSinceAnalysis());
    }

    public function testPermissionDeniedRowFailsAndRequestFails(): void
    {
        $this->behaviours[101] = 'unauthorized_draft';
        $request = $this->createRequest([[101, 'eng-GB', ['title' => 'New'], ['title' => 'Old title']]]);

        self::assertFalse(($this->createApplier())($request));

        $row = $this->getRows()[0];
        $this->assertReason($row, RowApplier::REASON_PERMISSION_DENIED);
        self::assertNull($this->findCall('deleteVersion'));
        self::assertSame(BulkEditRequest::STATUS_FAILED, $request->getStatus());
        self::assertSame(RowReason::encode(RequestApplier::REASON_ALL_ROWS_FAILED), $request->getErrorMessage());
        self::assertSame(1, $request->getFailedRows());
        self::assertSame(self::WORKER_USER_ID, $this->currentUser->getUserId());
    }

    /**
     * In the worker every handler runs inside Repository::sudo(): the repository services grant everything, so the
     * author's rights are checked with the dedicated resolver, before any draft is created.
     */
    public function testAuthorRightsAreCheckedWithTheDedicatedResolver(): void
    {
        $checks = [];
        $authorPermissionResolver = $this->createStub(PermissionResolver::class);
        $authorPermissionResolver->method('setCurrentUserReference')->willReturnCallback(
            function (APIUserReference $user) use (&$checks): void {
                $checks[] = ['user', $user->getUserId()];
            }
        );
        $authorPermissionResolver->method('canUser')->willReturnCallback(
            static function (string $module, string $function, $object, array $targets) use (&$checks): bool {
                $contentId = $object instanceof ContentInfo ? $object->id : $object->getContentInfo()->id;
                $checks[] = [$function, $contentId, \count($targets)];

                return 102 !== $contentId;
            }
        );
        $request = $this->createRequest([
            [101, 'eng-GB', ['title' => 'New'], ['title' => 'Old title']],
            [102, 'eng-GB', ['title' => 'New'], ['title' => 'Old title']],
        ]);

        $applier = $this->createApplier(self::BATCH_SIZE, true, $authorPermissionResolver);

        self::assertFalse($applier($request));

        $rows = $this->getRows();
        self::assertSame(BulkEditRow::STATUS_APPLIED, $rows[0]->getStatus());
        $this->assertReason($rows[1], RowApplier::REASON_PERMISSION_DENIED);
        self::assertSame(['createContentDraft#101'], array_values(array_filter(
            array_keys($this->usersDuringCalls),
            static fn (string $key): bool => str_starts_with($key, 'createContentDraft')
        )));
        self::assertSame(
            [
                ['user', self::AUTHOR_ID],
                ['edit', 101, 1],
                ['edit', 101, 1],
                ['publish', 101, 1],
                ['edit', 102, 1],
            ],
            $checks
        );
        self::assertSame(BulkEditRequest::STATUS_PARTIALLY_FAILED, $request->getStatus());
    }

    public function testRowFailureIsIsolatedAndDraftDeleted(): void
    {
        $this->behaviours[101] = 'invalid_on_update';
        $this->behaviours[102] = 'deleted';
        $this->behaviours[103] = 'no_metas';
        $request = $this->createRequest([
            [101, 'eng-GB', ['title' => 'New'], ['title' => 'Old title']],
            [102, 'eng-GB', ['title' => 'New'], ['title' => 'Old title']],
            [103, 'eng-GB', ['title' => 'New'], ['title' => 'Old title']],
            [104, 'eng-GB', ['title' => 'New'], ['title' => 'Old title']],
            [105, 'fre-FR', ['title' => 'New'], ['title' => 'Old title']],
        ]);

        self::assertFalse(($this->createApplier(batchSize: 10))($request));

        $rows = $this->getRows();
        $this->assertReason($rows[0], RowApplier::REASON_APPLY_FAILED, ['%detail%' => 'Title too long']);
        self::assertSame(['deleteVersion', 101], $this->findCall('deleteVersion'));
        $this->assertReason($rows[1], UrlMatchResult::REASON_CONTENT_NOT_FOUND);
        $this->assertReason($rows[2], RequestAnalyser::REASON_CONTENT_NO_METAS);
        self::assertSame(BulkEditRow::STATUS_APPLIED, $rows[3]->getStatus());
        // the translation no longer exists
        $this->assertReason($rows[4], UrlMatchResult::REASON_CONTENT_NOT_FOUND);
        self::assertSame(BulkEditRequest::STATUS_PARTIALLY_FAILED, $request->getStatus());
        self::assertSame(1, $request->getAppliedRows());
        self::assertSame(4, $request->getFailedRows());
        self::assertNull($request->getErrorMessage());
    }

    public function testGenericExceptionDetailIsKept(): void
    {
        $this->behaviours[101] = 'runtime_on_publish';
        $request = $this->createRequest([[101, 'eng-GB', ['title' => 'New'], ['title' => 'Old title']]]);

        ($this->createApplier())($request);

        $this->assertReason($this->getRows()[0], RowApplier::REASON_APPLY_FAILED, ['%detail%' => 'Solr is down']);
        self::assertSame(['deleteVersion', 101], $this->findCall('deleteVersion'));
    }

    public function testBatchesResumeAndIdempotence(): void
    {
        $request = $this->createRequest([
            [101, 'eng-GB', ['title' => 'A'], ['title' => 'Old title']],
            [102, 'eng-GB', ['title' => 'B'], ['title' => 'Old title']],
            [103, 'eng-GB', ['title' => 'C'], ['title' => 'Old title']],
        ]);
        $requestId = $request->getId();
        $applier = $this->createApplier();

        self::assertTrue($applier($request));
        self::assertSame(BulkEditRequest::STATUS_PROCESSING, $request->getStatus());
        self::assertSame(2, $request->getAppliedRows());
        self::assertSame([101, 102], $this->loadedContentIds());

        // crash: the worker restarts with a fresh entity manager state
        $this->entityManager->clear();
        $this->calls = [];
        $request = $this->entityManager->find(BulkEditRequest::class, $requestId);
        self::assertFalse($applier($request));
        self::assertSame([103], $this->loadedContentIds());
        self::assertSame(BulkEditRequest::STATUS_COMPLETED, $request->getStatus());
        self::assertSame(3, $request->getAppliedRows());

        // a late duplicate message does nothing
        $this->calls = [];
        self::assertFalse($applier($request));
        self::assertSame([], $this->calls);
    }

    public function testErrorRowsFromAnalysisDoNotMakeTheRequestPartiallyFailed(): void
    {
        $request = $this->createRequest([[101, 'eng-GB', ['title' => 'New'], ['title' => 'Old title']]]);
        $invalid = new BulkEditRow($request, 99, '/relative', ['title' => 'x']);
        $invalid->setStatus(BulkEditRow::STATUS_INVALID);
        $this->entityManager->persist($invalid);
        $request->setErrorRows(1);
        $this->entityManager->flush();

        ($this->createApplier())($request);

        self::assertSame(BulkEditRequest::STATUS_COMPLETED, $request->getStatus());
        self::assertSame(1, $request->getErrorRows());
        self::assertSame(BulkEditRow::STATUS_INVALID, $this->getRows()[1]->getStatus());
    }

    public function testRequestWithoutMatchedRowsIsCompleted(): void
    {
        $request = $this->createRequest([]);

        self::assertFalse(($this->createApplier())($request));

        self::assertSame(BulkEditRequest::STATUS_COMPLETED, $request->getStatus());
        self::assertSame([], $this->calls);
    }

    public function testNotApplicableStatusesAreIgnored(): void
    {
        foreach ([BulkEditRequest::STATUS_AWAITING_CONFIRMATION, BulkEditRequest::STATUS_COMPLETED] as $status) {
            $request = $this->createRequest([[101, 'eng-GB', ['title' => 'New'], ['title' => 'Old title']]], $status);

            self::assertFalse(($this->createApplier())($request));

            self::assertSame($status, $request->getStatus());
        }
        self::assertSame([], $this->calls);
    }

    public function testUserReferenceIsRestoredWhenAnErrorEscapes(): void
    {
        $this->behaviours[101] = 'type_error';
        $request = $this->createRequest([[101, 'eng-GB', ['title' => 'New'], ['title' => 'Old title']]]);

        $this->expectException(TypeError::class);
        try {
            ($this->createApplier())($request);
        } finally {
            self::assertSame(self::WORKER_USER_ID, $this->currentUser->getUserId());
        }
    }

    public function testMissingAuthorFailsTheRequest(): void
    {
        $request = $this->createRequest([[101, 'eng-GB', ['title' => 'New'], ['title' => 'Old title']]]);

        self::assertFalse(($this->createApplier(authorExists: false))($request));

        self::assertSame(BulkEditRequest::STATUS_FAILED, $request->getStatus());
        self::assertSame(
            RowReason::encode(RequestApplier::REASON_AUTHOR_NOT_FOUND, ['%id%' => self::AUTHOR_ID]),
            $request->getErrorMessage()
        );
        self::assertSame(BulkEditRow::STATUS_MATCHED, $this->getRows()[0]->getStatus());
        self::assertSame([], $this->calls);
    }

    public function testOlderActiveRequestOnTheSameContentGoesFirst(): void
    {
        $older = $this->createRequest(
            [[101, 'fre-FR', ['title' => 'Older'], ['title' => 'Old title']]],
            BulkEditRequest::STATUS_PROCESSING
        );
        // not confirmed: never blocks
        $this->createRequest(
            [[102, 'eng-GB', ['title' => 'Pending'], ['title' => 'Old title']]],
            BulkEditRequest::STATUS_AWAITING_CONFIRMATION
        );
        $newer = $this->createRequest([
            [101, 'eng-GB', ['title' => 'Newer'], ['title' => 'Old title']],
            [102, 'eng-GB', ['title' => 'Newer'], ['title' => 'Old title']],
        ]);
        $applier = $this->createApplier();

        self::assertTrue($applier($newer));
        self::assertSame([102], $this->loadedContentIds());
        self::assertSame(1, $newer->getAppliedRows());

        $this->calls = [];
        self::assertFalse($applier($older));
        self::assertSame([101], $this->loadedContentIds());

        $this->calls = [];
        self::assertFalse($applier($newer));
        self::assertSame([101], $this->loadedContentIds());
        self::assertSame(BulkEditRequest::STATUS_COMPLETED, $newer->getStatus());
        self::assertSame(2, $newer->getAppliedRows());
    }

    public function testLockedContentIsDeferred(): void
    {
        $this->lockStore = new InMemoryStore();
        $request = $this->createRequest([
            [101, 'eng-GB', ['title' => 'A'], ['title' => 'Old title']],
            [102, 'eng-GB', ['title' => 'B'], ['title' => 'Old title']],
        ]);
        $otherProcessLock = (new LockFactory($this->lockStore))->createLock('novaseo_bulk_edit_content_101');
        self::assertTrue($otherProcessLock->acquire());
        $applier = $this->createApplier();

        self::assertTrue($applier($request));
        self::assertSame([102], $this->loadedContentIds());
        self::assertSame(BulkEditRow::STATUS_MATCHED, $this->getRows()[0]->getStatus());

        $otherProcessLock->release();
        $request = $this->entityManager->find(BulkEditRequest::class, $request->getId());
        self::assertFalse($applier($request));
        self::assertSame(BulkEditRequest::STATUS_COMPLETED, $request->getStatus());
        // our own locks are released
        self::assertTrue((new LockFactory($this->lockStore))->createLock('novaseo_bulk_edit_content_102')->acquire());
    }

    /**
     * @param array<string, string> $params
     */
    private function assertReason(BulkEditRow $row, string $key, array $params = []): void
    {
        self::assertSame(BulkEditRow::STATUS_FAILED, $row->getStatus(), (string) $row->getContentId());
        self::assertSame(['key' => $key, 'params' => $params], RowReason::decode($row->getReason()));
    }

    /**
     * @param list<array{0: int, 1: string, 2: array<string, string>, 3: array<string, string>}> $rows
     */
    private function createRequest(array $rows, string $status = BulkEditRequest::STATUS_QUEUED): BulkEditRequest
    {
        $request = new BulkEditRequest(self::AUTHOR_ID, 'seo.xlsx');
        $request->setStatus($status);
        $request->setTotalRows(\count($rows));
        $request->setMatchedRows(\count($rows));
        $this->entityManager->persist($request);
        foreach ($rows as $index => [$contentId, $languageCode, $newValues, $oldValues]) {
            $url = 'https://site.test/'.$contentId;
            $row = new BulkEditRow($request, $index + 2, $url, $newValues);
            $row->setContentId($contentId);
            $row->setLanguageCode($languageCode);
            $row->setOldValues($oldValues);
            $row->setStatus(BulkEditRow::STATUS_MATCHED);
            $this->entityManager->persist($row);
        }
        $this->entityManager->flush();

        return $request;
    }

    /**
     * Rows of all requests, by id, re-read from the database.
     *
     * @return BulkEditRow[]
     */
    private function getRows(): array
    {
        $rows = $this->entityManager->getRepository(BulkEditRow::class)->findBy([], ['id' => 'ASC']);
        foreach ($rows as $row) {
            $this->entityManager->refresh($row);
        }

        return $rows;
    }

    /**
     * @return array{0: string, 1: mixed}|null first call of the given content service method
     */
    private function findCall(string $method): ?array
    {
        foreach ($this->calls as $call) {
            if ($call[0] === $method) {
                return $call;
            }
        }

        return null;
    }

    /**
     * @return int[]
     */
    private function loadedContentIds(): array
    {
        $ids = [];
        foreach ($this->calls as [$method, $detail]) {
            if ('loadContent' === $method) {
                $ids[] = $detail;
            }
        }

        return $ids;
    }

    private function createApplier(
        int $batchSize = self::BATCH_SIZE,
        bool $authorExists = true,
        ?PermissionResolver $authorPermissionResolver = null
    ): RequestApplier {
        $repository = $this->createStub(Repository::class);
        $repository->method('sudo')->willReturnCallback(
            static fn (callable $callback) => $callback($repository)
        );

        $userService = $this->createStub(UserService::class);
        $userService->method('loadUser')->willReturnCallback(static function (int $userId) use ($authorExists): User {
            if (!$authorExists) {
                throw new NotFoundException('User', $userId);
            }

            return new User([
                'content' => new Content([
                    'versionInfo' => new VersionInfo(['contentInfo' => new ContentInfo(['id' => $userId])]),
                ]),
            ]);
        });

        $permissionResolver = $this->createStub(PermissionResolver::class);
        $permissionResolver->method('getCurrentUserReference')->willReturnCallback(fn () => $this->currentUser);
        $permissionResolver->method('setCurrentUserReference')->willReturnCallback(
            function (APIUserReference $user): void {
                $this->currentUser = $user;
            }
        );

        $configResolver = $this->createStub(ConfigResolverInterface::class);
        $configResolver->method('hasParameter')->willReturn(true);
        $configResolver->method('getParameter')->willReturnMap([
            ['fieldtype_metas', 'nova_ezseo', null, [
                'robots' => ['type' => 'select'],
                'title' => [],
                'jsonld' => ['type' => 'jsonld'],
                'custom_flag' => ['type' => 'boolean'],
                'custom_note' => ['type' => 'text'],
            ]],
        ]);

        $authorPermissionResolver ??= $this->createConfiguredStub(PermissionResolver::class, ['canUser' => true]);
        $rowApplier = new RowApplier(
            $repository,
            $this->createContentService(),
            new MetasFieldLocator($configResolver),
            new MetasValueUpdater(new MetasConfig($configResolver)),
            $authorPermissionResolver,
            new NullLogger()
        );

        return new RequestApplier(
            $this->entityManager,
            new RequestStateMachine(),
            new AuthorResolver($repository, $userService),
            $permissionResolver,
            $rowApplier,
            $this->settings(['batch_size' => $batchSize]),
            $authorPermissionResolver,
            null === $this->lockStore ? null : new LockFactory($this->lockStore),
            new NullLogger()
        );
    }

    private function createContentService(): ContentService
    {
        $contentService = $this->createStub(ContentService::class);
        $contentService->method('loadContent')->willReturnCallback(
            function (int $contentId, array $languages, ?int $versionNo = null): Content {
                $this->calls[] = ['loadContent', $contentId];
                $behaviour = $this->behaviours[$contentId] ?? null;
                if ('deleted' === $behaviour) {
                    throw new NotFoundException('Content', $contentId);
                }
                if ('type_error' === $behaviour) {
                    throw new TypeError('Programming error');
                }
                if (null !== $versionNo && $versionNo > 1) {
                    $title = $this->publishedTitles[$contentId];

                    return $this->buildContent($contentId, $languages[0], $versionNo, $title);
                }

                return $this->buildContent($contentId, $languages[0]);
            }
        );
        $contentService->method('loadVersions')->willReturnCallback(
            function (ContentInfo $contentInfo, ?int $status = null): array {
                $this->calls[] = ['loadVersions', $status];
                $versionNo = isset($this->publishedTitles[$contentInfo->id]) ? 2 : 1;

                return [new VersionInfo(['versionNo' => $versionNo, 'status' => APIVersionInfo::STATUS_PUBLISHED])];
            }
        );
        $contentService->method('createContentDraft')->willReturnCallback(
            function (ContentInfo $contentInfo, ?APIVersionInfo $versionInfo = null): Content {
                $this->track('createContentDraft', $contentInfo->id);
                $this->draftSources[$contentInfo->id] = $versionInfo?->versionNo;
                if ('unauthorized_draft' === ($this->behaviours[$contentInfo->id] ?? null)) {
                    throw new UnauthorizedException('content', 'edit', ['contentId' => $contentInfo->id]);
                }

                return $this->buildContent($contentInfo->id, 'eng-GB', 2);
            }
        );
        $contentService->method('newContentUpdateStruct')->willReturnCallback(
            static fn () => new ContentUpdateStruct()
        );
        $contentService->method('updateContent')->willReturnCallback(
            function (APIVersionInfo $versionInfo, APIContentUpdateStruct $struct, ?array $validate): Content {
                $contentId = $versionInfo->getContentInfo()->id;
                $this->track('updateContent', $contentId, ['struct' => $struct, 'validate' => $validate]);
                if ('invalid_on_update' === ($this->behaviours[$contentId] ?? null)) {
                    throw new ContentFieldValidationException([
                        42 => ['eng-GB' => new ValidationError('Title too long')],
                    ]);
                }

                return $this->buildContent($contentId, 'eng-GB', 2);
            }
        );
        $contentService->method('publishVersion')->willReturnCallback(
            function (APIVersionInfo $versionInfo, array $translations): Content {
                $contentId = $versionInfo->getContentInfo()->id;
                $this->track('publishVersion', $contentId, $translations);
                if ('runtime_on_publish' === ($this->behaviours[$contentId] ?? null)) {
                    throw new RuntimeException('Solr is down');
                }

                return $this->buildContent($contentId, 'eng-GB', 2);
            }
        );
        $contentService->method('deleteVersion')->willReturnCallback(
            function (APIVersionInfo $versionInfo): void {
                $this->calls[] = ['deleteVersion', $versionInfo->getContentInfo()->id];
            }
        );

        return $contentService;
    }

    private function track(string $method, int $contentId, mixed $detail = null): void
    {
        $this->calls[] = [$method, $detail ?? $contentId];
        $this->usersDuringCalls[$method.'#'.$contentId] = $this->currentUser->getUserId();
    }

    private function buildContent(
        int $contentId,
        string $languageCode,
        int $versionNo = 1,
        string $title = 'Old title'
    ): Content {
        $fieldDefinitions = [new FieldDefinition(['identifier' => 'title', 'fieldTypeIdentifier' => 'ezstring'])];
        $fields = [];
        if ('no_metas' !== ($this->behaviours[$contentId] ?? null)) {
            $fieldDefinitions[] = new FieldDefinition([
                'id' => 42,
                'identifier' => 'my_seo',
                'fieldTypeIdentifier' => 'novaseometas',
            ]);
            $fields[] = new Field([
                'fieldDefIdentifier' => 'my_seo',
                'value' => new MetasValue([
                    new Meta('title', $title),
                    new Meta('description', 'Old description'),
                    ...($this->storedMetas[$contentId] ?? []),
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
                'versionNo' => $versionNo,
                // content 105 only exists in English
                'languageCodes' => 105 === $contentId ? ['eng-GB'] : ['eng-GB', 'fre-FR'],
                'names' => [$languageCode => 'Content '.$contentId],
                'contentInfo' => new ContentInfo(['id' => $contentId, 'mainLanguageCode' => 'eng-GB']),
            ]),
        ]);
    }
}
