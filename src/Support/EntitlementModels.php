<?php

declare(strict_types=1);

namespace LucaLongo\LaravelEntitlements\Support;

use LucaLongo\LaravelEntitlements\Models\License;
use LucaLongo\LaravelEntitlements\Models\LicenseUsage;
use LucaLongo\LaravelEntitlements\Models\Plan;
use LucaLongo\LaravelEntitlements\Models\PlanCategory;
use LucaLongo\LaravelEntitlements\Models\PlanItem;
use LucaLongo\LaravelEntitlements\Models\PlanTransition;

final class EntitlementModels
{
    /** @return class-string<License> */
    public static function license(): string
    {
        return config('entitlements.models.license', License::class);
    }

    /** @return class-string<LicenseUsage> */
    public static function licenseUsage(): string
    {
        return config('entitlements.models.license_usage', LicenseUsage::class);
    }

    /** @return class-string<Plan> */
    public static function plan(): string
    {
        return config('entitlements.models.plan', Plan::class);
    }

    /** @return class-string<PlanCategory> */
    public static function planCategory(): string
    {
        return config('entitlements.models.plan_category', PlanCategory::class);
    }

    /** @return class-string<PlanItem> */
    public static function planItem(): string
    {
        return config('entitlements.models.plan_item', PlanItem::class);
    }

    /** @return class-string<PlanTransition> */
    public static function planTransition(): string
    {
        return config('entitlements.models.plan_transition', PlanTransition::class);
    }
}
