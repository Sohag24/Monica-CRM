<?php

namespace Tests\Unit\ImportContacts;

use App\Domains\Contact\ImportContacts\Support\ContactRowMapper;
use App\Domains\Contact\ImportContacts\Support\RowValidationException;
use PHPUnit\Framework\TestCase;

class ContactRowMapperTest extends TestCase
{
    private ContactRowMapper $mapper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mapper = new ContactRowMapper;
    }

    public function test_maps_discrete_name_columns(): void
    {
        $result = $this->mapper->map([
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john@example.com',
            'phone' => '+1 555-1234',
        ]);

        $this->assertSame('John', $result['first_name']);
        $this->assertSame('Doe', $result['last_name']);
        $this->assertSame('john@example.com', $result['email']);
    }

    public function test_splits_single_name_column(): void
    {
        $result = $this->mapper->map(['name' => 'Jane Roe']);

        $this->assertSame('Jane', $result['first_name']);
        $this->assertSame('Roe', $result['last_name']);
    }

    public function test_missing_name_throws(): void
    {
        $this->expectException(RowValidationException::class);
        $this->expectExceptionMessage('Missing required field: name');

        $this->mapper->map(['email' => 'a@b.com']);
    }

    public function test_invalid_email_throws_with_value(): void
    {
        $this->expectException(RowValidationException::class);
        $this->expectExceptionMessage("Invalid email: 'not-an-email'");

        $this->mapper->map(['name' => 'John', 'email' => 'not-an-email']);
    }

    public function test_invalid_phone_throws(): void
    {
        $this->expectException(RowValidationException::class);

        $this->mapper->map(['name' => 'John', 'phone' => 'abc']);
    }

    public function test_header_lookup_is_case_insensitive(): void
    {
        $result = $this->mapper->map(['First_Name' => 'John', 'EMAIL' => 'john@example.com']);

        $this->assertSame('John', $result['first_name']);
        $this->assertSame('john@example.com', $result['email']);
    }
}
