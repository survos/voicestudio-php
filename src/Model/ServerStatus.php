<?php

declare(strict_types=1);

namespace Survos\VoiceStudio\Model;

final readonly class ServerStatus
{
    public function __construct(
        public string $status,
        public ?string $version = null,
        public ?string $device = null,
        public ?string $engine = null,
        public ?string $model = null,
        public ?bool $available = null,
        public ?string $licenseState = null,
        public ?string $error = null,
    ) {
    }
}
