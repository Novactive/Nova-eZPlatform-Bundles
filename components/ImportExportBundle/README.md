# AlmaviaCX Ibexa Import/Export Bundle

Import / Export workflow :


A `job` trigger a `workflow`

A `workflow` call a `reader` to get a list of items, then use a list of `step` to filter/modify the items and finally pass them to a list of `writer`


## Step

A step service must implement `AlmaviaCX\Bundle\IbexaImportExport\Step\StepInterface` and have the tag `almaviacx.import_export.component`

The bundle provide the `AlmaviaCX\Bundle\IbexaImportExport\Step\AbstractStep` to simplify the creation of a service

### Provided steps

#### AlmaviaCX\Bundle\IbexaImportExport\Step\IbexaContentToArrayStep

Transform a content into an associative array. Take a map as argument to extract properties from a content to generate the associative array

More explaination on the transformation process [here](./doc/ibexa_content_to_array_step.md)

Options are :
- map (array representing the resulting associative array. each entry value correspond to a property of the content. ex : `["title" => "content.fields[title].value"]`)

## Writer

# Update 0.x => 1.x

```mysql
ALTER TABLE import_export_job_record RENAME import_export_execution_record;
ALTER TABLE import_export_execution_record CHANGE job_id execution_id INT;
CREATE TABLE import_export_execution
(
    id            INT AUTO_INCREMENT NOT NULL,
    job_id        INT DEFAULT NULL,
    workflowState LONGTEXT           NOT NULL COMMENT '(DC2Type:object)',
    status        INT                NOT NULL,
    options       LONGTEXT           NOT NULL COMMENT '(DC2Type:object)',
    INDEX IDX_43AF329BE04EA9 (job_id),
    PRIMARY KEY (id)
) DEFAULT CHARACTER SET utf8mb4
  COLLATE `utf8mb4_unicode_ci`
  ENGINE = InnoDB;

```

# Update ExecutionRecord primary key (ULID => INT)

`ExecutionRecord` no longer uses a ULID primary key nor the `identifier` column.
Get the exact index names with `bin/console doctrine:schema:update --dump-sql`, then:

```mysql
-- run each statement separately
ALTER TABLE import_export_execution_record
    DROP PRIMARY KEY,
    CHANGE id old_id BINARY(16) NOT NULL, -- use the real type from SHOW CREATE TABLE
    ADD COLUMN id INT AUTO_INCREMENT NOT NULL PRIMARY KEY FIRST,
    ADD INDEX execution_level_idx (execution_id, level);

ALTER TABLE import_export_execution_record
    DROP INDEX UNIQ_<hash>, -- identifier index
    DROP COLUMN identifier,
    DROP COLUMN old_id,
    DROP INDEX IDX_<hash>; -- old execution_id index
```
The table is rebuilt: purge old executions first on big tables.

TODO : migration command
