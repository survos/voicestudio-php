<?php

declare(strict_types=1);

namespace Survos\VoiceStudio\Exception;

class ApiException extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly ?int $retryAfter,
        public readonly ?array $details,
        string $operation,
    ) {
        parent::__construct(sprintf('VoiceStudio %s returned HTTP %d.', $operation, $status), $status);
    }
}
