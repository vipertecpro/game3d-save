<?php

namespace Vipertecpro\Game3dSave;

use RuntimeException;

/**
 * Slots as files in one folder of the app's own storage (on the phone, the
 * app's private files): written to a temporary file and renamed into place,
 * which the file system does in one step.
 */
final class FileStore implements SaveStore
{
    public function __construct(private readonly string $directory) {}

    public function read(string $name): ?string
    {
        $path = $this->path($name);

        return is_file($path) ? (string) file_get_contents($path) : null;
    }

    public function write(string $name, string $bytes): void
    {
        if (! is_dir($this->directory) && ! mkdir($this->directory, 0700, true) && ! is_dir($this->directory)) {
            throw new RuntimeException("game3d-save: cannot make {$this->directory}");
        }
        $temporary = $this->path($name).'.tmp';
        if (file_put_contents($temporary, $bytes, LOCK_EX) !== strlen($bytes) || ! rename($temporary, $this->path($name))) {
            if (is_file($temporary)) {
                unlink($temporary);
            }
            throw new RuntimeException("game3d-save: could not write '{$name}'");
        }
    }

    public function rename(string $from, string $to): void
    {
        if (is_file($this->path($from))) {
            rename($this->path($from), $this->path($to));
        }
    }

    public function delete(string $name): void
    {
        if (is_file($this->path($name))) {
            unlink($this->path($name));
        }
    }

    public function exists(string $name): bool
    {
        return is_file($this->path($name));
    }

    public function names(): array
    {
        $names = [];
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            $names[] = basename($file);
        }
        sort($names);

        return $names;
    }

    private function path(string $name): string
    {
        // Slot names are the game's own; nothing outside the folder is reachable.
        return $this->directory.'/'.str_replace(['/', '\\', "\0"], '_', $name);
    }
}
