<?php

/**
 * NovaeZSEOBundle BulkEditRow.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @author    Novactive <m.bouchaala@novactive.com>
 * @copyright 2015 Novactive
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * @ORM\Table(
 *     name="novaseo_bulk_row",
 *     indexes={
 *         @ORM\Index(name="novaseo_bulk_row_request_status_idx", columns={"request_id", "status"}),
 *         @ORM\Index(name="novaseo_bulk_row_request_line_idx", columns={"request_id", "line_number"})
 *     }
 * )
 *
 * @ORM\Entity(repositoryClass=BulkEditRowRepository::class)
 */
class BulkEditRow
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_MATCHED = 'matched';
    public const STATUS_UNMATCHED = 'unmatched';
    public const STATUS_INVALID = 'invalid';
    public const STATUS_DUPLICATE = 'duplicate';
    public const STATUS_APPLIED = 'applied';
    public const STATUS_UNCHANGED = 'unchanged';
    public const STATUS_FAILED = 'failed';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_MATCHED,
        self::STATUS_UNMATCHED,
        self::STATUS_INVALID,
        self::STATUS_DUPLICATE,
        self::STATUS_APPLIED,
        self::STATUS_UNCHANGED,
        self::STATUS_FAILED,
    ];

    /**
     * Statuses of rows rejected by the analysis (counted as "errorRows").
     */
    public const ERROR_STATUSES = [
        self::STATUS_UNMATCHED,
        self::STATUS_INVALID,
        self::STATUS_DUPLICATE,
    ];

    /**
     * @var int|null
     *
     * @ORM\Column(name="id", type="integer")
     *
     * @ORM\Id
     *
     * @ORM\GeneratedValue(strategy="IDENTITY")
     */
    protected $id;

    /**
     * @var BulkEditRequest
     *
     * @ORM\ManyToOne(targetEntity="BulkEditRequest")
     *
     * @ORM\JoinColumn(name="request_id", referencedColumnName="id", nullable=false, onDelete="CASCADE")
     */
    protected $request;

    /**
     * @var int
     *
     * @ORM\Column(name="line_number", type="integer")
     */
    protected $lineNumber;

    /**
     * @var string
     *
     * @ORM\Column(name="url", type="string", length=2048)
     */
    protected $url;

    /**
     * @var string|null
     *
     * @ORM\Column(name="siteaccess", type="string", nullable=true)
     */
    protected $siteaccess;

    /**
     * @var int|null
     *
     * @ORM\Column(name="content_id", type="integer", nullable=true)
     */
    protected $contentId;

    /**
     * @var string|null
     *
     * @ORM\Column(name="language_code", type="string", length=16, nullable=true)
     */
    protected $languageCode;

    /**
     * @var string|null
     *
     * @ORM\Column(name="content_name", type="string", nullable=true)
     */
    protected $contentName;

    /**
     * @var array<string, mixed>
     *
     * @ORM\Column(name="new_values", type="json")
     */
    protected $newValues = [];

    /**
     * @var array<string, mixed>
     *
     * @ORM\Column(name="old_values", type="json")
     */
    protected $oldValues = [];

    /**
     * @var string
     *
     * @ORM\Column(name="status", type="string", length=16)
     */
    protected $status = self::STATUS_PENDING;

    /**
     * @var string|null
     *
     * @ORM\Column(name="reason", type="text", nullable=true)
     */
    protected $reason;

    /**
     * @var bool
     *
     * @ORM\Column(name="changed_since_analysis", type="boolean")
     */
    protected $changedSinceAnalysis = false;

    /**
     * @param array<string, mixed> $newValues
     */
    public function __construct(
        BulkEditRequest $request,
        int $lineNumber,
        string $url,
        array $newValues = []
    ) {
        $this->request = $request;
        $this->lineNumber = $lineNumber;
        $this->url = $url;
        $this->newValues = $newValues;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRequest(): BulkEditRequest
    {
        return $this->request;
    }

    public function getLineNumber(): int
    {
        return $this->lineNumber;
    }

    public function getUrl(): string
    {
        return $this->url;
    }

    public function getSiteaccess(): ?string
    {
        return $this->siteaccess;
    }

    public function setSiteaccess(?string $siteaccess): void
    {
        $this->siteaccess = $siteaccess;
    }

    public function getContentId(): ?int
    {
        return $this->contentId;
    }

    public function setContentId(?int $contentId): void
    {
        $this->contentId = $contentId;
    }

    public function getLanguageCode(): ?string
    {
        return $this->languageCode;
    }

    public function setLanguageCode(?string $languageCode): void
    {
        $this->languageCode = $languageCode;
    }

    public function getContentName(): ?string
    {
        return $this->contentName;
    }

    public function setContentName(?string $contentName): void
    {
        $this->contentName = $contentName;
    }

    /**
     * @return array<string, mixed>
     */
    public function getNewValues(): array
    {
        return $this->newValues;
    }

    /**
     * @param array<string, mixed> $newValues
     */
    public function setNewValues(array $newValues): void
    {
        $this->newValues = $newValues;
    }

    /**
     * @return array<string, mixed>
     */
    public function getOldValues(): array
    {
        return $this->oldValues;
    }

    /**
     * @param array<string, mixed> $oldValues
     */
    public function setOldValues(array $oldValues): void
    {
        $this->oldValues = $oldValues;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): void
    {
        $this->status = $status;
    }

    public function getReason(): ?string
    {
        return $this->reason;
    }

    public function setReason(?string $reason): void
    {
        $this->reason = $reason;
    }

    public function isChangedSinceAnalysis(): bool
    {
        return $this->changedSinceAnalysis;
    }

    public function setChangedSinceAnalysis(bool $changedSinceAnalysis): void
    {
        $this->changedSinceAnalysis = $changedSinceAnalysis;
    }
}
