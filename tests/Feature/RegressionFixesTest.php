<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Event;
use LucaLongo\LaravelEntitlements\Enums\LicenseUsageStatus;
use LucaLongo\LaravelEntitlements\Enums\PlanTransitionMode;
use LucaLongo\LaravelEntitlements\Enums\PlanTransitionStatus;
use LucaLongo\LaravelEntitlements\Events\LicenseReconciled;
use LucaLongo\LaravelEntitlements\Events\ReleaseRequested;
use LucaLongo\LaravelEntitlements\Exceptions\IncompatiblePlanTransition;
use LucaLongo\LaravelEntitlements\Exceptions\InsufficientCapacityForTransition;
use LucaLongo\LaravelEntitlements\Facades\Entitlements;
use LucaLongo\LaravelEntitlements\Filament\RelationManagers\LicensesRelationManager;
use LucaLongo\LaravelEntitlements\Models\License;
use LucaLongo\LaravelEntitlements\Models\LicenseUsage;
use LucaLongo\LaravelEntitlements\Models\Plan;
use LucaLongo\LaravelEntitlements\Models\PlanItem;
use LucaLongo\LaravelEntitlements\Strategies\SlotStrategy;
use Workbench\App\Enums\AdvancedTestType;
use Workbench\App\Enums\TestType;
use Workbench\App\Models\Subject;
use Workbench\App\Models\Subscriber;

function regressionPlan(array $items = []): Plan
{
    $plan = Plan::factory()->create();

    foreach ($items as $row) {
        PlanItem::factory()->for($plan)->create($row);
    }

    return $plan->fresh();
}

it('requestRelease does not resurrect an already released usage', function (): void {
    $subscriber = Subscriber::create(['name' => 'acme']);
    $plan = Plan::factory()->create();
    License::create([
        'subscriber_type' => $subscriber->getMorphClass(),
        'subscriber_id' => $subscriber->getKey(),
        'plan_id' => $plan->id,
        'type' => TestType::Single->value,
        'slot_total' => 2,
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addMonth(),
    ]);

    $strategy = new SlotStrategy(twoPhase: true);
    $usage = $strategy->consume($subscriber, TestType::Single, Subject::create());

    /** @var LicenseUsage $stale */
    $stale = LicenseUsage::query()->findOrFail($usage->getKey());

    $strategy->forceRelease($usage);

    Event::fake([ReleaseRequested::class]);

    $strategy->requestRelease($stale);

    expect($stale->fresh()->status)->toBe(LicenseUsageStatus::Released);
    Event::assertNotDispatched(ReleaseRequested::class);
});

it('requestRelease dispatches ReleaseRequested only on the active-to-releasing transition', function (): void {
    $subscriber = Subscriber::create(['name' => 'acme']);
    $plan = Plan::factory()->create();
    License::create([
        'subscriber_type' => $subscriber->getMorphClass(),
        'subscriber_id' => $subscriber->getKey(),
        'plan_id' => $plan->id,
        'type' => TestType::Single->value,
        'slot_total' => 1,
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addMonth(),
    ]);

    $strategy = new SlotStrategy(twoPhase: true);
    $usage = $strategy->consume($subscriber, TestType::Single, Subject::create());

    Event::fake([ReleaseRequested::class]);

    $strategy->requestRelease($usage);
    $strategy->requestRelease($usage->fresh());

    Event::assertDispatchedTimes(ReleaseRequested::class, 1);
});

it('rejects a transition towards a plan without items', function (): void {
    $subscriber = Subscriber::create(['name' => 'acme']);
    $plan = regressionPlan([['type' => TestType::Single->value, 'quantity' => 1]]);

    /** @var License $anchor */
    $anchor = Entitlements::assignPlan($subscriber, $plan, now()->subDay())->first();
    $empty = Plan::factory()->create();

    expect(fn () => Entitlements::changePlan($anchor, $empty, PlanTransitionMode::Immediate))
        ->toThrow(IncompatiblePlanTransition::class);
});

