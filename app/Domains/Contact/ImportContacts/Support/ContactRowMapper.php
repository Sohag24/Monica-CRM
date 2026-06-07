<?php

namespace App\Domains\Contact\ImportContacts\Support;

/**
 * Maps and validates a single CSV row into normalized contact fields.
 *
 * Validation failures throw {@see RowValidationException} with a human-readable
 * message that is recorded against the row (error isolation), e.g.
 * "Invalid email: 'not-an-email'" or "Missing required field: name".
 */
class ContactRowMapper
{
    /**
     * @param  array<string,string>  $row  original header => value map
     * @return array{first_name:?string,last_name:?string,email:?string,phone:?string}
     *
     * @throws RowValidationException
     */
    public function map(array $row): array
    {
        $lookup = $this->normalizeKeys($row);

        $firstName = $this->first($lookup, ['first_name', 'firstname', 'given_name']);
        $lastName = $this->first($lookup, ['last_name', 'lastname', 'surname', 'family_name']);
        $fullName = $this->first($lookup, ['name', 'full_name', 'display_name']);

        // Split a single "name" column into first/last when discrete columns
        // are not provided.
        if ($firstName === null && $fullName !== null) {
            $parts = preg_split('/\s+/', $fullName, 2) ?: [];
            $firstName = $parts[0] ?? null;
            $lastName = $lastName ?? ($parts[1] ?? null);
        }

        if ($firstName === null || $firstName === '') {
            throw new RowValidationException('Missing required field: name');
        }

        $email = $this->first($lookup, ['email', 'email_address', 'e-mail']);
        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new RowValidationException("Invalid email: '{$email}'");
        }

        $phone = $this->first($lookup, ['phone', 'phone_number', 'mobile', 'tel']);
        if ($phone !== null && preg_match('/^[0-9+()\-.\s]{3,}$/', $phone) !== 1) {
            throw new RowValidationException("Invalid phone: '{$phone}'");
        }

        return [
            'first_name' => $firstName,
            'last_name' => $lastName !== '' ? $lastName : null,
            'email' => $email,
            'phone' => $phone,
        ];
    }

    /**
     * @param  array<string,string>  $row
     * @return array<string,string>
     */
    private function normalizeKeys(array $row): array
    {
        $out = [];
        foreach ($row as $key => $value) {
            $out[strtolower(trim((string) $key))] = trim((string) $value);
        }

        return $out;
    }

    /**
     * @param  array<string,string>  $lookup
     * @param  array<int,string>  $keys
     */
    private function first(array $lookup, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (isset($lookup[$key]) && $lookup[$key] !== '') {
                return $lookup[$key];
            }
        }

        return null;
    }
}
