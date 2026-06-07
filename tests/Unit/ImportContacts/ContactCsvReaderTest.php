<?php

namespace Tests\Unit\ImportContacts;

use App\Domains\Contact\ImportContacts\Support\ContactCsvReader;
use PHPUnit\Framework\TestCase;

class ContactCsvReaderTest extends TestCase
{
    private function tempCsv(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'csv');
        file_put_contents($path, $content);

        return $path;
    }

    public function test_counts_data_rows_excluding_header_and_blanks(): void
    {
        $path = $this->tempCsv("name,email\nJohn,j@x.com\n\nJane,jane@x.com\n");
        $reader = new ContactCsvReader($path);

        $this->assertSame(2, $reader->countDataRows());
        @unlink($path);
    }

    public function test_reads_window_with_row_numbers_and_header_map(): void
    {
        $path = $this->tempCsv("name,email\nA,a@x.com\nB,b@x.com\nC,c@x.com\n");
        $reader = new ContactCsvReader($path);

        $window = $reader->readWindow(1, 2);

        $this->assertCount(2, $window);
        $this->assertSame(2, $window[0]['row_number']);
        $this->assertSame('B', $window[0]['data']['name']);
        $this->assertSame('c@x.com', $window[1]['data']['email']);
        @unlink($path);
    }

    public function test_header_preserves_original_columns(): void
    {
        $path = $this->tempCsv("name,email,phone\nA,a@x.com,5\n");
        $reader = new ContactCsvReader($path);

        $this->assertSame(['name', 'email', 'phone'], $reader->header());
        @unlink($path);
    }
}
