<?php

namespace App\Services\Releases;

/**
 * One thing stores need from a release or one of its tracks, and whether
 * the release has it.
 */
final readonly class StoreCheck
{
    /**
     * @param  string  $tab  The release form step where it's filled in
     */
    public function __construct(
        public string $key,
        public string $label,
        public bool $passed,
        public string $tab,
        public string $hint = '',
        public ?int $trackId = null,
        public ?string $trackTitle = null,
    ) {}

    /**
     * @return array{key: string, label: string, passed: bool, tab: string, hint: string, trackId: int|null, trackTitle: string|null}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'passed' => $this->passed,
            'tab' => $this->tab,
            'hint' => $this->hint,
            'trackId' => $this->trackId,
            'trackTitle' => $this->trackTitle,
        ];
    }
}
