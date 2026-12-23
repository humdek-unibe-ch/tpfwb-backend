<?php

/*
 * SPDX-FileCopyrightText: 2026 Humdek, University of Bern
 * SPDX-License-Identifier: MPL-2.0
 */

declare(strict_types=1);

namespace App\Service\CMS\Admin;

use App\Entity\DataTable;
use App\Exception\ServiceException;
use App\Service\CMS\DataQuery\AnalysisScope;
use App\Service\CMS\DataRevision\RecordContentRefReader;
use App\Service\CMS\DataRead\DataReadService;
use App\Service\CMS\DataRead\FormRecordReader;
use App\Service\CMS\DataService;
use App\Service\CMS\DataTableService;
use App\Service\CMS\FormFieldKeyResolver;
use App\Service\Security\DataAccessSecurityService;
use App\Util\SpreadsheetText;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin export of one generic-store table as JSON, CSV or Excel (xlsx).
 *
 * The rows are read in stable batches ({@see DataReadService::getDataInBatches()})
 * and written to the output as they arrive, so a table of any size is never held
 * in memory as a list of row arrays. The files are the same as the ones the
 * single read produced: JSON is the pretty-printed list of rows, CSV has one
 * header row with every column that appears in any row and one line per row.
 * Excel has the same header and rows as the CSV, in one sheet.
 *
 * A record written for known content carries its content reference (contract C19)
 * in the column {@see self::CONTENT_REF_COLUMN}, and the page version it was collected on
 * (contract C15) in {@see self::PAGE_REF_COLUMN}: a row without one has no such key,
 * so CSV and Excel show an empty cell for it (the column exists as soon as one row
 * has a reference) and a table whose records all predate the reference is
 * exported exactly as before. A record a plugin wrote out of a random draw also carries
 * the seed of the draw in {@see self::RANDOM_SEED_COLUMN} (contract C14), on the same terms.
 */
final class DataTableExportService
{
    /** The export column of the content a record was written for (`data_rows.content_ref`). */
    public const CONTENT_REF_COLUMN = '_content_ref';

    /** The export column of the page version a record was collected on (`data_rows.page_ref`). */
    public const PAGE_REF_COLUMN = '_page_ref';

    /** The export column of the seed of the random draw a plugin record came out of (the newest revision that names one, contract C14). */
    public const RANDOM_SEED_COLUMN = '_random_seed';

    /** Bytes a spool or an output buffer keeps in memory before PHP moves it to a temporary file. */
    private const MEMORY_LIMIT_BYTES = 4 * 1024 * 1024;

    /** Under Excel's 32,767 per cell, leaving room for characters Excel counts twice. */
    private const XLSX_CELL_MAX = 32000;
    private const XLSX_CUT_MARK = ' [cut: too long for Excel]';

    private const XLSX_CONTENT_TYPE = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /** Person columns removed when the export leaves names out (D357). */
    private const PERSON_COLUMNS = ['user_name', 'user_code', 'id_users'];

    /** Metadata columns of an export row; an input that shares one of these names gets the field-key suffix. */
    private const METADATA_COLUMNS = [
        'record_id',
        'public_id',
        'entry_date',
        'id_users',
        'owner_public_id',
        'user_name',
        'user_code',
        'id_action_trigger_types',
        'triggerType',
        self::CONTENT_REF_COLUMN,
        self::PAGE_REF_COLUMN,
        self::RANDOM_SEED_COLUMN,
        '_is_test',
        '_excluded_at',
        '_excluded_reason',
    ];

    public function __construct(
        private readonly DataReadService $dataRead,
        private readonly FormRecordReader $formRecords,
        private readonly RecordContentRefReader $contentRefs,
        private readonly DataService $dataService,
        private readonly DataTableService $dataTableService,
        private readonly FormFieldKeyResolver $formFieldKeyResolver,
    ) {
    }

