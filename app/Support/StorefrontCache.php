<?php

namespace App\Support;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Cache for everything the storefront reads: products, categories, page sections, settings...
 *
 * Visitors are served from the cache (Redis when CACHE_STORE=redis). MySQL is read only when an
 * entry is missing or a model it was built from has changed, and then by one request: the others
 * wait for its result instead of all querying MySQL at once.
 *
 * Saving or deleting a watched model (see AppServiceProvider) marks it as changed once the database
 * transaction commits, so every entry built from it is rebuilt on its next read. Writes that skip
 * model events (query builder update()/delete()/insert(), raw SQL) must call flush() themselves.
 */
final class StorefrontCache
{
    private const PREFIX = 'storefront:';

    /** @var array<class-string<Model>, true> */
    private static array $watched = [];

    /**
     * Flushes the cache of each model whenever one of its records is created, changed or deleted.
     *
     * @param  array<int, class-string<Model>>  $models
     */
    public static function watch(array $models): void
    {
        foreach ($models as $model) {
            $model::saved(static function (Model $record): void {
                if ($record->wasRecentlyCreated || $record->wasChanged()) {
                    self::flush($record::class);
                }
            });
            $model::deleted(static fn (Model $record) => self::flush($record::class));

            self::$watched[$model] = true;
        }
    }

    /**
     * The cached result of $callback, rebuilt when one of $models changed since it was stored.
     * Results are kept as plain JSON data (what the API sends anyway): the cache stores no PHP objects.
     *
     * @param  class-string<Model>|array<int, class-string<Model>>  $models  the models $callback reads
     */
    public static function remember(string|array $models, string $key, Closure $callback): mixed
    {
        $models = (array) $models;

        foreach ($models as $model) {
            if (! isset(self::$watched[$model])) {
                throw new LogicException("{$model} is not watched by StorefrontCache, so its changes would never reach the cache.");
            }
        }

        $key = self::PREFIX.$key;
        [$entry, $version] = self::read($key, $models);

        if (self::isCurrent($entry, $version)) {
            return $entry['data'];
        }

        try {
            return self::cache()->lock($key.':lock', 30)->block(10, static function () use ($key, $models, $callback) {
                // Read the version before querying: a change made during the query leaves this entry stale
                [$entry, $version] = self::read($key, $models);

                if (self::isCurrent($entry, $version)) {
                    return $entry['data']; // rebuilt by the request we waited for
                }

                $data = self::plain($callback());
                self::cache()->put($key, ['version' => $version, 'data' => $data], self::ttl());

                return $data;
            });
        } catch (LockTimeoutException) {
            return self::plain($callback()); // the rebuild is taking too long: answer from MySQL this once
        }
    }

    /**
     * Marks the models as changed once the current database transaction commits (at once outside one).
     *
     * @param  class-string<Model>  ...$models
     */
    public static function flush(string ...$models): void
    {
        DB::afterCommit(static function () use ($models): void {
            foreach ($models as $model) {
                self::renewVersion(self::versionKey($model));
            }
        });
    }

    /**
     * The stored entry and the current version of the models, in one cache round trip.
     *
     * @return array{0: mixed, 1: string}
     */
    private static function read(string $key, array $models): array
    {
        $versionKeys = array_map(self::versionKey(...), $models);
        $values = self::cache()->many([$key, ...$versionKeys]);

        $versions = array_map(
            static fn (string $versionKey) => $values[$versionKey] ?? self::renewVersion($versionKey),
            $versionKeys,
        );

        return [$values[$key] ?? null, implode('|', $versions)];
    }

    private static function isCurrent(mixed $entry, string $version): bool
    {
        return is_array($entry) && ($entry['version'] ?? null) === $version && array_key_exists('data', $entry);
    }

    private static function versionKey(string $model): string
    {
        return self::PREFIX.'version:'.$model;
    }

    // A missing version is replaced too: entries stored before it was lost can't be trusted
    private static function renewVersion(string $versionKey): string
    {
        $version = Str::random(16);
        self::cache()->forever($versionKey, $version);

        return $version;
    }

    private static function plain(mixed $data): mixed
    {
        return json_decode(json_encode($data, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
    }

    // Changes made in Laravel refresh entries at once; this limit only matters for edits made straight in MySQL
    private static function ttl(): ?int
    {
        $seconds = (int) config('cache.storefront_ttl');

        return $seconds > 0 ? $seconds : null;
    }

    private static function cache(): Repository
    {
        return Cache::store();
    }
}
