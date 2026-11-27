<?php

namespace Vipertecpro\Game3dSave;

use Closure;
use JsonException;
use LogicException;

/**
 * Save slots, each a JSON envelope `{schema, savedAt, checksum, data}`.
 *
 * - Writing keeps the slot before it as `<slot>.bak`, so a damaged slot
 *   (cut short, edited, half-synced) loads the copy before it instead:
 *   `Recovered`. With both damaged it is `Corrupt`, kept as
 *   `<slot>.corrupt` for a look, and nothing loads.
 * - `schema()` is the game's data version now; `migrate($from, $up)` turns
 *   data at `$from` into `$from + 1`, and loading runs every step it needs.
 *   A slot from a newer game version is read (`Newer`) but never written.
 * - `autosave($slot, $state)` names what to save; `touch($slot)` saves it,
 *   at most once every `$minSeconds` (the rest wait for the next touch or
 *   `flush()`), and a scene's `checkpoint()` touches it from the engine.
 *
 * The checksum finds damage; it is not a lock against players editing
 * their own saves.
 */
final class SaveManager
{
    private int $schema = 1;

    /** @var array<int, Closure(array<string, mixed>): array<string, mixed>> */
    private array $migrations = [];

    /** @var array<string, array{state: Closure(): array<string, mixed>, minSeconds: float, last: ?float, pending: bool}> */
    private array $autosaves = [];

    private Closure $clock;

    public function __construct(private readonly SaveStore $store, ?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): float => microtime(true);
    }

    public function slot(string $name = 'main'): Slot
    {
        return new Slot($this, $name);
    }

    /** @return list<string> the slots written */
    public function slots(): array
    {
        $slots = [];
        foreach ($this->store->names() as $file) {
            if (! str_contains($file, '.')) {
                $slots[] = $file;
            }
        }

        return $slots;
    }

    /** The game's data version now (1 at first); slots at an older one are migrated as they load. */
    public function schema(int $version): self
    {
        $this->schema = max(1, $version);

        return $this;
    }

    /** @param  Closure(array<string, mixed>): array<string, mixed>  $up  data at `$from` to data at `$from + 1` */
    public function migrate(int $from, Closure $up): self
    {
        $this->migrations[$from] = $up;

        return $this;
    }

    /** @param  Closure(): array<string, mixed>  $state  what the slot holds, asked for as it is saved */
    public function autosave(string $slot, Closure $state, float $minSeconds = 2.0): self
    {
        $this->autosaves[$slot] = ['state' => $state, 'minSeconds' => max(0.0, $minSeconds), 'last' => null, 'pending' => false];

        return $this;
    }

    /** Save an autosave slot now, unless it saved under `$minSeconds` ago: then on the next touch or flush. */
    public function touch(string $slot): void
    {
        if (! isset($this->autosaves[$slot])) {
            throw new LogicException("game3d-save: no autosave for the slot '{$slot}'");
        }
        $auto = &$this->autosaves[$slot];
        $now = ($this->clock)();
        if ($auto['last'] !== null && $now - $auto['last'] < $auto['minSeconds']) {
            $auto['pending'] = true;

            return;
        }
        $this->saveAuto($slot);
    }

    /** Write every autosave still waiting (the app going to the background, a scene ending). */
    public function flush(): void
    {
        foreach ($this->autosaves as $slot => $auto) {
            if ($auto['pending']) {
                $this->saveAuto($slot);
            }
        }
    }

    /** A scene's `checkpoint`: its data saved as it is, or the slot's autosave touched. */
    public function checkpoint(string $slot, ?array $data = null): void
    {
        if ($data !== null && $data !== []) {
            $this->write($slot, $data);

            return;
        }
        if (isset($this->autosaves[$slot])) {
            $this->touch($slot);
        }
    }

    public function exists(string $slot): bool
    {
        return $this->store->exists($slot);
    }

    public function load(string $slot): SaveResult
    {
        $main = $this->read($slot);
        if ($main !== null) {
            return $this->upgrade($main, SaveStatus::Ok);
        }
        $backup = $this->read($slot.'.bak');
        if (! $this->store->exists($slot)) {
            return $backup !== null ? $this->upgrade($backup, SaveStatus::Recovered) : new SaveResult(SaveStatus::Missing);
        }
        if ($backup !== null) {
            return $this->upgrade($backup, SaveStatus::Recovered);
        }
        $this->store->rename($slot, $slot.'.corrupt');

        return new SaveResult(SaveStatus::Corrupt);
    }

    /** @param  array<string, mixed>  $data */
    public function write(string $slot, array $data): SaveResult
    {
        $existing = $this->read($slot);
        if ($existing !== null && $existing['schema'] > $this->schema) {
            return new SaveResult(SaveStatus::Newer, $existing['data'], $existing['schema'], $existing['savedAt']);
        }
        $savedAt = (int) floor(($this->clock)());
        $bytes = json_encode([
            'schema' => $this->schema,
            'savedAt' => $savedAt,
            'checksum' => self::checksum($data),
            'data' => $data,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        // The slot before this write is kept: a write cut short (or damaged
        // later) still leaves it to load.
        if ($existing !== null) {
            $this->store->rename($slot, $slot.'.bak');
        }
        $this->store->write($slot, $bytes);

        return new SaveResult(SaveStatus::Ok, $data, $this->schema, $savedAt);
    }

    public function delete(string $slot): void
    {
        foreach (['', '.bak', '.corrupt'] as $suffix) {
            $this->store->delete($slot.$suffix);
        }
        unset($this->autosaves[$slot]);
    }

    private function saveAuto(string $slot): void
    {
        $auto = &$this->autosaves[$slot];
        $this->write($slot, ($auto['state'])());
        $auto['last'] = ($this->clock)();
        $auto['pending'] = false;
    }

    /** @return array{schema: int, savedAt: ?int, data: array<string, mixed>}|null  an envelope whose checksum holds, else null */
    private function read(string $name): ?array
    {
        $bytes = $this->store->read($name);
        if ($bytes === null) {
            return null;
        }
        try {
            $envelope = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (! is_array($envelope) || ! is_int($envelope['schema'] ?? null) || ! is_array($envelope['data'] ?? null)
            || ! is_string($envelope['checksum'] ?? null) || ! hash_equals(self::checksum($envelope['data']), $envelope['checksum'])) {
            return null;
        }

        return ['schema' => $envelope['schema'], 'savedAt' => is_int($envelope['savedAt'] ?? null) ? $envelope['savedAt'] : null, 'data' => $envelope['data']];
    }

    /** @param  array{schema: int, savedAt: ?int, data: array<string, mixed>}  $envelope */
    private function upgrade(array $envelope, SaveStatus $status): SaveResult
    {
        if ($envelope['schema'] > $this->schema) {
            return new SaveResult(SaveStatus::Newer, $envelope['data'], $envelope['schema'], $envelope['savedAt']);
        }
        $data = $envelope['data'];
        for ($at = $envelope['schema']; $at < $this->schema; $at++) {
            if (! isset($this->migrations[$at])) {
                throw new LogicException("game3d-save: no migration from schema {$at} to ".($at + 1));
            }
            $data = ($this->migrations[$at])($data);
        }

        return new SaveResult($status, $data, $this->schema, $envelope['savedAt']);
    }

    /** @param  array<string, mixed>  $data */
    private static function checksum(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }
}
