<?php

namespace Vipertecpro\Game3dSave;

/** What loading or writing a slot gave: its status, its data and the schema it is at. */
final readonly class SaveResult
{
    /** @param  array<string, mixed>  $data */
    public function __construct(
        public SaveStatus $status,
        public array $data = [],
        public ?int $schema = null,
        public ?int $savedAt = null,
    ) {}

    /** Whether there is game data to use: read, recovered or newer. */
    public function usable(): bool
    {
        return in_array($this->status, [SaveStatus::Ok, SaveStatus::Recovered, SaveStatus::Newer], true);
    }
}
