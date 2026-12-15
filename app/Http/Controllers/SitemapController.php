<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Support\StorefrontCache;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Schema;

class SitemapController extends Controller
{
    // Dynamic XML sitemap: static routes + every active product, so new
    // products/collections show up automatically without manual edits.
    public function index(): Response
    {
        $urls = [
            ['loc' => url('/home'), 'priority' => '1.0'],
            ['loc' => url('/shop'), 'priority' => '0.9'],
            ['loc' => url('/best-sellers'), 'priority' => '0.8'],
            ['loc' => url('/new-arrivals'), 'priority' => '0.8'],
            ['loc' => url('/about'), 'priority' => '0.5'],
            ['loc' => url('/contact'), 'priority' => '0.5'],
            ['loc' => url('/together-we-grow'), 'priority' => '0.5'],
        ];

        foreach ($this->cachedProductPages() as $page) {
            $urls[] = [
                'loc' => url('/product-details/' . $page['slug']),
                'lastmod' => $page['lastmod'],
                'priority' => '0.7',
            ];
        }

        $xml = view('sitemap', ['urls' => $urls])->render();

        return response($xml, 200)->header('Content-Type', 'application/xml');
    }

    /** @return array<int, array{slug: string, lastmod: ?string}> */
    private function cachedProductPages(): array
    {
        return StorefrontCache::remember(Product::class, 'products.sitemap', function (): array {
            if (! Schema::hasColumn('products', 'slug')) {
                return [];
            }

            $pages = [];
            $query = Product::query()->whereNotNull('slug');
            if (Schema::hasColumn('products', 'is_active')) {
                $query->where('is_active', true);
            }

            $query->orderByDesc('updated_at')
                ->chunk(500, function ($products) use (&$pages) {
                    foreach ($products as $product) {
                        $pages[] = [
                            'slug' => $product->slug,
                            'lastmod' => optional($product->updated_at)->toAtomString(),
                        ];
                    }
                });

            return $pages;
        });
    }
}
