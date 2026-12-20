<?php

declare(strict_types=1);

namespace Survos\VoiceStudio\Exception;

final class ModelLicenseException extends ApiException
{
    /** @return list<string> */
    public function repositories(): array
    {
        return array_column($this->details['detail']['models'] ?? [], 'repo_id');
    }
}
