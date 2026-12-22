<?php

declare(strict_types=1);

namespace AlmaviaCX\Bundle\IbexaImportExport\Execution;

use Doctrine\ORM\Mapping as ORM;

/**
 * @ORM\Entity
 * @ORM\Table(
 *     name="import_export_execution_record",
 *     indexes={@ORM\Index(name="execution_level_idx", columns={"execution_id", "level"})}
 * )
 * @phpstan-import-type Record from \Monolog\Logger
 */
class ExecutionRecord
{
    /**
     * @ORM\Id
     * @ORM\GeneratedValue
     * @ORM\Column(type="integer")
     */
    protected ?int $id = null;

    /**
     * @ORM\Column(type="object")
     *
     * @var Record
     */
    protected array $record;

    /**
     * @ORM\Column
     */
    protected int $level;

    /**
     * @ORM\ManyToOne(targetEntity=Execution::class, inversedBy="records")
     * @ORM\JoinColumn(name="execution_id", referencedColumnName="id")
     */
    protected ?Execution $execution = null;

    /**
     * @param Record $record
     */
    public function __construct(
        array $record
    ) {
        $this->record = $record;
        $this->level = $record['level'];
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * @return Record
     */
    public function getRecord(): array
    {
        return $this->record;
    }

    /**
     * @param Record $record
     */
    public function setRecord(array $record): void
    {
        $this->record = $record;
    }

    public function getExecution(): ?Execution
    {
        return $this->execution;
    }

    public function setExecution(Execution $execution): void
    {
        $this->execution = $execution;
    }

    public function getLevel(): int
    {
        return $this->level;
    }

    public function setLevel(int $level): void
    {
        $this->level = $level;
    }
}
