<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\HeroController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\SitemapController;
use App\Models\Product;
use App\Models\Settings;
use App\Services\CatalogImageCache;
use App\Support\StorefrontCache;
use App\Support\StorefrontPageData;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

$normalizeAbsoluteUrl = static function (?string $value): ?string {
    $raw = trim((string) $value);

    if ($raw === '') {
        return null;
    }

    if (Str::startsWith($raw, ['http://', 'https://'])) {
        return $raw;
    }

    return url('/' . ltrim($raw, '/'));
};

$buildShareCardImageUrl = static function (?string $value) use ($normalizeAbsoluteUrl): ?string {
    $raw = trim((string) $value);
    if ($raw === '') {
        return null;
    }

    $path = null;

    if (Str::startsWith($raw, ['http://', 'https://'])) {
        $parsed = parse_url($raw);
        $rawPath = (string) ($parsed['path'] ?? '');

        if ($rawPath === '') {
            return $raw;
        }

        $currentHost = parse_url(url('/'), PHP_URL_HOST);
        $imageHost = $parsed['host'] ?? null;

        if (! $currentHost || ! $imageHost || strtolower((string) $currentHost) !== strtolower((string) $imageHost)) {
            return $raw;
        }

        $path = '/' . ltrim($rawPath, '/');
    } else {
        $path = '/' . ltrim($raw, '/');
    }

    $query = http_build_query([
        'path' => $path,
        'w' => 1200,
        'h' => 630,
        'fit' => 'contain',
        'bg' => 'ffffff',
        'q' => 84,
    ]);

    return url('/media/optimize?' . $query);
};

$resolveDefaultShareImage = static function () use ($normalizeAbsoluteUrl, $buildShareCardImageUrl): string {
    $settings = Settings::latestPayload();

    $candidate = $settings['header_logo']
        ?? $settings['footer_logo']
        ?? $settings['favicon']
        ?? '/favicon.ico';

    return $buildShareCardImageUrl($candidate)
        ?? $normalizeAbsoluteUrl($candidate)
        ?? url('/favicon.ico');
};

$resolveProductShareImage = static function (Product $product) use ($normalizeAbsoluteUrl, $buildShareCardImageUrl): ?string {
    $candidates = [];

    if (is_string($product->cover_image) && trim($product->cover_image) !== '') {
        $candidates[] = $product->cover_image;
    }

    if (is_array($product->image_gallery)) {
        foreach ($product->image_gallery as $item) {
            if (is_string($item) && trim($item) !== '') {
                $candidates[] = $item;
            }
        }
    }

    if (is_array($product->color_variant_images)) {
        foreach ($product->color_variant_images as $items) {
            if (! is_array($items)) {
                continue;
            }

            foreach ($items as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $candidates[] = $item;
                }
            }
        }
    }

    foreach ($candidates as $candidate) {
        $shareCard = $buildShareCardImageUrl($candidate);
        if ($shareCard !== null) {
            return $shareCard;
        }

        $resolved = $normalizeAbsoluteUrl($candidate);
        if ($resolved !== null) {
            return $resolved;
        }
    }

    return null;
};

$buildHomeMeta = static function (?Product $product = null) use ($resolveDefaultShareImage, $resolveProductShareImage): array {
    $brand = (string) config('app.name', '1971Co');
    $defaultDescription = 'Discover premium fashion and personalized apparel from ' . $brand . '.';
    $defaultImage = $resolveDefaultShareImage();

    if ($product === null) {
        return [
            'title' => $brand,
            'description' => $defaultDescription,
            'image' => $defaultImage,
            'url' => url()->current(),
            'type' => 'website',
        ];
    }

    $descriptionSource = trim((string) ($product->description ?: $product->long_description ?: $defaultDescription));
    $description = Str::limit(trim(strip_tags($descriptionSource)), 200, '...');

    return [
        'title' => trim((string) ($product->name ?: $brand)),
        'description' => $description !== '' ? $description : $defaultDescription,
        'image' => $resolveProductShareImage($product) ?? $defaultImage,
        'url' => url()->current(),
        'type' => 'product',
    ];
};

// $endpoints: the API responses the page's sections request (StorefrontPageData), sent in the
// page from the cache so the sections render with it instead of after their own requests
$renderHome = static function (?Product $product = null, array $endpoints = []) use ($buildHomeMeta) {
    return view('home', [
        'meta' => $buildHomeMeta($product),
        'pageData' => StorefrontPageData::json($endpoints),
    ]);
};

