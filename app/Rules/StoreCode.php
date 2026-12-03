<?php

namespace App\Rules;

use App\Services\Releases\StoreCodes;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A well formed ISRC, ISWC or UPC.
 */
class StoreCode implements ValidationRule
{
    protected const EXAMPLES = [
        StoreCodes::ISRC => 'like USS1Z2600001',
        StoreCodes::ISWC => 'like T-034.524.680-1',
        StoreCodes::UPC => 'of 12 or 13 digits',
    ];

    public function __construct(
        protected string $kind,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! StoreCodes::valid($this->kind, $value)) {
            $fail(sprintf('The :attribute must be a valid %s, %s.', strtoupper($this->kind), self::EXAMPLES[$this->kind]));
        }
    }
}
