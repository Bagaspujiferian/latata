<?php

namespace App\Data;

use Carbon\CarbonImmutable;

final readonly class BackupArtifactResult
{
    public function __construct(
        public string $path,
        public string $disk,
        public int $sizeBytes,
        public string $plaintextSha256,
        public string $ciphertextSha256,
        public int $prunedCount,
        public CarbonImmutable $createdAt,
    ) {}
}
