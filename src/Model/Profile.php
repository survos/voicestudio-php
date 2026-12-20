<?php

declare(strict_types=1);

namespace Survos\VoiceStudio\Model;

final readonly class Profile
{
    public function __construct(
        public string $id,
        public string $name,
        public string $kind,
        public bool $locked,
        public array $metadata,
    ) {
    }

    public static function fromArray(array $data): self
    {
        return new self($data['id'], $data['name'], $data['kind'] ?? 'clone', (bool) ($data['is_locked'] ?? false), $data);
    }
}
