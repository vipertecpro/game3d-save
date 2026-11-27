<?php

namespace Vipertecpro\Game3dSave;

/** One save slot: `main`, `slot-2`, `settings` ... */
final class Slot
{
    public function __construct(private readonly SaveManager $manager, public readonly string $name) {}

    public function exists(): bool
    {
        return $this->manager->exists($this->name);
    }

    public function load(): SaveResult
    {
        return $this->manager->load($this->name);
    }

    /** @param  array<string, mixed>  $data */
    public function write(array $data): SaveResult
    {
        return $this->manager->write($this->name, $data);
    }

    public function delete(): void
    {
        $this->manager->delete($this->name);
    }

    /** When it was last written (Unix seconds), or null. */
    public function savedAt(): ?int
    {
        return $this->manager->load($this->name)->savedAt;
    }
}
