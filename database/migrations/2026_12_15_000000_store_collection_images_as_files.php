<?php

use App\Models\CollectionItem;
use App\Support\DataUriImage;
use App\Support\StorefrontCache;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Collection pictures were saved inside the rows as base64 text, which made the collections
 * response about 170 KB. Each one becomes a file under public/uploads/collections and the row
 * keeps its URL. CollectionController saves new pictures the same way.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('collection_items')) {
            return;
        }

        // Paged by id, so rows that stop matching once updated do not shift the pages
        DB::table('collection_items')
            ->where('image', 'like', 'data:%')
            ->select(['id', 'image'])
            ->lazyById(10)
            ->each(function (object $item): void {
                $url = DataUriImage::store($item->image, 'uploads/collections');

                if ($url !== $item->image) {
                    DB::table('collection_items')->where('id', $item->id)->update(['image' => $url]);
                }
            });

        StorefrontCache::flush(CollectionItem::class); // the updates above fire no model events
    }

    public function down(): void
    {
        // Nothing to undo: the rows point at the files, which show the same pictures
    }
};
