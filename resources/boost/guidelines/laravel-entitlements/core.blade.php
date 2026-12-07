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

Strategy semantics at a glance:

| Strategy | Consume/release | Counting | Notes |
|---|---|---|---|
| `SlotStrategy` | yes | one usage row per unit (`amount = 1`) | `twoPhase: true` enables request/confirm release |
| `PoolStrategy` | yes | one usage row per chunk (`amount = N`) | always single-phase |
| `ComputedStrategy` | no (read-only) | usage comes from a registered resolver | capacity still comes from licenses |
| `BooleanStrategy` | no (read-only) | capacity > 0 means "enabled" | check with `allows()` |

If the host enum defines a `getLabel(): string` method (e.g. Filament's
`HasLabel`), the package uses it everywhere a type is shown (exception
messages, Filament UI, HTTP resources). Otherwise the case name is passed
through `__()`, so it can be translated via the app's JSON lang files.

## Subscribers

Add the trait to any model that can hold licenses (user, team, workspace):

```php
use LucaLongo\LaravelEntitlements\Concerns\HasEntitlements;

class Team extends Model
{
    use HasEntitlements; // ->licenses(): MorphMany<License>
}
```

## Plans, items, and categories

- A `Plan` has a translatable `name`, a `billing_period` (`monthly`/`yearly`),
  `is_recurring`, `is_active`, and an optional `PlanCategory`.
- Each `PlanItem` maps one entitlement type to a `quantity`. **A plan can hold
  at most one item per type** — enforced by a unique index on
  `(plan_id, type)`; never create duplicates.
- Items with `is_flexible = true` accept per-assignment quantity overrides.
- Items whose type uses `BooleanStrategy` are clamped to quantity `0`/`1`.
- A `PlanCategory` with `allows_multiple_active_plans = false` makes plans in
  that category mutually exclusive per subscriber.

## Assigning plans

Always go through the facade — it creates one `License` per plan item inside a
transaction (the first is the group's anchor) and fires `PlanAssigned`:

```php
use LucaLongo\LaravelEntitlements\Facades\Entitlements;

$licenses = Entitlements::assignPlan($team, $plan, now());

// Overrides are keyed by PlanItem id and only apply to flexible items
Entitlements::assignPlan($team, $plan, now(), [$planItem->id => 500_000]);
```

Override quantities must be greater than zero (`InvalidArgumentException`
otherwise). When `$endsAt` is omitted, recurring plans get `null` (perpetual)
and fixed-term plans get `billing_period->advance($startsAt)` — never compute
this yourself.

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

Release operations are concurrency-safe and idempotent: every state change
re-checks the row under a database lock, releasing an already-released usage is
a no-op, and `requestRelease()` fires `ReleaseRequested` only on the actual
`Active → Releasing` transition. Don't add your own guards around them.

## Computed usage

Computed types need a resolver registered in a service provider's `boot()`,
otherwise `available()` and `snapshot()` throw `ComputedUsageResolverException`:

```php
Entitlements::resolveUsageUsing(
    LicenseType::Projects,
    fn (Model $subscriber): int => $subscriber->projects()->count(),
);
```

The resolver must return a non-negative integer. It is also consulted when
validating plan changes: a downgrade below the current computed usage throws
`InsufficientCapacityForTransition` (skipped if no resolver is registered).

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

The new group keeps the term already paid for: a change applied mid-term
(`Immediate`, or `AtDate` before the end) ends when the replaced group would
have ended. A new billing period starts only when the change applies at or
after that end (`EndOfPeriod`), when the replaced group had no end, or when the
new plan is recurring (no end).

`changePlan()` must receive the group's **anchor** license (`parent_id === null`;
find it via `$license->parent` when needed). Validation rejects:

- an expired or non-anchor license (`AnchorNotActiveForTransition`)
- a target plan with no items (`IncompatiblePlanTransition`)
- a target plan missing a type that still has open usages (`IncompatiblePlanTransition`)
- a target capacity below the current usage — computed types included (`InsufficientCapacityForTransition`)
- a change that alters nothing (`NoOpPlanTransition`)
- a second active plan in an exclusive category (`PlanCategoryExclusivityViolation`)
- an `AtDate` mode without a future `scheduledAt` (`InvalidTransitionScheduledDate`)

Scheduling a new transition auto-cancels the pending one — an anchor never holds
two pending transitions (enforced under a row lock, safe under concurrency).
Open usages are migrated to the new group's licenses on apply. Deferred
transitions are applied by the scheduled command:

