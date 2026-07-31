# Laravel Entitlements

`masterix21/laravel-entitlements` manages plans, entitlements, and usage
tracking. A subscriber model holds license groups generated from a plan's items;
consumption is tracked per entitlement type through pluggable strategies. The
package is headless: no routes and no authorization are shipped.

## Entitlement types

The host app must define a backed enum implementing `EntitlementType` and point
`entitlements.type_enum` at it. Each case maps to a strategy:

```php
use LucaLongo\LaravelEntitlements\Contracts\EntitlementStrategy;
use LucaLongo\LaravelEntitlements\Contracts\EntitlementType;
use LucaLongo\LaravelEntitlements\Strategies\BooleanStrategy;
use LucaLongo\LaravelEntitlements\Strategies\ComputedStrategy;
use LucaLongo\LaravelEntitlements\Strategies\PoolStrategy;
use LucaLongo\LaravelEntitlements\Strategies\SlotStrategy;

enum LicenseType: string implements EntitlementType
{
    case Device = 'device';       // slot: one usage row per unit, optional two-phase release
    case AiTokens = 'ai_tokens';  // pool: drains N units across licenses
    case Projects = 'projects';   // computed: read-only, usage from a resolver
    case Analytics = 'analytics'; // boolean: on/off feature flag

    public function strategy(): EntitlementStrategy
    {
        return match ($this) {
            self::Device => new SlotStrategy(twoPhase: true),
            self::AiTokens => new PoolStrategy(),
            self::Projects => new ComputedStrategy(),
            self::Analytics => new BooleanStrategy(),
        };
    }
}
```

`type_enum` is validated at boot — a missing or invalid class throws
`InvalidEntitlementTypeException`.

## Subscribers

Add the trait to any model that can hold licenses (user, team, workspace):

```php
use LucaLongo\LaravelEntitlements\Concerns\HasEntitlements;

class Team extends Model
{
    use HasEntitlements; // ->licenses(): MorphMany<License>
}
```

## Assigning plans

Always go through the facade — it creates one `License` per plan item inside a
transaction (the first is the group's anchor) and fires `PlanAssigned`:

```php
use LucaLongo\LaravelEntitlements\Facades\Entitlements;

$licenses = Entitlements::assignPlan($team, $plan, now());

// Overrides are keyed by PlanItem id and only apply to flexible items
Entitlements::assignPlan($team, $plan, now(), [$planItem->id => 500_000]);
```

When `$endsAt` is omitted, recurring plans get `null` (perpetual) and fixed-term
plans get `billing_period->advance($startsAt)` — never compute this yourself.

## Checking availability

```php
Entitlements::available($team, LicenseType::Device); // remaining units
Entitlements::capacity($team, LicenseType::Device);  // total units
Entitlements::can($team, LicenseType::Device, 3);    // countable types only
Entitlements::allows($team, LicenseType::Analytics); // boolean types only
Entitlements::snapshot($team);                       // EntitlementSnapshot, one entry per enum case
```

`can()` on a boolean type and `allows()` on a countable type throw
`UnsupportedEntitlementOperationException` — pick the right one.

## Consuming and releasing

```php
$usage = Entitlements::consume($team, LicenseType::Device, $device);

// Two-phase release (SlotStrategy with twoPhase: true)
Entitlements::requestRelease($usage); // status Releasing, fires ReleaseRequested
Entitlements::confirmRelease($usage); // status Released, fires LicenseReleased

// Single-phase strategies or admin override
Entitlements::forceRelease($usage);
```

`consume()` throws `NoEntitlementAvailableException` when capacity is
insufficient. Computed and boolean types are read-only: consuming or releasing
them throws `UnsupportedEntitlementOperationException`.

## Computed usage

Computed types need a resolver registered in a service provider's `boot()`,
otherwise `available()` and `snapshot()` throw `ComputedUsageResolverException`:

```php
Entitlements::resolveUsageUsing(
    LicenseType::Projects,
    fn (Model $subscriber): int => $subscriber->projects()->count(),
);
```

## Plan changes

Never edit a license group in place — plan changes go through `changePlan()`,
which closes the old group and creates a new one, preserving the audit trail:

```php
use LucaLongo\LaravelEntitlements\Enums\PlanTransitionMode;

Entitlements::changePlan($anchor, $newPlan, PlanTransitionMode::Immediate);
Entitlements::changePlan($anchor, $newPlan, PlanTransitionMode::EndOfPeriod);
Entitlements::changePlan($anchor, $newPlan, PlanTransitionMode::AtDate, scheduledAt: $date);

Entitlements::cancelTransition($transition);
```

Scheduling a new transition auto-cancels the pending one — an anchor never holds
two pending transitions. Deferred transitions are applied by the scheduled
command:

```php
Schedule::command('entitlements:apply-transitions')->everyMinute();
```

Per-transition failures don't abort the batch: the transition flips to `Failed`
with a `failure_reason` and fires `PlanTransitionFailed`.

## Reconciliation

If a release logs a slot-counter drift warning, resync the counters — never
touch `slot_used` by hand:

```php
Entitlements::reconcile($license);      // one license, fires LicenseReconciled
Entitlements::recalculate($subscriber); // every license → ['reconciled' => int]
```

## Querying licenses

Use the shipped scopes instead of manual date or status checks:

```php
use LucaLongo\LaravelEntitlements\Models\License;

$team->licenses()->valid()->ofType(LicenseType::Device)->get();
$license->isValid();
$license->remaining; // slot_total - slot_used, floored at 0
```

## Events

`PlanAssigned`, `LicenseConsumed`, `ReleaseRequested`, `LicenseReleased`,
`LicenseReconciled`, `PlanTransitionScheduled`, `PlanTransitionApplied`,
`PlanTransitionCancelled`, `PlanTransitionFailed`.

## Filament

```php
use LucaLongo\LaravelEntitlements\Filament\EntitlementsPlugin;

$panel->plugin(EntitlementsPlugin::make());
// Opt-outs: ->withoutPlanResource(), ->withoutPlanCategoryResource()
```

Attach `LicensesRelationManager` to the host's subscriber resource to manage
licenses from the panel. The package ships no authorization — register policies
for `Plan`, `PlanCategory`, and `License` in the host app.

## Pitfalls

- Deleting a license group cascade-deletes child licenses and usages with no
  soft deletes — set `ends_at = now()` instead when an audit trail matters.
- A `PlanCategory` with `allows_multiple_active_plans = false` rejects a second
  active plan in the same category (`PlanCategoryExclusivityViolation`).
- Swap models or table names only via `config/entitlements.php` (`models.*`,
  `table_names.*`) — every model resolves them at runtime.
