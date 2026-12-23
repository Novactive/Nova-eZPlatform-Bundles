<?php

/**
 * NovaeZSEOBundle BulkEditRequest.
 *
 * @package   Novactive\Bundle\eZSEOBundle
 *
 * @author    Novactive <m.bouchaala@novactive.com>
 * @copyright 2015 Novactive
 * @license   https://github.com/Novactive/NovaeZSEOBundle/blob/master/LICENSE MIT Licence
 */

declare(strict_types=1);

namespace Novactive\Bundle\eZSEOBundle\Entity;

use DateTime;
use Doctrine\ORM\Mapping as ORM;

/**
 * @ORM\Table(name="novaseo_bulk_request")
 *
 * @ORM\Entity()
 */
class BulkEditRequest
{
    public const STATUS_PENDING_ANALYSIS = 'pending_analysis';
    public const STATUS_ANALYSING = 'analysing';
    public const STATUS_AWAITING_CONFIRMATION = 'awaiting_confirmation';
    public const STATUS_QUEUED = 'queued';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_PARTIALLY_FAILED = 'partially_failed';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_EXPIRED = 'expired';

    public const STATUSES = [
        self::STATUS_PENDING_ANALYSIS,
        self::STATUS_ANALYSING,
        self::STATUS_AWAITING_CONFIRMATION,
        self::STATUS_QUEUED,
        self::STATUS_PROCESSING,
        self::STATUS_COMPLETED,
        self::STATUS_PARTIALLY_FAILED,
        self::STATUS_FAILED,
        self::STATUS_CANCELLED,
        self::STATUS_EXPIRED,
    ];

    public const TERMINAL_STATUSES = [
        self::STATUS_COMPLETED,
        self::STATUS_PARTIALLY_FAILED,
        self::STATUS_FAILED,
        self::STATUS_CANCELLED,
        self::STATUS_EXPIRED,
    ];

    public const ANALYSIS_STATUSES = [
        self::STATUS_PENDING_ANALYSIS,
        self::STATUS_ANALYSING,
    ];

    public const APPLY_STATUSES = [
        self::STATUS_QUEUED,
        self::STATUS_PROCESSING,
    ];

    /**
     * Statuses a background worker is expected to move on from.
     */
    public const WORKER_STATUSES = [
        ...self::ANALYSIS_STATUSES,
        ...self::APPLY_STATUSES,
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
     * @var int
     *
     * @ORM\Column(name="author_id", type="integer")
     */
    protected $authorId;

    /**
     * @var DateTime
     *
     * @ORM\Column(name="created_at", type="datetime")
     */
    protected $createdAt;

    /**
     * @var DateTime
     *
     * @ORM\Column(name="updated_at", type="datetime")
     */
    protected $updatedAt;

    /**
     * @var string
     *
     * @ORM\Column(name="original_file_name", type="string")
     */
    protected $originalFileName;

    /**
     * @var string
     *
     * @ORM\Column(name="status", type="string", length=32)
     */
    protected $status = self::STATUS_PENDING_ANALYSIS;

    /**
     * @var int
     *
     * @ORM\Column(name="total_rows", type="integer")
     */
    protected $totalRows = 0;

    /**
     * @var int
     *
     * @ORM\Column(name="matched_rows", type="integer")
     */
    protected $matchedRows = 0;

    /**
     * @var int
     *
     * @ORM\Column(name="error_rows", type="integer")
     */
    protected $errorRows = 0;

    /**
     * @var int
     *
     * @ORM\Column(name="applied_rows", type="integer")
     */
    protected $appliedRows = 0;

    /**
     * @var int
     *
     * @ORM\Column(name="unchanged_rows", type="integer")
     */
    protected $unchangedRows = 0;

    /**
     * @var int
     *
     * @ORM\Column(name="failed_rows", type="integer")
     */
    protected $failedRows = 0;

    /**
     * @var DateTime|null
     *
     * @ORM\Column(name="expires_at", type="datetime", nullable=true)
     */
    protected $expiresAt;

    /**
     * @var string|null
     *
     * @ORM\Column(name="error_message", type="text", nullable=true)
     */
    protected $errorMessage;

    public function __construct(int $authorId, string $originalFileName)
    {
        $this->authorId = $authorId;
        $this->originalFileName = $originalFileName;
        $this->createdAt = new DateTime();
        $this->updatedAt = new DateTime();
    }

    public static function isTerminalStatus(string $status): bool
    {
        return in_array($status, self::TERMINAL_STATUSES, true);
    }

    public function isTerminal(): bool
    {
        return self::isTerminalStatus($this->status);
    }

    public function isAwaitingConfirmation(): bool
    {
        return self::STATUS_AWAITING_CONFIRMATION === $this->status;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAuthorId(): int
    {
        return $this->authorId;
    }

    public function getCreatedAt(): DateTime
    {
        return $this->createdAt;
    }

    public function setCreatedAt(DateTime $createdAt): void
    {
        $this->createdAt = $createdAt;
    }

    public function getUpdatedAt(): DateTime
    {
        return $this->updatedAt;
    }

    public function setUpdatedAt(DateTime $updatedAt): void
    {
        $this->updatedAt = $updatedAt;
    }

    public function getOriginalFileName(): string
    {
        return $this->originalFileName;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): void
    {
        $this->status = $status;
    }

    public function getTotalRows(): int
    {
        return $this->totalRows;
    }

    public function setTotalRows(int $totalRows): void
    {
        $this->totalRows = $totalRows;
    }

    public function getMatchedRows(): int
    {
        return $this->matchedRows;
    }

    public function setMatchedRows(int $matchedRows): void
    {
        $this->matchedRows = $matchedRows;
    }

    public function getErrorRows(): int
    {
        return $this->errorRows;
    }

    public function setErrorRows(int $errorRows): void
    {
        $this->errorRows = $errorRows;
    }

    public function getAppliedRows(): int
    {
        return $this->appliedRows;
    }

    public function setAppliedRows(int $appliedRows): void
    {
        $this->appliedRows = $appliedRows;
    }

    public function getUnchangedRows(): int
    {
        return $this->unchangedRows;
    }

    public function setUnchangedRows(int $unchangedRows): void
    {
        $this->unchangedRows = $unchangedRows;
    }

    public function getFailedRows(): int
    {
        return $this->failedRows;
    }

    public function setFailedRows(int $failedRows): void
    {
        $this->failedRows = $failedRows;
    }

    public function getExpiresAt(): ?DateTime
    {
        return $this->expiresAt;
    }

    public function setExpiresAt(?DateTime $expiresAt): void
    {
        $this->expiresAt = $expiresAt;
    }

    public function getErrorMessage(): ?string
    {
        return $this->errorMessage;
    }

    public function setErrorMessage(?string $errorMessage): void
    {
        $this->errorMessage = $errorMessage;
    }
}
