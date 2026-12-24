<?php

declare(strict_types=1);

namespace Easybdit\LaravelMikrotik\Resources;

use Easybdit\LaravelMikrotik\Contracts\Transport;
use Easybdit\LaravelMikrotik\Exceptions\InvalidMenuPathException;
use Easybdit\LaravelMikrotik\Exceptions\InvalidQueryException;
use Easybdit\LaravelMikrotik\Exceptions\InvalidResourceException;
use Easybdit\LaravelMikrotik\Exceptions\UnsafeOperationException;
use Easybdit\LaravelMikrotik\Support\AttributeValidator;
use Easybdit\LaravelMikrotik\Support\SecretRedactor;
use Illuminate\Support\Collection;

/**
 * Read/write access to one RouterOS list menu (e.g. /ppp/profile,
 * /ip/hotspot/user), returning plain arrays exactly as RouterOS names
 * the fields. Works on both transports.
 *
 * Credential fields (password, secret, ...) are removed from every row
 * unless ->withSecrets() is used, and cannot be used as filters
 * without it. Attribute names and values are checked before anything
 * is sent.
 */
final class RecordMenu
{
    private const IDENTIFIER_PATTERN = '/^[A-Za-z0-9_\-.*@:]+$/';

    private bool $revealSecrets = false;

    /**
     * @param list<string> $required Fields add() insists on.
     */
    public function __construct(
        private readonly Transport $transport,
        private readonly string $path,
        private readonly string $label,
        private readonly array $required = [],
        private readonly bool $toggle = true,
        private readonly bool $writable = true,
    ) {
    }

    public function path(): string
    {
        return $this->path;
    }

    public function withSecrets(): self
    {
        $clone = clone $this;
        $clone->revealSecrets = true;

        return $clone;
    }

    /**
     * @param array<string, scalar> $filter Equality filters, e.g. ['name' => 'alice'].
     * @return Collection<int, array<string, mixed>>
     */
    public function list(array $filter = []): Collection
    {
        $raw = $this->transport->get($this->path, $this->wireFilter($filter));

        return collect($this->asRows($raw))->map(fn (array $row) => $this->redact($row))->values();
    }

    /** @param array<string, scalar> $filter */
    public function first(array $filter): ?array
    {
        return $this->list($filter)->first();
    }

    /** @param array<string, scalar> $filter */
    public function exists(array $filter): bool
    {
        return $this->first($filter) !== null;
    }

    /** @throws \Easybdit\LaravelMikrotik\Exceptions\RouterOsException when not found */
    public function find(string $id): array
    {
        $raw = $this->transport->get($this->path . '/' . self::id($id));

        return $this->redact($this->asRow($raw));
    }

    /** @param array<string, scalar> $attributes */
    public function add(array $attributes): array
    {
        $this->assertWritable('add');

        foreach ($this->required as $field) {
            if (!array_key_exists($field, $attributes) || $attributes[$field] === '' || $attributes[$field] === null) {
                throw InvalidResourceException::missingRequiredField($this->label, $field);
            }
        }

        return $this->redact($this->asRow($this->transport->put($this->path, $this->wire($attributes))));
    }

    /** @param array<string, scalar> $attributes */
    public function update(string $id, array $attributes): array
    {
        $this->assertWritable('update');

        return $this->redact($this->asRow($this->transport->patch($this->path . '/' . self::id($id), $this->wire($attributes))));
    }

    public function remove(string $id): void
    {
        $this->assertWritable('remove');
        $this->transport->delete($this->path . '/' . self::id($id));
    }

    public function enable(string $id): array
    {
        $this->assertToggle();

        return $this->update($id, ['disabled' => false]);
    }

    public function disable(string $id): array
    {
        $this->assertToggle();

        return $this->update($id, ['disabled' => true]);
    }

    /**
     * Updates the first row matching $match, or adds one (with $match
     * merged in) when none matches. Idempotent: run it again and
     * nothing changes.
     *
     * @param array<string, scalar> $match e.g. ['name' => 'alice']
     * @param array<string, scalar> $attributes
     * @return array{record: array<string, mixed>, created: bool}
     */
    public function upsert(array $match, array $attributes): array
    {
        if ($match === []) {
            throw InvalidResourceException::missingRequiredField($this->label, 'match');
        }

        $existing = $this->first($match);

        if ($existing === null) {
            return ['record' => $this->add($match + $attributes), 'created' => true];
        }

        return ['record' => $this->update((string) $existing['.id'], $attributes), 'created' => false];
    }

    /**
     * Removes every row matching $filter (an empty filter is refused).
     *
     * @param array<string, scalar> $filter
     * @return int Rows removed.
     */
    public function removeWhere(array $filter): int
    {
        if ($filter === []) {
            throw UnsafeOperationException::emptyFilter($this->label);
        }

        $count = 0;
        foreach ($this->list($filter) as $row) {
            if (isset($row['.id'])) {
                $this->remove((string) $row['.id']);
                $count++;
            }
        }

        return $count;
    }

    // ---------------------------------------------------------------

    private function assertWritable(string $action): void
    {
        if (!$this->writable) {
            throw InvalidResourceException::invalidAttribute($this->label, "{$this->path} is read-only, {$action} is not available.");
        }
    }

    private function assertToggle(): void
    {
        if (!$this->toggle) {
            throw InvalidResourceException::invalidAttribute($this->label, "{$this->path} has no enable/disable.");
        }
    }

    /**
     * @param array<string, scalar> $filter
     * @return array<string, scalar>
     */
    private function wireFilter(array $filter): array
    {
        AttributeValidator::assertSafe($filter, $this->label);

        foreach (array_keys($filter) as $field) {
            if (!$this->revealSecrets && SecretRedactor::isSensitive((string) $field)) {
                throw InvalidQueryException::sensitiveField((string) $field);
            }
        }

        return $this->bools($filter);
    }

    /**
     * @param array<string, scalar> $attributes
     * @return array<string, scalar>
     */
    private function wire(array $attributes): array
    {
        AttributeValidator::assertSafe($attributes, $this->label);

        return $this->bools($attributes);
    }

    private function bools(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_bool($value)) {
                $values[$key] = $value ? 'true' : 'false';
            }
        }

        return $values;
    }

    private function redact(array $row): array
    {
        return $this->revealSecrets ? $row : SecretRedactor::redact($row);
    }

    /** @return list<array<string, mixed>> */
    private function asRows(array $raw): array
    {
        if (array_is_list($raw)) {
            return array_values(array_filter($raw, 'is_array'));
        }

        return $raw === [] ? [] : [$raw];
    }

    private function asRow(array $raw): array
    {
        if (array_is_list($raw)) {
            return is_array($raw[0] ?? null) ? $raw[0] : [];
        }

        return $raw;
    }

    private static function id(string $id): string
    {
        if ($id === '' || str_contains($id, '..') || preg_match(self::IDENTIFIER_PATTERN, $id) !== 1) {
            throw InvalidMenuPathException::invalidIdentifier($id);
        }

        return $id;
    }
}