    /**
     * The rows the caller may export, in batches. The columns carry the current
     * human input name instead of the immutable `section_<id>` key (issue #56).
     *
     * @param bool $fullAccess a role with delete rights on the table exports every user's rows; anyone else only the rows of the users of their groups
     * @param int|null $userId restrict a full-access export to one user's rows
     * @param AnalysisScope|null $analysis the export of the data browser: leaves out the records of test users and the excluded
     *        records unless the scope includes them, and adds the columns `_is_test`, `_excluded_at`, `_excluded_reason` (C11, C12);
     *        null: every record, no marks
     * @return \Generator<int, array<array-key, mixed>>
     */
    public function batches(DataTable $table, int $currentUserId, bool $fullAccess, ?int $userId, bool $excludeDeleted, int $languageId, int $batchSize = 500, ?AnalysisScope $analysis = null, DataExportOptions $options = new DataExportOptions()): \Generator
    {
        $tableId = (int) $table->getId();
        $onlyOwnerId = $userId !== null && $userId > 0 ? $userId : null;
        $source = $fullAccess
            ? $this->dataRead->getDataInBatches($tableId, $onlyOwnerId, $excludeDeleted, $languageId, $batchSize, $analysis)
            : $this->dataRead->getDataInBatchesWithUserGroupFilter($tableId, $currentUserId, $excludeDeleted, $languageId, $batchSize, $analysis, $onlyOwnerId);

        $columnNames = $this->columnNames($table, $options);
        foreach ($source as $batch) {
            $rows = [];
            foreach ($batch as $row) {
                if ($options->withoutNames) {
                    foreach (self::PERSON_COLUMNS as $personKey) {
                        unset($row[$personKey]);
                    }
                }
                $named = [];
                foreach ($row as $key => $value) {
                    $key = (string) $key;
                    $named[$columnNames[$key] ?? $key] = $value;
                }
                $rows[] = $named;
            }

            yield $this->contentRefs->attachSeeds(
                $this->contentRefs->attachBoth($rows, self::CONTENT_REF_COLUMN, self::PAGE_REF_COLUMN, false),
                self::RANDOM_SEED_COLUMN,
            );
        }
    }

    /**
     * The rows as the file of a format: `xlsx`, `json`, or CSV for any other format.
     *
     * @param iterable<array<array-key, mixed>> $batches
     * @return array{content: string, contentType: string}
     */
    public function render(string $format, iterable $batches, DataExportOptions $options = new DataExportOptions()): array
    {
        return match ($format) {
            'xlsx' => ['content' => $this->xlsx($batches), 'contentType' => self::XLSX_CONTENT_TYPE],
            'json' => ['content' => $this->json($batches), 'contentType' => 'application/json'],
            default => ['content' => $this->csv($batches, $options), 'contentType' => 'text/csv; charset=UTF-8'],
        };
    }

