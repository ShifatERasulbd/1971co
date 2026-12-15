<?php

namespace App\Providers;

use App\Models\AboutGivingBackSection;
use App\Models\AboutHeroSection;
use App\Models\AboutMissionSection;
use App\Models\AboutStorySection;
use App\Models\CartEvent;
use App\Models\Category;
use App\Models\CollectionItem;
use App\Models\CollectionSection;
use App\Models\Color;
use App\Models\CommunityPageSection;
use App\Models\CompliancePage;
use App\Models\Feature;
use App\Models\GrandChilds;
use App\Models\Hero;
use App\Models\HomeBackgroundSection;
use App\Models\OurStorySection;
use App\Models\Product;
use App\Models\Settings;
use App\Models\Size;
use App\Models\SubCategory;
use App\Models\UsCityPostalCode;
use App\Support\StorefrontCache;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // The storefront is served from the cache: saving or deleting any of these models
        // refreshes the cached data built from it
        StorefrontCache::watch([
            AboutGivingBackSection::class,
            AboutHeroSection::class,
            AboutMissionSection::class,
            AboutStorySection::class,
            CartEvent::class,
            Category::class,
            CollectionItem::class,
            CollectionSection::class,
            Color::class,
            CommunityPageSection::class,
            CompliancePage::class,
            Feature::class,
            GrandChilds::class,
            Hero::class,
            HomeBackgroundSection::class,
            OurStorySection::class,
            Product::class,
            Settings::class,
            Size::class,
            SubCategory::class,
            UsCityPostalCode::class,
        ]);

        ResetPassword::createUrlUsing(function (object $user, string $token): string {
            $baseUrl = rtrim((string) config('app.frontend_url', config('app.url', '')), '/');
            $email = urlencode((string) $user->getEmailForPasswordReset());

            return "{$baseUrl}/reset-password/{$token}?email={$email}";
        });
    }
}