```php
Schedule::command('entitlements:apply-transitions')->everyMinute();
```

Per-transition failures don't abort the batch: the transition flips to `Failed`
with a `failure_reason` and fires `PlanTransitionFailed`. Inspect the pending
transition of an anchor with `$license->pendingTransition()`.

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
$license->remaining;       // slot_total - slot_used, floored at 0
$license->next_billing_at; // next renewal for recurring plans, ends_at otherwise
```

## HTTP resources

Ready-made `JsonResource` classes for API responses:

```php
use LucaLongo\LaravelEntitlements\Http\Resources\EntitlementSnapshotResource;
use LucaLongo\LaravelEntitlements\Http\Resources\LicenseResource;
use LucaLongo\LaravelEntitlements\Http\Resources\PlanResource;

return new EntitlementSnapshotResource(Entitlements::snapshot($team));
return LicenseResource::collection($team->licenses()->valid()->get());
return new PlanResource($plan->load('items'));
```

## Events

`PlanAssigned`, `LicenseConsumed`, `ReleaseRequested`, `LicenseReleased`,
`LicenseReconciled`, `PlanTransitionScheduled`, `PlanTransitionApplied`,
`PlanTransitionCancelled`, `PlanTransitionFailed`.

All events are dispatched **after** the package's own transaction commits, so
listeners always observe persisted state. They are plain synchronous events —
queue heavy listeners yourself.

## Exceptions

All domain exceptions extend `RuntimeException` and live under
`LucaLongo\LaravelEntitlements\Exceptions`. Their messages are user-safe and
translated — catch them at the boundary and convert to a
`ValidationException`, notification, or redirect as the app prefers:

- `NoEntitlementAvailableException` — insufficient capacity on `consume()`
  (exposes `subscriber`, `type`, `requested`)
- `UnsupportedEntitlementOperationException` — wrong operation for the type
- `ComputedUsageResolverException` — resolver missing, misregistered, or invalid result
- `InvalidEntitlementTypeException` — bad `type_enum` config (boot-time)
- `AnchorNotActiveForTransition`, `IncompatiblePlanTransition`,
  `InsufficientCapacityForTransition`, `NoOpPlanTransition`,
  `InvalidTransitionScheduledDate`, `PlanCategoryExclusivityViolation` —
  plan-change validation (see above)
- `TransitionAlreadyResolved` — cancelling or applying a transition that is no
  longer pending (also raised by concurrent applies; safe to swallow)

## Filament

```php
use LucaLongo\LaravelEntitlements\Filament\EntitlementsPlugin;

$panel->plugin(EntitlementsPlugin::make());
// Opt-outs: ->withoutPlanResource(), ->withoutPlanCategoryResource()
```

Attach `LicensesRelationManager` to the host's subscriber resource to manage
licenses from the panel (assign plan, change plan, cancel transitions, force
releases, reconcile). The package ships no authorization — register policies
for `Plan`, `PlanCategory`, and `License` in the host app.

## Translations

Every UI string and exception message ships as JSON translations for `en`,
`it`, `zh`, and `ru`, loaded automatically. To customize or add locales:

```bash
php artisan vendor:publish --tag="entitlements-translations"
```

Files land in `lang/vendor/laravel-entitlements/{locale}.json` and override the
packaged ones. Use the English strings as keys.

## Customization

- Swap models or table names only via `config/entitlements.php` (`models.*`,
  `table_names.*`). Custom model classes must extend the package models; the
  service, strategies, and relations all resolve them from config.
- Migrations publish with `--tag="entitlements-migrations"`, config with
  `--tag="entitlements-config"`.

## Pitfalls

- Deleting a license group cascade-deletes child licenses and usages with no
  soft deletes — set `ends_at = now()` instead when an audit trail matters.
- Never create two plan items with the same type on one plan — the unique index
  rejects it, and the domain treats types as unique per plan.
- Plans referenced by licenses or transitions cannot be deleted (restrictive
  foreign keys) — deactivate them with `is_active = false` instead.
- Don't create or mutate `License`/`LicenseUsage` rows by hand: counters are
  maintained by the strategies under row locks; manual writes cause drift that
  only `reconcile()` can repair.
- `changePlan()` wants the anchor license, not a child — calling it with a
  child throws `AnchorNotActiveForTransition`.
