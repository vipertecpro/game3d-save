<?php

namespace Vipertecpro\Game3dSave;

/** Where slots live: named blobs of bytes, each written whole or not at all. */
interface SaveStore
{
    public function read(string $name): ?string;

    /** Write `$bytes` under `$name` so a crash mid-write leaves the old bytes or the new, never half. */
    public function write(string $name, string $bytes): void;

    public function rename(string $from, string $to): void;

    public function delete(string $name): void;

    public function exists(string $name): bool;

    /** @return list<string> */
    public function names(): array;
}
