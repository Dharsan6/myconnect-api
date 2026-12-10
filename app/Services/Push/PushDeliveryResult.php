<?php

namespace App\Services\Push;

final readonly class PushDeliveryResult
{
    /**
     * @param  list<string>  $succeededTokens
     */
    public function __construct(
        public int $deliveredCount = 0,
        public int $deletedUnregisteredCount = 0,
        public int $transientFailureCount = 0,
        public bool $simulated = false,
        public bool $skipped = false,
        public array $succeededTokens = [],
    ) {}
}