// The home page carries its hero: the slides, the poster image and the hero's code start loading
// with the page, instead of after the scripts and an API call (the video starts that much sooner)
$renderHomePage = static function () use ($buildHomeMeta) {
    $slides = app(HeroController::class)->slides();

    // The URLs Hero.jsx asks for (buildOptimizedImageUrl): 960px wide up to 640px screens, else 1920px
    $posterPath = (string) ($slides[0]['image_url'] ?? '');
    $posters = str_starts_with($posterPath, '/') && ! str_starts_with($posterPath, '//')
        ? [
            '(max-width: 640px)' => '/media/optimize?' . http_build_query(['path' => $posterPath, 'w' => 960, 'q' => 74]),
            '(min-width: 641px)' => '/media/optimize?' . http_build_query(['path' => $posterPath, 'w' => 1920, 'q' => 74]),
        ]
        : [];

    try {
        // The sections' code too: with their data in the page, it is all they wait for
        $modules = app(Vite::class)([
            'resources/js/frontend/pages/HomePage.jsx',
            'resources/js/frontend/components/Hero.jsx',
            'resources/js/frontend/components/CollectionsSection.jsx',
            'resources/js/frontend/components/ProductDivider.jsx',
            'resources/js/frontend/components/HomeBackgroundImageSection.jsx',
            'resources/js/frontend/components/BestSellersSection.jsx',
            'resources/js/frontend/components/OurStorySection.jsx',
            'resources/js/frontend/components/NewsletterSection.jsx',
        ]);
    } catch (Throwable) {
        $modules = ''; // not in the build: they load as before
    }

    return view('home', [
        'meta' => $buildHomeMeta(),
        'hero' => $slides === [] ? null : ['slides' => $slides, 'posters' => $posters, 'modules' => $modules],
        'pageData' => StorefrontPageData::json(StorefrontPageData::HOME),
    ]);
};

Route::get('/media/optimize', [MediaController::class, 'optimize']);

// Digital catalogue photo copies. Saved ones are plain files the web server sends itself;
// a request only reaches Laravel when the copy is missing, and then it is made and saved.
Route::get('/' . CatalogImageCache::DIRECTORY . '/{path}', [MediaController::class, 'catalogImage'])
    ->where('path', '.+\.webp');
Route::get('/sitemap.xml', [SitemapController::class, 'index']);

Route::get('/', function () use ($renderHomePage) {
    return $renderHomePage();
});

Route::get('/home', function () use ($renderHomePage) {
    return $renderHomePage();
});

Route::get('/shop', function () use ($renderHome) {
    return $renderHome(null, StorefrontPageData::SHOP);
});

Route::get('/best-sellers', function () use ($renderHome) {
    return $renderHome(null, StorefrontPageData::SHOP);
});

Route::get('/collection/{slug}', function () use ($renderHome) {
    return $renderHome(null, StorefrontPageData::SHOP);
});

Route::get('/new-arrivals', function () use ($renderHome) {
    return $renderHome(null, StorefrontPageData::SHOP);
});

Route::get('/product-details/{slug}/{color?}', function () use ($renderHome) {
    // Columns the share card uses, by lower-case slug (slug lookups in MySQL ignore case too)
    $productsBySlug = StorefrontCache::remember(Product::class, 'products.share_meta', function (): array {
        if (! Schema::hasColumn('products', 'slug')) {
            return [];
        }

        $bySlug = [];
        Product::query()
            ->whereNotNull('slug')
            ->orderBy('id')
            ->get(['id', 'slug', 'name', 'description', 'long_description', 'cover_image', 'image_gallery', 'color_variant_images'])
            ->each(function (Product $product) use (&$bySlug): void {
                $bySlug[mb_strtolower($product->slug)] ??= $product->getAttributes();
            });

        return $bySlug;
    });

    $attributes = $productsBySlug[mb_strtolower((string) request()->route('slug'))] ?? null;

    return $renderHome($attributes === null ? null : (new Product)->newFromBuilder($attributes), StorefrontPageData::PRODUCT);
});

Route::get('/singleProduct', function () use ($renderHome) {
    return $renderHome(null, StorefrontPageData::PRODUCT);
});


Route::get('/about', function () use ($renderHome) {
    return $renderHome(null, StorefrontPageData::ABOUT);
});

Route::get('/contact', function () use ($renderHome) {
    return $renderHome();
});

Route::get('/together-we-grow', function () use ($renderHome) {
    return $renderHome(null, StorefrontPageData::COMMUNITY);
});

Route::get('/checkout', function () use ($renderHome) {
    return $renderHome(null, StorefrontPageData::CHECKOUT);
});

Route::get('/order-confirmation', function () use ($renderHome) {
    return $renderHome(null, StorefrontPageData::ORDER_CONFIRMATION);
});

Route::get('/login', function () use ($renderHome) {
    return $renderHome();
});

Route::get('/register', function () use ($renderHome) {
    return $renderHome();
});

Route::get('/reset-password/{token}', function () use ($renderHome) {
    return $renderHome();
})->name('password.reset');

Route::get('/admin/{path?}', function () {
    return view('app');
})->where('path', '.*')->name('login');

Route::get('/user/{path?}', function () {
    return view('app');
})->where('path', '.*');

// Also the SPA's pages without a route of their own here (the catalogue, the policy pages and so on)
Route::get('/{subCategorySlug}/{grandChildSlug?}', function (string $subCategorySlug) use ($renderHome) {
    return $renderHome(null, match ($subCategorySlug) {
        'digital-catalog' => StorefrontPageData::CATALOG,
        'shipping', 'returnandrefund', 'privacy', 'terms' => StorefrontPageData::COMPLIANCE,
        'wholesale-inquiries', 'wholesale-request', 'catelog' => [],
        default => StorefrontPageData::SHOP, // categories, /trending, /search/...
    });
});

