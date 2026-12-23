<?php

/**
 * NovaeZSEOBundle RowApplier.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Apply;

use Exception;
use Ibexa\Contracts\Core\FieldType\ValidationError;
use Ibexa\Contracts\Core\Limitation\Target\Builder\VersionBuilder;
use Ibexa\Contracts\Core\Repository\ContentService;
use Ibexa\Contracts\Core\Repository\Exceptions\ContentFieldValidationException;
use Ibexa\Contracts\Core\Repository\Exceptions\NotFoundException;
use Ibexa\Contracts\Core\Repository\Exceptions\UnauthorizedException;
use Ibexa\Contracts\Core\Repository\PermissionResolver;
use Ibexa\Contracts\Core\Repository\Repository;
use Ibexa\Contracts\Core\Repository\Values\Content\Content;
use Ibexa\Contracts\Core\Repository\Values\Content\ContentUpdateStruct;
use Ibexa\Contracts\Core\Repository\Values\Content\VersionInfo;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\Analysis\RequestAnalyser;
use Novactive\Bundle\eZSEOBundle\Core\BulkEdit\RowReason;
use Novactive\Bundle\eZSEOBundle\Core\FieldType\Metas\MetasFieldLocator;
use Novactive\Bundle\eZSEOBundle\Core\FieldType\Metas\Value as MetasValue;
use Novactive\Bundle\eZSEOBundle\Core\Url\UrlMatchResult;
use Novactive\Bundle\eZSEOBundle\Entity\BulkEditRow;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Applies one confirmed row of a bulk edit request: sets its status and reason, flushing is left to the caller.
 *
 * Loads the content in the row language, flags `changedSinceAnalysis` when the current values differ from the ones
 * captured by the analysis, then either `unchanged` (every new value is already the current one: no new version) or
 * draft -> update of the metas field only (other metas preserved) -> publish of the row language => `applied`. Any
 * error => `failed` with an encoded reason (RowReason) and the draft is deleted. The values are compared with the
 * latest published version, checked without the persistence cache, so a cache left stale by a crash does not cause
 * a second identical version.
 *
 * Permissions: Ibexa Messenger runs every handler inside Repository::sudo(), so the repository services do NOT
 * check the author's rights in the worker: `$authorPermissionResolver` (a dedicated, never-sudo
 * PermissionResolver instance, on which RequestApplier sets the request author) checks the author's content/edit and
 * content/publish rights explicitly before each draft, with the same targets as ContentService; a denied row is
 * `failed` (permission denied).
 *
 * Never uses the request stack, the current siteaccess nor URL generation (it runs in a worker).
 *
 * @SuppressWarnings(PHPMD.CouplingBetweenObjects)
 */
class RowApplier
{
    public const REASON_PERMISSION_DENIED = 'bulk_edit.error.permission_denied';
    public const REASON_APPLY_FAILED = 'bulk_edit.error.apply_failed';

    public function __construct(
        private readonly Repository $repository,
        private readonly ContentService $contentService,
        private readonly MetasFieldLocator $metasFieldLocator,
        private readonly MetasValueUpdater $valueUpdater,
        private readonly PermissionResolver $authorPermissionResolver,
        private readonly LoggerInterface $logger = new NullLogger()
    ) {
    }

    public function __invoke(BulkEditRow $row): void
    {
        $contentId = $row->getContentId();
        $languageCode = $row->getLanguageCode();
        if (null === $contentId || null === $languageCode) {
            $this->failRow($row, UrlMatchResult::REASON_CONTENT_NOT_FOUND);

            return;
        }

        $draft = null;
        try {
            $content = $this->loadLatestPublished(
                $this->contentService->loadContent($contentId, [$languageCode], null, false),
                $languageCode
            );
            $fieldDefinition = ($this->metasFieldLocator)($content->getContentType());
            if (null === $fieldDefinition) {
                $this->failRow($row, RequestAnalyser::REASON_CONTENT_NO_METAS);

                return;
            }
            if (!\in_array($languageCode, $content->getVersionInfo()->getLanguageCodes(), true)) {
                $this->failRow($row, UrlMatchResult::REASON_CONTENT_NOT_FOUND);

                return;
            }

            $currentValue = $content->getField($fieldDefinition->identifier, $languageCode)?->value;
            $currentValue = $currentValue instanceof MetasValue ? $currentValue : new MetasValue();
            $currentValues = $this->metasFieldLocator->indexByName($currentValue);
            // empty value = unchanged: never blanks a meta (the validator already drops them, defence in depth)
            $newValues = array_filter(
                $row->getNewValues(),
                static fn (mixed $value): bool => null !== $value && '' !== trim((string) $value)
            );
            $row->setChangedSinceAnalysis(
                $this->valueUpdater->hasChangedSinceAnalysis($currentValues, $row->getOldValues(), $newValues)
            );

            if (!$this->valueUpdater->needsUpdate($currentValues, $newValues)) {
                $row->setStatus(BulkEditRow::STATUS_UNCHANGED);
                $row->setReason(null);

                return;
            }

            $updateStruct = $this->contentService->newContentUpdateStruct();
            $updateStruct->initialLanguageCode = $languageCode;
            $updateStruct->setField(
                $fieldDefinition->identifier,
                $this->valueUpdater->buildValue($currentValue, $newValues),
                $languageCode
            );
            if (!$this->authorCanUpdate($content, $updateStruct, $languageCode)) {
                $this->failRow($row, self::REASON_PERMISSION_DENIED);

                return;
            }

            $draft = $this->contentService->createContentDraft(
                $content->getContentInfo(),
                $content->getVersionInfo()
            );
            $draft = $this->contentService->updateContent(
                $draft->getVersionInfo(),
                $updateStruct,
                [$fieldDefinition->identifier]
            );
            $this->contentService->publishVersion($draft->getVersionInfo(), [$languageCode]);
            $draft = null;

            $row->setStatus(BulkEditRow::STATUS_APPLIED);
            $row->setReason(null);
        } catch (UnauthorizedException) {
            $this->failRow($row, self::REASON_PERMISSION_DENIED);
        } catch (NotFoundException) {
            $this->failRow($row, UrlMatchResult::REASON_CONTENT_NOT_FOUND);
        } catch (Exception $exception) {
            $this->logger->warning(
                sprintf('Bulk edit row #%d could not be applied: %s', $row->getId(), $exception->getMessage()),
                ['exception' => $exception]
            );
            $this->failRow($row, self::REASON_APPLY_FAILED, ['%detail%' => $this->describe($exception)]);
        } finally {
            if (null !== $draft) {
                $this->deleteDraft($draft);
            }
        }
    }

