<?php

declare(strict_types=1);

namespace Survos\VoiceStudio\Model;

final readonly class SpeechRequest
{
    /** @param list<float>|null $emotion */
    public function __construct(
        public string $text,
        public ?string $profileId = null,
        public ?string $engine = null,
        public ?string $language = null,
        public ?int $seed = null,
        public ?float $speed = null,
        public ?array $emotion = null,
        public ?string $instructions = null,
        public ?string $emotionText = null,
        public ?float $emotionStrength = null,
        public ?int $steps = null,
        public ?string $presetVoice = null,
        public ?string $referenceText = null,
    ) {
        if ('' === trim($text)) {
            throw new \InvalidArgumentException('Speech text cannot be empty.');
        }
    }

    public function fields(): array
    {
        return array_filter([
            'text' => $this->text,
            'profile_id' => $this->profileId,
            'engine' => $this->engine,
            'language' => $this->language,
            'seed' => $this->seed,
            'speed' => $this->speed,
            'emo_vector' => null === $this->emotion ? null : json_encode($this->emotion, JSON_THROW_ON_ERROR),
            'instruct' => $this->instructions,
            'emo_text' => $this->emotionText,
            'emo_alpha' => $this->emotionStrength,
            'num_step' => $this->steps,
            'preset_voice' => $this->presetVoice,
            'ref_text' => $this->referenceText,
        ], static fn ($value) => null !== $value);
    }
}
