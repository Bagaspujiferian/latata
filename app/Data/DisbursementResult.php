<?php

namespace App\Data;

final readonly class DisbursementResult
{
    /**
     * @param  array<string, mixed>  $rawResponse
     */
    public function __construct(
        public string $driver,
        public string $referenceNo,
        public string $status,
        public ?string $failureReason = null,
        public array $rawResponse = [],
    ) {}
}
