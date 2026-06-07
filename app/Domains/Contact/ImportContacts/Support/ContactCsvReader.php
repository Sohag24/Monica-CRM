<?php

namespace App\Domains\Contact\ImportContacts\Support;

use Generator;
use RuntimeException;

/**
 * Streaming CSV reader for contact imports.
 *
 * Reads the file row by row (never loading the whole file into memory) and
 * keeps the original header => value mapping for every row so the error CSV
 * can be reconstructed exactly as uploaded.
 */
class ContactCsvReader
{
    /** @var array<int,string>|null */
    private ?array $header = null;

    public function __construct(private readonly string $path)
    {
        if (! is_readable($this->path)) {
            throw new RuntimeException("Import file not readable: {$this->path}");
        }
    }

    /**
     * Original header columns (in file order).
     *
     * @return array<int,string>
     */
    public function header(): array
    {
        if ($this->header === null) {
            $handle = $this->open();
            $first = fgetcsv($handle);
            fclose($handle);
            $this->header = $first === false || $first === null
                ? []
                : array_map(static fn ($h): string => trim((string) $h), $first);
        }

        return $this->header;
    }

    /**
     * Count data rows (excludes the header). Streams the file, so memory stays
     * flat regardless of file size.
     */
    public function countDataRows(): int
    {
        $handle = $this->open();
        $count = 0;
        $line = 0;
        while (($row = fgetcsv($handle)) !== false) {
            $line++;
            if ($line === 1) {
                continue; // header
            }
            if ($this->isBlank($row)) {
                continue;
            }
            $count++;
        }
        fclose($handle);

        return $count;
    }

    /**
     * Read a window of data rows. `$offset` is the 0-based data-row offset and
     * `$limit` the batch size. Returns rows keyed numerically with their
     * 1-based data row number and the original header => value map.
     *
     * @return array<int,array{row_number:int,data:array<string,string>}>
     */
    public function readWindow(int $offset, int $limit): array
    {
        $header = $this->header();
        $handle = $this->open();

        // Skip the header line.
        fgetcsv($handle);

        $rows = [];
        $dataIndex = 0; // 0-based index over non-blank data rows
        while (($row = fgetcsv($handle)) !== false) {
            if ($this->isBlank($row)) {
                continue;
            }
            if ($dataIndex >= $offset && $dataIndex < $offset + $limit) {
                $rows[] = [
                    'row_number' => $dataIndex + 1,
                    'data' => $this->mapRow($header, $row),
                ];
            }
            $dataIndex++;
            if ($dataIndex >= $offset + $limit) {
                break;
            }
        }
        fclose($handle);

        return $rows;
    }

    /**
     * Iterate every data row lazily.
     *
     * @return Generator<int,array{row_number:int,data:array<string,string>}>
     */
    public function rows(): Generator
    {
        $header = $this->header();
        $handle = $this->open();
        fgetcsv($handle);

        $dataIndex = 0;
        while (($row = fgetcsv($handle)) !== false) {
            if ($this->isBlank($row)) {
                continue;
            }
            yield [
                'row_number' => $dataIndex + 1,
                'data' => $this->mapRow($header, $row),
            ];
            $dataIndex++;
        }
        fclose($handle);
    }

    /**
     * @param  array<int,string>  $header
     * @param  array<int,string|null>  $row
     * @return array<string,string>
     */
    private function mapRow(array $header, array $row): array
    {
        $mapped = [];
        foreach ($header as $i => $column) {
            $mapped[$column] = isset($row[$i]) ? trim((string) $row[$i]) : '';
        }

        return $mapped;
    }

    /**
     * @param  array<int,string|null>  $row
     */
    private function isBlank(array $row): bool
    {
        if ($row === [null] || $row === []) {
            return true;
        }

        foreach ($row as $value) {
            if (trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @return resource
     */
    private function open()
    {
        $handle = fopen($this->path, 'r');
        if ($handle === false) {
            throw new RuntimeException("Unable to open import file: {$this->path}");
        }

        return $handle;
    }
}
