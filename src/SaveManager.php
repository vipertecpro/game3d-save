<?php

namespace Vipertecpro\Game3dSave;

use Closure;
use InvalidArgumentException;
use JsonException;
use LogicException;

/**
 * Save slots, each a JSON envelope `{schema, savedAt, checksum, data}`.
 *
 * - Writing keeps the slot before it as `<slot>.bak`, so a damaged slot
 *   (cut short, edited, half-synced) loads the copy before it instead:
 *   `Recovered`. With both damaged it is `Corrupt`, kept as
 *   `<slot>.corrupt` for a look, and nothing loads.
 * - `schema($version, $slot)` is a slot's data version now (1 at first);
 *   `migrate($from, $up, $slot)` turns its data at `$from` into `$from + 1`,
 *   and loading runs every step it needs. Each slot has its own (`main` by
 *   default): the game's migrations never touch the economy's slot. A slot
 *   from a newer game version is read (`Newer`) but never written, nor its
 *   backup. The checksum covers the schema too.
 * - Slot names are plain: letters, digits, `-` and `_`, up to 64.
 * - `autosave($slot, $state)` names what to save; `touch($slot)` saves it,
 *   at most once every `$minSeconds` (the rest wait for the next touch or
 *   `flush()`), and a scene's `checkpoint()` touches it from the engine.
 *
 * The checksum finds damage; it is not a lock against players editing
 * their own saves.
 */
final class SaveManager
{
    /** @var array<string, int> by slot */
    private array $schemas = [];

    /** @var array<string, array<int, Closure(array<string, mixed>): array<string, mixed>>> by slot, then from */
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
        return new Slot($this, self::named($name));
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

    /** A slot's data version now (1 at first); saves at an older one are migrated as they load. */
    public function schema(int $version, string $slot = 'main'): self
    {
        $this->schemas[self::named($slot)] = max(1, $version);

        return $this;
    }

    /** @param  Closure(array<string, mixed>): array<string, mixed>  $up  a slot's data at `$from` to data at `$from + 1` */
    public function migrate(int $from, Closure $up, string $slot = 'main'): self
    {
        $this->migrations[self::named($slot)][$from] = $up;

        return $this;
    }

    private function schemaOf(string $slot): int
    {
        return $this->schemas[$slot] ?? 1;
    }

    /** @param  Closure(): array<string, mixed>  $state  what the slot holds, asked for as it is saved */
    public function autosave(string $slot, Closure $state, float $minSeconds = 2.0): self
    {
        $slot = self::named($slot);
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
        // A clock set back (now before the last save) saves rather than waiting for it to catch up.
        if ($auto['last'] !== null && $now >= $auto['last'] && $now - $auto['last'] < $auto['minSeconds']) {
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
        $slot = self::named($slot);
        $main = $this->read($slot);
        if ($main !== null) {
            return $this->upgrade($slot, $main, SaveStatus::Ok);
        }
        $backup = $this->read($slot.'.bak');
        if (! $this->store->exists($slot)) {
            return $backup !== null ? $this->upgrade($slot, $backup, SaveStatus::Recovered) : new SaveResult(SaveStatus::Missing);
        }
        if ($backup !== null) {
            return $this->upgrade($slot, $backup, SaveStatus::Recovered);
        }
        $this->store->rename($slot, $slot.'.corrupt');

        return new SaveResult(SaveStatus::Corrupt);
    }

    /** @param  array<string, mixed>  $data */
    public function write(string $slot, array $data): SaveResult
    {
        $slot = self::named($slot);
        $schema = $this->schemaOf($slot);
        $existing = $this->read($slot);
        // A newer game's save, the slot or the backup a damaged slot would fall back on, is never written over.
        foreach ([$existing, $existing === null ? $this->read($slot.'.bak') : null] as $newer) {
            if ($newer !== null && $newer['schema'] > $schema) {
                return new SaveResult(SaveStatus::Newer, $newer['data'], $newer['schema'], $newer['savedAt']);
            }
        }
        $savedAt = (int) floor(($this->clock)());
        $bytes = json_encode([
            'schema' => $schema,
            'savedAt' => $savedAt,
            'checksum' => self::checksum($schema, $data),
            'data' => $data,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        // The slot before this write is kept: a write cut short (or damaged
        // later) still leaves it to load.
        if ($existing !== null) {
            $this->store->rename($slot, $slot.'.bak');
        }
        $this->store->write($slot, $bytes);

        return new SaveResult(SaveStatus::Ok, $data, $schema, $savedAt);
    }

    public function delete(string $slot): void
    {
        $slot = self::named($slot);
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
            || ! is_string($envelope['checksum'] ?? null) || ! hash_equals(self::checksum($envelope['schema'], $envelope['data']), $envelope['checksum'])) {
            return null;
        }

        return ['schema' => $envelope['schema'], 'savedAt' => is_int($envelope['savedAt'] ?? null) ? $envelope['savedAt'] : null, 'data' => $envelope['data']];
    }

    /** @param  array{schema: int, savedAt: ?int, data: array<string, mixed>}  $envelope */
    private function upgrade(string $slot, array $envelope, SaveStatus $status): SaveResult
    {
        $schema = $this->schemaOf($slot);
        if ($envelope['schema'] > $schema) {
            return new SaveResult(SaveStatus::Newer, $envelope['data'], $envelope['schema'], $envelope['savedAt']);
        }
        $data = $envelope['data'];
        for ($at = $envelope['schema']; $at < $schema; $at++) {
            if (! isset($this->migrations[$slot][$at])) {
                throw new LogicException("game3d-save: no migration of '{$slot}' from schema {$at} to ".($at + 1));
            }
            $data = ($this->migrations[$slot][$at])($data);
        }

        return new SaveResult($status, $data, $schema, $envelope['savedAt']);
    }

    /** @param  array<string, mixed>  $data */
    private static function checksum(int $schema, array $data): string
    {
        return hash('sha256', $schema.':'.json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** A slot's name, refused unless plain (no dots, slashes or spaces: never a backup's or a path). */
    private static function named(string $slot): string
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/', $slot) !== 1) {
            throw new InvalidArgumentException("game3d-save: a slot's name is letters, digits, - and _ (up to 64); '{$slot}' is not");
        }

        return $slot;
    }
}
