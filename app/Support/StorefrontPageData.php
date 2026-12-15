<?php

namespace App\Support;

use App\Http\Controllers\AboutGivingBackController;
use App\Http\Controllers\AboutHeroController;
use App\Http\Controllers\AboutMissionController;
use App\Http\Controllers\AboutStoryController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CollectionController;
use App\Http\Controllers\ColorController;
use App\Http\Controllers\CommunityPageSectionController;
use App\Http\Controllers\CompliancePageController;
use App\Http\Controllers\FacebookPixelController;
use App\Http\Controllers\GrandChildController;
use App\Http\Controllers\HomeBackgroundSectionController;
use App\Http\Controllers\OurStorySectionController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SizeController;
use App\Http\Controllers\SubCategoryController;
use App\Http\Controllers\UsLocationController;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * The storefront's public API responses a page needs, put into the page itself from the server's
 * cache. The frontend (resources/js/utils/pageData.js) answers its first requests for those URLs
 * with them, so the page's sections render with the HTML instead of one network round trip later.
 */
class StorefrontPageData
{
    /** Each URL the frontend requests, and the controller action that answers it in routes/api.php */
    private const ENDPOINTS = [
        '/api/public/settings' => [SettingsController::class, 'publicLatest'],
        '/api/public/best-sellers-section' => [SettingsController::class, 'publicBestSellersSection'],
        '/api/public/facebook-pixel-config' => [FacebookPixelController::class, 'publicConfig'],
        '/api/public/categories' => [CategoryController::class, 'index'],
        '/api/public/sub-categories' => [SubCategoryController::class, 'index'],
        '/api/public/grand-childs' => [GrandChildController::class, 'index'],
        '/api/public/collections' => [CollectionController::class, 'publicIndex'],
        '/api/public/products' => [ProductController::class, 'publicIndex'],
        '/api/public/shop-products' => [ProductController::class, 'publicShopIndex'],
        '/api/public/colors' => [ColorController::class, 'index'],
        '/api/public/sizes' => [SizeController::class, 'index'],
        '/api/public/home-background-section' => [HomeBackgroundSectionController::class, 'publicIndex'],
        '/api/public/our-story' => [OurStorySectionController::class, 'publicIndex'],
        '/api/public/about-hero' => [AboutHeroController::class, 'publicIndex'],
        '/api/public/about-story' => [AboutStoryController::class, 'publicIndex'],
        '/api/public/about-mission' => [AboutMissionController::class, 'publicIndex'],
        '/api/public/about-giving-back' => [AboutGivingBackController::class, 'publicIndex'],
        '/api/public/community-page-sections' => [CommunityPageSectionController::class, 'publicIndex'],
        '/api/public/compliance' => [CompliancePageController::class, 'publicIndex'],
        '/api/public/locations/states' => [UsLocationController::class, 'states'],
    ];

    /** What the header, footer and app shell request on every page */
    private const EVERY_PAGE = [
        '/api/public/settings',
        '/api/public/facebook-pixel-config',
        '/api/public/categories',
        '/api/public/sub-categories',
        '/api/public/grand-childs',
    ];

    /** What each kind of page requests, on top of EVERY_PAGE */
    public const HOME = [
        '/api/public/best-sellers-section',
        '/api/public/collections',
        '/api/public/shop-products',
        '/api/public/products',
        '/api/public/colors',
        '/api/public/home-background-section',
        '/api/public/our-story',
    ];

    public const SHOP = ['/api/public/shop-products', '/api/public/collections', '/api/public/colors', '/api/public/sizes'];

    public const CATALOG = ['/api/public/shop-products', '/api/public/colors', '/api/public/sizes'];

    public const PRODUCT = ['/api/public/shop-products', '/api/public/colors', '/api/public/sizes'];

    public const ABOUT = [
        '/api/public/about-hero',
        '/api/public/about-story',
        '/api/public/about-mission',
        '/api/public/about-giving-back',
    ];

    public const COMMUNITY = ['/api/public/community-page-sections'];

    public const COMPLIANCE = ['/api/public/compliance'];

    public const CHECKOUT = ['/api/public/locations/states'];

    public const ORDER_CONFIRMATION = ['/api/public/shop-products'];

    /**
     * A bigger response is left for the page to request: it would hold up the HTML for longer
     * than the round trip it saves.
     */
    private const MAX_RESPONSE_BYTES = 128 * 1024;

    /**
     * The JSON for the page's <script type="application/json" id="page-data"> element: an object
     * of each URL's response body, exactly as the API sends it. Responses that fail are left out
     * (the page then requests them as usual), so this never breaks the page.
     *
     * @param  list<string>  $urls  keys of ENDPOINTS, besides those of EVERY_PAGE
     */
    public static function json(array $urls = []): string
    {
        $entries = [];

        foreach (array_unique([...self::EVERY_PAGE, ...$urls]) as $url) {
            $body = self::body($url);

            if ($body !== null) {
                $entries[] = json_encode($url, JSON_UNESCAPED_SLASHES) . ':' . $body;
            }
        }

        // JSON only has these characters inside strings, where their \u escapes mean the same.
        // Escaped, no text in the data can end the <script> element or start an HTML comment.
        $escapes = [];
        foreach (['<', '>', '&', "\u{2028}", "\u{2029}"] as $character) {
            $escapes[$character] = sprintf('\\u%04x', mb_ord($character));
        }

        return strtr('{' . implode(',', $entries) . '}', $escapes);
    }

    private static function body(string $url): ?string
    {
        [$controller, $action] = self::ENDPOINTS[$url];

        try {
            $response = app()->call([app($controller), $action]);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        if (! $response instanceof JsonResponse || $response->getStatusCode() !== 200) {
            return null;
        }

        $body = $response->getContent();

        return is_string($body) && $body !== '' && strlen($body) <= self::MAX_RESPONSE_BYTES ? $body : null;
    }
}