    /**
     * The persistence cache is invalidated only after the database commit: a worker killed in between (e.g. right
     * after a publication) leaves a cached content that is older than the published one until the cache expires.
     * The published version list with an explicit status is never cached, so it tells whether the loaded content is
     * the latest published version; if not, that version is loaded explicitly (its cache key differs). This keeps a
     * re-run after such a crash `unchanged` instead of publishing an identical version again.
     */
    private function loadLatestPublished(Content $content, string $languageCode): Content
    {
        $contentInfo = $content->getContentInfo();
        $loadedVersionNo = $content->getVersionInfo()->versionNo;
        $latestVersionNo = $loadedVersionNo;
        $publishedVersions = $this->repository->sudo(
            fn (): iterable => $this->contentService->loadVersions($contentInfo, VersionInfo::STATUS_PUBLISHED)
        );
        foreach ($publishedVersions as $versionInfo) {
            $latestVersionNo = max($latestVersionNo, $versionInfo->versionNo);
        }
        if ($latestVersionNo === $loadedVersionNo) {
            return $content;
        }
        $this->logger->info(
            sprintf(
                'Bulk edit: cached content #%d is version %d, version %d is published; reloading it.',
                $contentInfo->id,
                $loadedVersionNo,
                $latestVersionNo
            )
        );

        return $this->repository->sudo(
            fn (): Content => $this->contentService->loadContent(
                $contentInfo->id,
                [$languageCode],
                $latestVersionNo,
                false
            )
        );
    }

    /**
     * Same checks as ContentService::createContentDraft(), updateContent() and publishVersion(), evaluated by the
     * dedicated resolver (the shared one grants everything inside the Messenger sudo).
     */
    private function authorCanUpdate(Content $content, ContentUpdateStruct $updateStruct, string $languageCode): bool
    {
        $resolver = $this->authorPermissionResolver;

        return $resolver->canUser(
            'content',
            'edit',
            $content->getContentInfo(),
            [(new VersionBuilder())->changeStatusTo(VersionInfo::STATUS_DRAFT)->build()]
        ) && $resolver->canUser(
            'content',
            'edit',
            $content,
            [(new VersionBuilder())->updateFieldsTo($languageCode, $updateStruct->fields)->build()]
        ) && $resolver->canUser(
            'content',
            'publish',
            $content,
            [(new VersionBuilder())->publishTranslations([$languageCode])->build()]
        );
    }

    /**
     * The draft was created by the request itself: it is removed as admin, the author may lack `versionremove`.
     */
    private function deleteDraft(Content $draft): void
    {
        try {
            $this->repository->sudo(fn () => $this->contentService->deleteVersion($draft->getVersionInfo()));
        } catch (Throwable $exception) {
            $this->logger->warning(
                sprintf(
                    'Unable to delete the bulk edit draft of content #%d: %s',
                    $draft->getVersionInfo()->getContentInfo()->id,
                    $exception->getMessage()
                ),
                ['exception' => $exception]
            );
        }
    }

    private function describe(Exception $exception): string
    {
        if (!$exception instanceof ContentFieldValidationException) {
            return $exception->getMessage();
        }
        $messages = [];
        $fieldErrors = (array) $exception->getFieldErrors();
        array_walk_recursive(
            $fieldErrors,
            static function ($error) use (&$messages): void {
                if ($error instanceof ValidationError) {
                    $messages[] = (string) $error->getTranslatableMessage();
                }
            }
        );

        return [] === $messages ? $exception->getMessage() : implode('; ', array_unique($messages));
    }

    /**
     * @param array<string, scalar|null> $params
     */
    private function failRow(BulkEditRow $row, string $reasonKey, array $params = []): void
    {
        $row->setStatus(BulkEditRow::STATUS_FAILED);
        $row->setReason(RowReason::encode($reasonKey, $params));
    }
}