it('blocks downgrades below the computed usage when a resolver is registered', function (): void {
    config()->set('entitlements.type_enum', AdvancedTestType::class);

    $subscriber = Subscriber::create(['name' => 'acme']);
    $plan = regressionPlan([['type' => AdvancedTestType::Computed->value, 'quantity' => 10]]);

    /** @var License $anchor */
    $anchor = Entitlements::assignPlan($subscriber, $plan, now()->subDay())->first();

    Entitlements::resolveUsageUsing(AdvancedTestType::Computed, fn (): int => 7);

    $target = regressionPlan([['type' => AdvancedTestType::Computed->value, 'quantity' => 5]]);

    expect(fn () => Entitlements::changePlan($anchor, $target, PlanTransitionMode::Immediate))
        ->toThrow(InsufficientCapacityForTransition::class);
});

it('allows downgrades when the computed usage fits the new capacity', function (): void {
    config()->set('entitlements.type_enum', AdvancedTestType::class);

    $subscriber = Subscriber::create(['name' => 'acme']);
    $plan = regressionPlan([['type' => AdvancedTestType::Computed->value, 'quantity' => 10]]);

    /** @var License $anchor */
    $anchor = Entitlements::assignPlan($subscriber, $plan, now()->subDay())->first();

    Entitlements::resolveUsageUsing(AdvancedTestType::Computed, fn (): int => 7);

    $target = regressionPlan([['type' => AdvancedTestType::Computed->value, 'quantity' => 8]]);

    $transition = Entitlements::changePlan($anchor, $target, PlanTransitionMode::Immediate);

    expect($transition->status)->toBe(PlanTransitionStatus::Applied);
});

it('dispatches LicenseReconciled after an immediate transition', function (): void {
    Event::fake([LicenseReconciled::class]);

    $subscriber = Subscriber::create(['name' => 'acme']);
    $plan = regressionPlan([['type' => TestType::Single->value, 'quantity' => 2]]);

    /** @var License $anchor */
    $anchor = Entitlements::assignPlan($subscriber, $plan, now()->subDay())->first();
    $target = regressionPlan([['type' => TestType::Single->value, 'quantity' => 5]]);

    $transition = Entitlements::changePlan($anchor, $target, PlanTransitionMode::Immediate);

    expect($transition->status)->toBe(PlanTransitionStatus::Applied);
    Event::assertDispatched(LicenseReconciled::class);
});

it('returns ends_at as next_billing_at for non-recurring plans', function (): void {
    $subscriber = Subscriber::create(['name' => 'acme']);
    $plan = Plan::factory()->create(['is_recurring' => false]);
    $license = License::create([
        'subscriber_type' => $subscriber->getMorphClass(),
        'subscriber_id' => $subscriber->getKey(),
        'plan_id' => $plan->id,
        'type' => TestType::Single->value,
        'slot_total' => 1,
        'starts_at' => now()->subMonths(3),
        'ends_at' => now()->subMonths(2),
    ]);

    expect($license->next_billing_at?->equalTo($license->ends_at))->toBeTrue();
});

it('rejects duplicate item types on the same plan at the database level', function (): void {
    $plan = Plan::factory()->create();

    PlanItem::factory()->for($plan)->create(['type' => TestType::Single->value, 'quantity' => 1]);

    expect(fn () => PlanItem::factory()->for($plan)->create(['type' => TestType::Single->value, 'quantity' => 2]))
        ->toThrow(QueryException::class);
});

it('lists releasing usages of child licenses in the force release action scope', function (): void {
    $subscriber = Subscriber::create(['name' => 'acme']);
    $plan = regressionPlan([
        ['type' => TestType::Single->value, 'quantity' => 1],
        ['type' => TestType::Pooled->value, 'quantity' => 5],
    ]);

    $licenses = Entitlements::assignPlan($subscriber, $plan, now()->subDay());

    /** @var License $anchor */
    $anchor = $licenses->firstWhere('parent_id', null);
    /** @var License $child */
    $child = $licenses->firstWhere('parent_id', '!=', null);

    $childUsage = LicenseUsage::create([
        'license_id' => $child->id,
        'subject_type' => Subject::create()->getMorphClass(),
        'subject_id' => 1,
        'amount' => 1,
        'status' => LicenseUsageStatus::Releasing,
    ]);

    $method = new ReflectionMethod(LicensesRelationManager::class, 'releasingUsages');
    $ids = $method->invoke(null, $anchor)->pluck('id')->all();

    expect($ids)->toContain($childUsage->id);
});
