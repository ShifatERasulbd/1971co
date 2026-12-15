<?php

namespace App\Services;

use App\Models\CartEvent;
use App\Support\StorefrontCache;
use Illuminate\Support\Facades\DB;

class CartAnalyticsService
{
    /**
     * Log a cart addition event.
     *
     * @param int|string $productId
     * @param int|null $userId
     * @param string|null $sessionId
     * @return bool
     */
    public function logEvent($productId, $userId = null, $sessionId = null)
    {
        $logged = DB::table('cart_events')->insert([
            'product_id' => $productId,
            'user_id' => $userId,
            'session_id' => $sessionId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        StorefrontCache::flush(CartEvent::class); // a query insert fires no model events

        return $logged;
    }

    /**
     * Get the total cart event count for a specific product.
     *
     * @param int|string $productId
     * @return int
     */
    public function getCountForProduct($productId)
    {
        $count = fn () => DB::table('cart_events')
            ->where('product_id', $productId)
            ->count();

        // Only ids are cached, so made-up values can't fill the cache
        return ctype_digit((string) $productId)
            ? StorefrontCache::remember(CartEvent::class, 'cart_events.count.' . $productId, $count)
            : $count();
    }
}