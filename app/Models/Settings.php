<?php

namespace App\Models;

use App\Support\StorefrontCache;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Settings extends Model
{
    use HasFactory;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'payload',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected $casts = [
        'payload' => 'array',
    ];

    /**
     * Payload of the newest settings row (the one the website uses), from the storefront cache.
     */
    public static function latestPayload(): array
    {
        return StorefrontCache::remember(self::class, 'settings.latest_payload', function (): array {
            $payload = self::query()->latest('id')->value('payload');

            return is_array($payload) ? $payload : [];
        });
    }
}