    /**
     * One zip archive holding a file per entry, as its content. The archive is created first and the
     * entries are taken one by one, so a caller that renders each file when it is asked for holds one file
     * besides the archive.
     *
     * @param iterable<array{name: string, content: string}> $entries
     *
     * @throws ServiceException when the temporary file or the archive cannot be created
     */
    public function zip(iterable $entries): string
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'tpfwb_export_');
        if ($tmpFile === false) {
            throw ServiceException::withText('temp_file_create_failed', 'Could not create temporary file', Response::HTTP_INTERNAL_SERVER_ERROR);
        }

        $zip = new \ZipArchive();
        $open = false;
        try {
            $open = $zip->open($tmpFile, \ZipArchive::OVERWRITE) === true;
            if (!$open) {
                throw ServiceException::withText('zip_create_failed', 'Could not create ZIP archive', Response::HTTP_INTERNAL_SERVER_ERROR);
            }

            foreach ($entries as $entry) {
                $zip->addFromString($entry['name'], $entry['content']);
            }

            $zip->close();
            $open = false;

            return (string) file_get_contents($tmpFile);
        } finally {
            if ($open) {
                $this->discard($zip);
            }
            @unlink($tmpFile);
        }
    }

    /**
     * One table as a file of a format, named after the label of the table. A role with the delete right on
     * the table exports the rows of every user; anyone else the rows of the users of their groups. The rows
     * are read in batches and written as they arrive.
     *
     * @param string $fallbackLabel names the file when the table has neither a display name nor a name
     * @return array{content: string, contentType: string, filename: string}
     */
    public function file(DataTable $table, string $format, int $currentUserId, ?int $userId, bool $excludeDeleted, int $languageId, ?AnalysisScope $analysis, string $fallbackLabel = '', DataExportOptions $options = new DataExportOptions()): array
    {
        $fullAccess = $this->dataTableService->canAccessDataTable($currentUserId, (int) $table->getId(), DataAccessSecurityService::PERMISSION_DELETE);
        $batches = $this->batches($table, $currentUserId, $fullAccess, $userId, $excludeDeleted, $languageId, 500, $analysis, $options);

        $label = $table->getDisplayName() ?? $table->getName() ?? $fallbackLabel;

        return $this->render($format, $batches, $options) + ['filename' => $this->fileLabel((string) $label, (int) $table->getId()) . '.' . $format];
    }

    /**
     * The tables as one zip with a file per table, once the user may read every one of them.
     *
     * @param list<string> $tableNames
     *
     * @throws ServiceException 404 for a table that does not exist, 403 for one the user may not read
     */
    public function zipOfTables(array $tableNames, string $format, int $currentUserId, ?int $userId, bool $excludeDeleted, int $languageId, AnalysisScope $analysis, DataExportOptions $options = new DataExportOptions()): string
    {
        // Authorise all tables up-front; 403 on first unauthorised table
        $tables = [];
        foreach ($tableNames as $name) {
            $dataTable = $this->dataService->getDataTableByName($name);
            if (!$dataTable) {
                throw ServiceException::withText('data_table_not_found', "Data table not found: {$name}", Response::HTTP_NOT_FOUND);
            }
            if (!$this->dataTableService->canAccessDataTable($currentUserId, (int) $dataTable->getId(), DataAccessSecurityService::PERMISSION_READ)) {
                throw ServiceException::withText('access_denied', "Access denied for table: {$name}", Response::HTTP_FORBIDDEN);
            }
            $tables[] = $dataTable;
        }

        return $this->zip($this->filesOf($tables, $format, $currentUserId, $userId, $excludeDeleted, $languageId, $analysis, $options));
    }

    /**
     * The file of each table, rendered when the next one is asked for.
     *
     * @param list<DataTable> $tables
     * @return \Generator<int, array{name: string, content: string}>
     */
    private function filesOf(array $tables, string $format, int $currentUserId, ?int $userId, bool $excludeDeleted, int $languageId, ?AnalysisScope $analysis, DataExportOptions $options = new DataExportOptions()): \Generator
    {
        $used = [];
        foreach ($tables as $dataTable) {
            $file = $this->file($dataTable, $format, $currentUserId, $userId, $excludeDeleted, $languageId, $analysis, '', $options);
            $filename = $file['filename'];
            $taken = mb_strtolower($filename, 'UTF-8');
            if (isset($used[$taken])) {
                $filename = $this->fileLabel((string) ($dataTable->getDisplayName() ?? $dataTable->getName() ?? ''), (int) $dataTable->getId())
                    . '_' . (int) $dataTable->getId() . '.' . $format;
            }
            yield ['name' => $this->uniqueName($filename, $used), 'content' => $file['content']];
        }
    }

    /**
     * A zip entry name that is unique without regard to letter case. The second
     * `Feedback.csv` is named by the caller with the table id (`Feedback_<id>.csv`).
     *
     * @param array<string, true> $used lowercase names already taken
     */
    private function uniqueName(string $filename, array &$used): string
    {
        $key = mb_strtolower($filename, 'UTF-8');
        if (!isset($used[$key])) {
            $used[$key] = true;

            return $filename;
        }

        $dot = strrpos($filename, '.');
        $stem = $dot === false ? $filename : substr($filename, 0, $dot);
        $ext = $dot === false ? '' : substr($filename, $dot);
        $n = 2;
        do {
            $candidate = $stem . '_' . $n . $ext;
            $ck = mb_strtolower($candidate, 'UTF-8');
            ++$n;
        } while (isset($used[$ck]));
        $used[$ck] = true;

        return $candidate;
    }

    /**
     * Field key to the column name of an export. A name used by one field keeps
     * it; two fields that share a name, or a name that equals a metadata column,
     * both (or that field) become `<name>__<field key>`. With names left out,
     * `user_name`, `user_code` and `id_users` are not metadata of this file, so
     * an input of that name keeps it.
     *
     * @return array<string, string>
     */
    private function columnNames(DataTable $table, DataExportOptions $options = new DataExportOptions()): array
    {
        $tableName = (string) $table->getName();
        $labels = $this->formFieldKeyResolver->getFieldKeyToName($tableName);
        if ($labels === []) {
            $labels = $this->formRecords->getColumnDisplayLabels((int) $table->getId());
        }

        $counts = [];
        foreach ($labels as $name) {
            $counts[$name] = ($counts[$name] ?? 0) + 1;
        }

        $metadataNames = self::METADATA_COLUMNS;
        if ($options->withoutNames) {
            $metadataNames = array_values(array_filter(
                $metadataNames,
                static fn (string $name): bool => !in_array($name, self::PERSON_COLUMNS, true),
            ));
        }
        $metadata = array_fill_keys($metadataNames, true);
        $names = [];
        foreach ($labels as $key => $name) {
            $names[$key] = (($counts[$name] ?? 0) > 1 || isset($metadata[$name]))
                ? $name . '__' . $key
                : $name;
        }

        return $names;
    }

    private function fileLabel(string $label, int $tableId): string
    {
        $safe = preg_replace('/[^\p{L}\p{N}_\-]+/u', '_', $label);
        $safe = is_string($safe) ? trim($safe, '_') : '';

        return $safe === '' ? 'table_' . $tableId : $safe;
    }

    /**
     * The pretty-printed JSON list of the rows.
     *
     * @param iterable<array<array-key, mixed>> $batches
     */
    public function json(iterable $batches): string
    {
        $out = $this->buffer();
        $first = true;
        foreach ($batches as $batch) {
            foreach ($batch as $row) {
                $text = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
                // A row sits one level deeper inside the list than it is written alone.
                fwrite($out, ($first ? "[\n" : ",\n") . '    ' . str_replace("\n", "\n    ", $text));
                $first = false;
            }
        }
        fwrite($out, $first ? '[]' : "\n]");

        return $this->contents($out);
    }

    /**
     * CSV of the rows: the header is every column that appears in any row, in the
     * order the columns first appear; a row without a cell has an empty one. A
     * table without rows gives an empty file.
     *
     * The header is only known after the last row, so the rows are spooled
     * (memory first, then a temporary file) and written once the header is.
     *
     * @param iterable<array<array-key, mixed>> $batches
     */
    public function csv(iterable $batches, DataExportOptions $options = new DataExportOptions()): string
    {
        $spooled = $this->spool($batches);
        if ($spooled === null) {
            return '';
        }
        [$headers, $spool] = $spooled;

        $out = $this->buffer();
        $safe = $options->spreadsheetSafe;
        fputcsv($out, $safe ? array_map(SpreadsheetText::safe(...), $headers) : $headers, escape: '');
        foreach ($this->spooledRows($spool) as $row) {
            $line = [];
            foreach ($headers as $column) {
                $value = $row[$column] ?? null;
                $text = is_scalar($value) ? (string) $value : '';
                $line[] = $safe ? SpreadsheetText::safe($text) : $text;
            }
            fputcsv($out, $line, escape: '');
        }

        return $this->contents($out);
    }

    /**
     * Excel workbook (xlsx) with one sheet: the CSV's header and rows. Text
     * stays text (an id like `007` keeps its zeros, a value starting with `=`
     * is never a formula); only integer and decimal values become numbers. A
     * table without rows gives a sheet without rows.
     *
     * Written with ZipArchive: an xlsx file is a zip of a few XML parts, and
     * the export needs no styles, so no spreadsheet library is involved.
     *
     * @param iterable<array<array-key, mixed>> $batches
     */
    public function xlsx(iterable $batches): string
    {
        $sheet = $this->buffer();
        fwrite($sheet, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n"
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>');

        $spooled = $this->spool($batches);
        if ($spooled !== null) {
            [$headers, $spool] = $spooled;
            fwrite($sheet, $this->xlsxRow($headers));
            foreach ($this->spooledRows($spool) as $row) {
                $line = [];
                foreach ($headers as $column) {
                    $value = $row[$column] ?? null;
                    $line[] = is_scalar($value) ? $value : '';
                }
                fwrite($sheet, $this->xlsxRow($line));
            }
        }
        fwrite($sheet, '</sheetData></worksheet>');

        $file = tempnam(sys_get_temp_dir(), 'tpfwb_xlsx_');
        if ($file === false) {
            throw new \RuntimeException('Could not create a temporary file for the export.');
        }
        $zip = new \ZipArchive();
        $open = false;
        try {
            $open = $zip->open($file, \ZipArchive::OVERWRITE) === true;
            if (!$open) {
                throw new \RuntimeException('Could not create the Excel file.');
            }
            $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                . '<Default Extension="xml" ContentType="application/xml"/>'
                . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                . '</Types>');
            $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                . '</Relationships>');
            $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . '<sheets><sheet name="Data" sheetId="1" r:id="rId1"/></sheets></workbook>');
            $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                . '</Relationships>');
            $zip->addFromString('xl/worksheets/sheet1.xml', $this->contents($sheet));
            $zip->close();
            $open = false;

            return (string) file_get_contents($file);
        } finally {
            if ($open) {
                $this->discard($zip);
            }
            @unlink($file);
        }
    }

    /**
     * Close an archive that failed halfway without writing it. An archive left open is written when PHP frees
     * it, which is after the file was deleted: the exported data would stay in the temporary folder.
     */
    private function discard(\ZipArchive $zip): void
    {
        $zip->unchangeAll();
        @$zip->close();
    }

    /**
     * One worksheet row: numbers as numbers, everything else as inline text.
     *
     * @param list<bool|float|int|string> $values
     */
    private function xlsxRow(array $values): string
    {
        $cells = '';
        foreach ($values as $value) {
            if ((is_int($value) || is_float($value)) && is_finite((float) $value)) {
                $cells .= '<c><v>' . $value . '</v></c>';
                continue;
            }
            $text = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
            // XML 1.0 has no place for most control characters; drop them.
            $text = (string) preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text);
            // Excel refuses a cell over 32,767 characters (it reports the file as damaged).
            if (mb_strlen($text, 'UTF-8') > self::XLSX_CELL_MAX) {
                $text = mb_substr($text, 0, self::XLSX_CELL_MAX - mb_strlen(self::XLSX_CUT_MARK, 'UTF-8'), 'UTF-8') . self::XLSX_CUT_MARK;
            }
            $cells .= '<c t="inlineStr"><is><t xml:space="preserve">'
                . htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8')
                . '</t></is></c>';
        }

        return '<row>' . $cells . '</row>';
    }

    /**
     * Writes every row to a spool (memory first, then a temporary file) and
     * collects the header: every column that appears in any row, in the order
     * the columns first appear. Null when there are no rows.
     *
     * @param iterable<array<array-key, mixed>> $batches
     * @return array{0: list<string>, 1: resource}|null
     */
    private function spool(iterable $batches): ?array
    {
        $spool = $this->buffer();
        $headers = [];
        $count = 0;
        foreach ($batches as $batch) {
            foreach ($batch as $row) {
                if (!is_array($row)) {
                    continue;
                }
                foreach (array_keys($row) as $key) {
                    $headers[(string) $key] = true;
                }
                // One row per line: JSON never writes a raw line break.
                fwrite($spool, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
                ++$count;
            }
        }
        if ($count === 0) {
            fclose($spool);

            return null;
        }

        return [array_map('strval', array_keys($headers)), $spool];
    }

    /**
     * Reads the spooled rows back and closes the spool.
     *
     * @param resource $spool
     * @return \Generator<int, array<array-key, mixed>>
     */
    private function spooledRows($spool): \Generator
    {
        rewind($spool);
        while (($frame = fgets($spool)) !== false) {
            $row = json_decode($frame, true, 512, JSON_THROW_ON_ERROR);
            if (is_array($row)) {
                yield $row;
            }
        }
        fclose($spool);
    }

    /**
     * @return resource
     */
    private function buffer()
    {
        $handle = fopen('php://temp/maxmemory:' . self::MEMORY_LIMIT_BYTES, 'r+');
        if ($handle === false) {
            throw new \RuntimeException('Could not open a temporary buffer for the export.');
        }

        return $handle;
    }

    /**
     * @param resource $handle
     */
    private function contents($handle): string
    {
        rewind($handle);
        $contents = stream_get_contents($handle);
        fclose($handle);

        return $contents === false ? '' : $contents;
    }
}
