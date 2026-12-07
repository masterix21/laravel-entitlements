<?php

declare(strict_types=1);

namespace LucaLongo\LaravelEntitlements;

use Carbon\CarbonInterface;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LucaLongo\LaravelEntitlements\Contracts\EntitlementStrategy;
use LucaLongo\LaravelEntitlements\Contracts\EntitlementType;
use LucaLongo\LaravelEntitlements\Data\EntitlementSnapshot;
use LucaLongo\LaravelEntitlements\Data\EntitlementTypeUsage;
use LucaLongo\LaravelEntitlements\Enums\PlanTransitionMode;
use LucaLongo\LaravelEntitlements\Enums\PlanTransitionStatus;
use LucaLongo\LaravelEntitlements\Events\LicenseReconciled;
use LucaLongo\LaravelEntitlements\Events\PlanAssigned;
use LucaLongo\LaravelEntitlements\Events\PlanTransitionApplied;
use LucaLongo\LaravelEntitlements\Events\PlanTransitionCancelled;
use LucaLongo\LaravelEntitlements\Events\PlanTransitionFailed;
use LucaLongo\LaravelEntitlements\Events\PlanTransitionScheduled;
use LucaLongo\LaravelEntitlements\Exceptions\AnchorNotActiveForTransition;
use LucaLongo\LaravelEntitlements\Exceptions\ComputedUsageResolverException;
use LucaLongo\LaravelEntitlements\Exceptions\IncompatiblePlanTransition;
use LucaLongo\LaravelEntitlements\Exceptions\InsufficientCapacityForTransition;
use LucaLongo\LaravelEntitlements\Exceptions\InvalidEntitlementTypeException;
use LucaLongo\LaravelEntitlements\Exceptions\InvalidTransitionScheduledDate;
use LucaLongo\LaravelEntitlements\Exceptions\NoOpPlanTransition;
use LucaLongo\LaravelEntitlements\Exceptions\PlanCategoryExclusivityViolation;
use LucaLongo\LaravelEntitlements\Exceptions\TransitionAlreadyResolved;
use LucaLongo\LaravelEntitlements\Exceptions\UnsupportedEntitlementOperationException;
use LucaLongo\LaravelEntitlements\Models\License;
use LucaLongo\LaravelEntitlements\Models\LicenseUsage;
use LucaLongo\LaravelEntitlements\Models\Plan;
use LucaLongo\LaravelEntitlements\Models\PlanCategory;
use LucaLongo\LaravelEntitlements\Models\PlanItem;
use LucaLongo\LaravelEntitlements\Models\PlanTransition;
use LucaLongo\LaravelEntitlements\Strategies\BooleanStrategy;
use LucaLongo\LaravelEntitlements\Strategies\ComputedStrategy;
use LucaLongo\LaravelEntitlements\Strategies\ReadOnlyStrategy;
use LucaLongo\LaravelEntitlements\Support\EntitlementModels;

final class Entitlements
{
    /** @var array<string, Closure(Model): mixed> */
    private array $computedUsageResolvers = [];

    /**
     * @param  array<int, int>  $quantityOverrides  keyed by PlanItem id, applied only to flexible items
     * @return Collection<int, License>
     */
    public function assignPlan(Model $subscriber, Plan $plan, CarbonInterface $startsAt, array $quantityOverrides = [], ?CarbonInterface $endsAt = null): Collection
    {
        $this->assertValidQuantityOverrides($quantityOverrides);

        $endsAt ??= $plan->is_recurring
            ? null
            : $plan->billing_period->advance($startsAt);

        $licenses = DB::transaction(function () use ($subscriber, $plan, $startsAt, $endsAt, $quantityOverrides): Collection {
            $this->assertCategoryExclusivity(
                $subscriber->getMorphClass(),
                $subscriber->getKey(),
                $plan,
            );

            $created = new Collection;
            $anchorId = null;

            foreach ($plan->items as $item) {
                $license = $this->createLicenseFromItem(
                    $subscriber,
                    $plan,
                    $item,
                    $startsAt,
                    $endsAt,
                    $anchorId,
                    $quantityOverrides,
                );

                $anchorId ??= $license->id;
                $created->push($license);
            }

            return $created;
        });

        PlanAssigned::dispatch($subscriber, $plan, $licenses);

        return $licenses;
    }

    public function consume(Model $subscriber, EntitlementType $type, Model $subject, int $amount = 1): LicenseUsage
    {
        return $type->strategy()->consume($subscriber, $type, $subject, $amount);
    }

    public function resolveUsageUsing(EntitlementType $type, callable $resolver): void
    {
        if (! $type->strategy() instanceof ComputedStrategy) {
            throw ComputedUsageResolverException::notComputed($type);
        }

        $this->computedUsageResolvers[$this->resolverKey($type)] = Closure::fromCallable($resolver);
    }

    public function requestRelease(LicenseUsage $usage): void
    {
        $this->strategyFor($usage)->requestRelease($usage);
    }

    public function confirmRelease(LicenseUsage $usage): void
    {
        $this->strategyFor($usage)->confirmRelease($usage);
    }

    public function forceRelease(LicenseUsage $usage): void
    {
        $this->strategyFor($usage)->forceRelease($usage);
    }

    public function available(Model $subscriber, EntitlementType $type): int
    {
        $strategy = $type->strategy();

        if ($strategy instanceof ComputedStrategy) {
            $capacity = $this->capacity($subscriber, $type);

            if ($capacity === 0) {
                return 0;
            }

            return max(0, $capacity - $this->computedUsage($subscriber, $type));
        }

        if ($strategy instanceof BooleanStrategy) {
            return $this->capacity($subscriber, $type);
        }

        return (int) EntitlementModels::license()::query()
            ->where('subscriber_type', $subscriber->getMorphClass())
            ->where('subscriber_id', $subscriber->getKey())
            ->valid()
            ->ofType($type)
            ->get()
            ->sum(fn (License $license): int => $license->remaining);
    }

    public function capacity(Model $subscriber, EntitlementType $type): int
    {
        return (int) EntitlementModels::license()::query()
            ->where('subscriber_type', $subscriber->getMorphClass())
            ->where('subscriber_id', $subscriber->getKey())
            ->valid()
            ->ofType($type)
            ->sum('slot_total');
    }

    public function can(Model $subscriber, EntitlementType $type, int $amount = 1): bool
    {
        if ($type->strategy() instanceof BooleanStrategy) {
            throw UnsupportedEntitlementOperationException::canRequiresQuantified($type);
        }

        return $this->available($subscriber, $type) >= $amount;
    }

    public function allows(Model $subscriber, EntitlementType $type): bool
    {
        if (! $type->strategy() instanceof BooleanStrategy) {
            throw UnsupportedEntitlementOperationException::allowsRequiresBoolean($type);
        }

        return $this->capacity($subscriber, $type) > 0;
    }

    public function snapshot(Model $subscriber): EntitlementSnapshot
    {
        /** @var class-string<EntitlementType>|null $enum */
        $enum = config('entitlements.type_enum');

        if ($enum === null) {
            throw InvalidEntitlementTypeException::missing();
        }

        $types = array_map(function (EntitlementType $type) use ($subscriber): EntitlementTypeUsage {
            $capacity = $this->capacity($subscriber, $type);
            $available = $this->available($subscriber, $type);

            return new EntitlementTypeUsage(
                type: $type,
                capacity: $capacity,
                used: $capacity - $available,
                available: $available,
            );
        }, $enum::cases());

        return new EntitlementSnapshot($subscriber, $types);
    }

    public function reconcile(License $license): void
    {
        if ($license->type->strategy() instanceof ReadOnlyStrategy) {
            return;
        }

        DB::transaction(function () use ($license): void {
            $this->syncLicenseCounters($license);
        });

        $license->refresh();

        LicenseReconciled::dispatch($license);
    }

    /**
     * @return array{reconciled: int}
     */
    public function recalculate(Model $subscriber): array
    {
        $licenses = EntitlementModels::license()::query()
            ->where('subscriber_type', $subscriber->getMorphClass())
            ->where('subscriber_id', $subscriber->getKey())
            ->get()
            ->reject(fn (License $license): bool => $license->type->strategy() instanceof ReadOnlyStrategy);

        foreach ($licenses as $license) {
            $this->reconcile($license);
        }

        return ['reconciled' => $licenses->count()];
    }

    /**
     * @param  array<int, int>  $quantityOverrides
     */
    public function changePlan(
        License $anchor,
        Plan $newPlan,
        PlanTransitionMode $mode,
        array $quantityOverrides = [],
        ?CarbonInterface $scheduledAt = null,
    ): PlanTransition {
        $this->validateTransition($anchor, $newPlan, $quantityOverrides);

        $effectiveScheduledAt = $this->resolveScheduledAt($anchor, $mode, $scheduledAt);

        /** @var PlanTransition $transition */
        /** @var Collection<int, PlanTransition> $replaced */
        [$transition, $replaced] = DB::transaction(function () use ($anchor, $newPlan, $mode, $quantityOverrides, $effectiveScheduledAt): array {
            // Lock the anchor first: it serializes concurrent changePlan calls
            // on the same anchor, so the pending-transitions read below cannot
            // miss a transition inserted by a concurrent call. It also re-checks
            // expiry: a concurrent apply may have just closed the anchor.
            /** @var License $lockedAnchor */
            $lockedAnchor = EntitlementModels::license()::query()
                ->whereKey($anchor->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedAnchor->ends_at !== null && $lockedAnchor->ends_at->lessThanOrEqualTo(now())) {
                throw AnchorNotActiveForTransition::expired($anchor->id);
            }

            $replaced = EntitlementModels::planTransition()::query()
                ->where('anchor_license_id', $anchor->id)
                ->where('status', PlanTransitionStatus::Pending->value)
                ->lockForUpdate()
                ->get();

            foreach ($replaced as $stale) {
                $stale->update(['status' => PlanTransitionStatus::Cancelled->value]);
            }

            $transition = EntitlementModels::planTransition()::query()->create([
                'anchor_license_id' => $anchor->id,
                'target_plan_id' => $newPlan->id,
                'apply_mode' => $mode->value,
                'status' => PlanTransitionStatus::Pending->value,
                'scheduled_at' => $effectiveScheduledAt,
                'quantity_overrides' => $quantityOverrides ?: null,
            ]);

            return [$transition, $replaced];
        });

        foreach ($replaced as $cancelled) {
            PlanTransitionCancelled::dispatch($cancelled->fresh());
        }

        if ($mode === PlanTransitionMode::Immediate) {
            $this->applyTransition($transition);

            return $transition->fresh();
        }

        PlanTransitionScheduled::dispatch($transition);

        return $transition;
    }

    /**
     * A plan change keeps the term already paid for: the new group ends when
     * the replaced one would have ended. Only when that term is already over
     * (end of period) or open-ended does the new plan start a period of its own.
     */
    private function transitionEndsAt(License $anchor, Plan $newPlan, CarbonInterface $transitionAt): ?CarbonInterface
    {
        if ($newPlan->is_recurring) {
            return null;
        }

        if ($anchor->ends_at !== null && $anchor->ends_at->isAfter($transitionAt)) {
            return $anchor->ends_at;
        }

        return $newPlan->billing_period->advance($transitionAt);
    }

    private function resolveScheduledAt(
        License $anchor,
        PlanTransitionMode $mode,
        ?CarbonInterface $scheduledAt,
    ): CarbonInterface {
        return match ($mode) {
            PlanTransitionMode::Immediate => now(),
            PlanTransitionMode::EndOfPeriod => $anchor->ends_at ?? $anchor->next_billing_at,
            PlanTransitionMode::AtDate => $this->ensureFutureDate($scheduledAt),
        };
    }

    private function ensureFutureDate(?CarbonInterface $scheduledAt): CarbonInterface
    {
        if ($scheduledAt === null) {
            throw InvalidTransitionScheduledDate::missing();
        }

        if ($scheduledAt->lessThanOrEqualTo(now())) {
            throw InvalidTransitionScheduledDate::notInFuture();
        }

        return $scheduledAt;
    }

    public function cancelTransition(PlanTransition $transition): void
    {
        DB::transaction(function () use ($transition): void {
            /** @var PlanTransition $locked */
            $locked = EntitlementModels::planTransition()::query()
                ->whereKey($transition->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status !== PlanTransitionStatus::Pending) {
                throw TransitionAlreadyResolved::forStatus($locked->status->value);
            }

            $locked->update(['status' => PlanTransitionStatus::Cancelled->value]);
        });

        $transition->refresh();

        PlanTransitionCancelled::dispatch($transition);
    }

    public function applyDueTransitions(): int
    {
        $applied = 0;

        EntitlementModels::planTransition()::query()->due()->orderBy('scheduled_at')->get()->each(function (PlanTransition $transition) use (&$applied): void {
            try {
                $this->applyTransition($transition);
                $applied++;
            } catch (\Throwable) {
                // failure recorded by applyTransition, or transition resolved concurrently
            }
        });

        return $applied;
    }

    private function applyTransition(PlanTransition $transition): void
    {
        try {
            /** @var License $anchor */
            /** @var array<int, int> $reconciledIds */
            [$anchor, $reconciledIds] = DB::transaction(function () use ($transition): array {
                /** @var PlanTransition $locked */
                $locked = EntitlementModels::planTransition()::query()
                    ->whereKey($transition->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                if ($locked->status !== PlanTransitionStatus::Pending) {
                    throw TransitionAlreadyResolved::forStatus($locked->status->value);
                }

                // Lock the old license group before any read: the consume/release
                // strategies lock the same rows, so in-flight consumptions either
                // commit before this (and their usages get migrated) or wait and
                // then find the group already closed.
                $oldGroupIds = EntitlementModels::license()::query()
                    ->where('id', $locked->anchor_license_id)
                    ->orWhere('parent_id', $locked->anchor_license_id)
                    ->lockForUpdate()
                    ->pluck('id');

                /** @var License $anchor */
                $anchor = $locked->anchorLicense()->with('subscriber')->firstOrFail();
                /** @var Plan $newPlan */
                $newPlan = $locked->targetPlan()->with('items')->firstOrFail();
                $overrides = $locked->quantity_overrides ?? [];

                $this->validateTransition($anchor, $newPlan, $overrides, skipAnchorActiveCheck: $locked->apply_mode === PlanTransitionMode::EndOfPeriod);

                $subscriber = $anchor->subscriber;
                $transitionAt = now();
                $endsAt = $this->transitionEndsAt($anchor, $newPlan, $transitionAt);

                $newAnchorId = null;
                $newLicensesByType = [];
                foreach ($newPlan->items as $item) {
                    $license = $this->createLicenseFromItem(
                        $subscriber,
                        $newPlan,
                        $item,
                        $transitionAt,
                        $endsAt,
                        $newAnchorId,
                        $overrides,
                    );
                    $newAnchorId ??= $license->id;
                    $newLicensesByType[$item->type->value] = $license;
                }

                $usages = EntitlementModels::licenseUsage()::query()
                    ->whereIn('license_id', $oldGroupIds)
                    ->with('license')
                    ->open()
                    ->lockForUpdate()
                    ->get();

                foreach ($usages as $usage) {
                    /** @var License $oldLicense */
                    $oldLicense = $usage->license;
                    $target = $newLicensesByType[$oldLicense->type->value] ?? null;
                    if ($target === null) {
                        throw IncompatiblePlanTransition::forType($oldLicense->type);
                    }
                    $usage->update(['license_id' => $target->id]);
                }

                EntitlementModels::license()::query()
                    ->whereIn('id', $oldGroupIds)
                    ->update(['ends_at' => $transitionAt]);

                $reconciledIds = [];

                foreach ($newLicensesByType as $license) {
                    if ($license->type->strategy() instanceof ReadOnlyStrategy) {
                        continue;
                    }

                    /** @var License $freshLicense */
                    $freshLicense = $license->fresh();
                    $this->syncLicenseCounters($freshLicense);
                    $reconciledIds[] = (int) $freshLicense->getKey();
                }

                $locked->update([
                    'status' => PlanTransitionStatus::Applied->value,
                    'applied_at' => $transitionAt,
                    'new_anchor_license_id' => $newAnchorId,
                ]);

                return [$anchor, $reconciledIds];
            });

            foreach ($reconciledIds as $licenseId) {
                /** @var License $reconciled */
                $reconciled = EntitlementModels::license()::query()->findOrFail($licenseId);
                LicenseReconciled::dispatch($reconciled);
            }

            /** @var PlanTransition $fresh */
            $fresh = $transition->fresh();
            /** @var License $newAnchor */
            $newAnchor = $fresh->newAnchorLicense;
            /** @var License $oldAnchorFresh */
            $oldAnchorFresh = $anchor->fresh();
            PlanTransitionApplied::dispatch($fresh, $oldAnchorFresh, $newAnchor);
        } catch (TransitionAlreadyResolved $e) {
            // Resolved by a concurrent process: leave the recorded outcome untouched.
            throw $e;
        } catch (\Throwable $e) {
            $transition->update([
                'status' => PlanTransitionStatus::Failed->value,
                'failure_reason' => $this->failureReasonFor($e),
            ]);
            PlanTransitionFailed::dispatch($transition->fresh(), $e);
            throw $e;
        }
    }

    /**
     * Aligns the license counters with its open usages. Must run inside a
     * transaction; the caller is responsible for dispatching LicenseReconciled
     * after commit.
     */
    private function syncLicenseCounters(License $license): void
    {
        $locked = EntitlementModels::license()::query()
            ->whereKey($license->getKey())
            ->lockForUpdate()
            ->firstOrFail();

        $open = (int) $locked->usages()->open()->sum('amount');

        $locked->update([
            'slot_used' => $open,
            'last_checked_at' => now(),
        ]);
    }

    /**
     * @param  array<int, int>  $quantityOverrides
     */
    private function validateTransition(
        License $anchor,
        Plan $newPlan,
        array $quantityOverrides,
        bool $skipAnchorActiveCheck = false,
    ): void {
        $this->assertValidQuantityOverrides($quantityOverrides);

        if ($anchor->parent_id !== null) {
            throw AnchorNotActiveForTransition::notAnchor($anchor->id);
        }

        if (! $skipAnchorActiveCheck && $anchor->ends_at !== null && $anchor->ends_at->lessThanOrEqualTo(now())) {
            throw AnchorNotActiveForTransition::expired($anchor->id);
        }

        $newPlan->loadMissing(['items', 'category']);

        if ($newPlan->items->isEmpty()) {
            throw IncompatiblePlanTransition::emptyPlan();
        }

        $newItemsByType = $newPlan->items->keyBy(fn (PlanItem $i) => $i->type->value);

        $groupLicenses = EntitlementModels::license()::query()
            ->where('id', $anchor->id)
            ->orWhere('parent_id', $anchor->id)
            ->get();

        if ($newPlan->id === $anchor->plan_id && $this->isNoOpChange($groupLicenses, $newPlan, $quantityOverrides)) {
            throw NoOpPlanTransition::make();
        }

        $groupLicenseIds = $groupLicenses->pluck('id');

        $openUsageLicenseIds = EntitlementModels::licenseUsage()::query()
            ->whereIn('license_id', $groupLicenseIds)
            ->open()
            ->pluck('license_id')
            ->unique();

        $openUsageTypes = $groupLicenses
            ->whereIn('id', $openUsageLicenseIds->all())
            ->map(fn (License $l): EntitlementType => $l->type)
            ->unique(fn (EntitlementType $t): string => (string) $t->value);

        foreach ($openUsageTypes as $type) {
            if (! $newItemsByType->has($type->value)) {
                throw IncompatiblePlanTransition::forType($type);
            }
        }

        $usedByType = $groupLicenses
            ->groupBy(fn (License $l) => $l->type->value)
            ->map(function (Collection $licenses) use ($anchor): int {
                /** @var License $first */
                $first = $licenses->first();

                if ($first->type->strategy() instanceof ComputedStrategy) {
                    return $this->registeredComputedUsage($anchor->subscriber, $first->type);
                }

                return (int) $licenses->sum('slot_used');
            });

        foreach ($usedByType as $type => $used) {
            if (! $newItemsByType->has($type)) {
                continue;
            }

            /** @var PlanItem $item */
            $item = $newItemsByType->get($type);
            $capacity = $this->effectiveQuantity($item, $quantityOverrides);

            if ($used > $capacity) {
                throw InsufficientCapacityForTransition::forType($item->type, $used, $capacity);
            }
        }

        $this->assertCategoryExclusivity(
            $anchor->subscriber_type,
            $anchor->subscriber_id,
            $newPlan,
            excludeAnchorId: $anchor->id,
        );
    }

    /**
     * @param  Collection<int, License>  $groupLicenses
     * @param  array<int, int>  $quantityOverrides
     */
    private function isNoOpChange(Collection $groupLicenses, Plan $newPlan, array $quantityOverrides): bool
    {
        $currentByType = $groupLicenses
            ->groupBy(fn (License $l) => $l->type->value)
            ->map(fn ($licenses) => (int) $licenses->sum('slot_total'));

        $newByType = $newPlan->items->mapWithKeys(fn (PlanItem $item): array => [
            $item->type->value => $this->effectiveQuantity($item, $quantityOverrides),
        ]);

        if ($currentByType->keys()->sort()->values()->all() !== $newByType->keys()->sort()->values()->all()) {
            return false;
        }

        foreach ($newByType as $type => $value) {
            if (($currentByType[$type] ?? null) !== $value) {
                return false;
            }
        }

        return true;
    }

    private function assertCategoryExclusivity(
        string $subscriberType,
        int|string $subscriberId,
        Plan $plan,
        ?int $excludeAnchorId = null,
    ): void {
        $category = $plan->category;

        if ($category === null || $category->allows_multiple_active_plans) {
            return;
        }

        // Serializes concurrent check+insert on the category row; the lock is
        // only effective when called inside a transaction (assignPlan, applyTransition).
        /** @var PlanCategory|null $locked */
        $locked = EntitlementModels::planCategory()::query()
            ->whereKey($category->getKey())
            ->lockForUpdate()
            ->first();

        if ($locked === null || $locked->allows_multiple_active_plans) {
            return;
        }

        $conflict = EntitlementModels::license()::query()
            ->where('subscriber_type', $subscriberType)
            ->where('subscriber_id', $subscriberId)
            ->whereNull('parent_id')
            ->when($excludeAnchorId !== null, fn ($q) => $q->where('id', '!=', $excludeAnchorId))
            ->whereHas('plan', fn ($q) => $q->where('plan_category_id', $category->id))
            ->where(function ($q): void {
                $q->whereNull('ends_at')->orWhere('ends_at', '>', now());
            })
            ->exists();

        if ($conflict) {
            throw PlanCategoryExclusivityViolation::forCategory($category->id);
        }
    }

    private function strategyFor(LicenseUsage $usage): EntitlementStrategy
    {
        return $usage->license->type->strategy();
    }

    /** @param array<int, int> $quantityOverrides */
    private function effectiveQuantity(PlanItem $item, array $quantityOverrides): int
    {
        if ($item->type->strategy() instanceof BooleanStrategy) {
            return min(1, (int) $item->quantity);
        }

        if ($item->is_flexible && isset($quantityOverrides[$item->id])) {
            return (int) $quantityOverrides[$item->id];
        }

        return (int) $item->quantity;
    }

    private function computedUsage(Model $subscriber, EntitlementType $type): int
    {
        $resolver = $this->computedUsageResolvers[$this->resolverKey($type)] ?? null;

        if ($resolver === null) {
            throw ComputedUsageResolverException::missing($type);
        }

        $usage = $resolver($subscriber);

        if (! is_int($usage) || $usage < 0) {
            throw ComputedUsageResolverException::invalidResult($type);
        }

        return $usage;
    }

    /**
     * Computed usage for validation purposes: when no resolver is registered
     * the real usage is unknowable, so the capacity check is skipped.
     */
    private function registeredComputedUsage(Model $subscriber, EntitlementType $type): int
    {
        if (! isset($this->computedUsageResolvers[$this->resolverKey($type)])) {
            return 0;
        }

        return $this->computedUsage($subscriber, $type);
    }

    private function resolverKey(EntitlementType $type): string
    {
        return $type::class.'::'.(string) $type->value;
    }

    /**
     * @param  array<int, int>  $quantityOverrides
     */
    private function assertValidQuantityOverrides(array $quantityOverrides): void
    {
        foreach ($quantityOverrides as $itemId => $quantity) {
            if ((int) $quantity <= 0) {
                throw new \InvalidArgumentException("Quantity override for plan item [{$itemId}] must be greater than zero.");
            }
        }
    }

    /**
     * Domain exception messages are user-safe; anything else may carry
     * internals (SQL, file paths), so it is logged and replaced.
     */
    private function failureReasonFor(\Throwable $e): string
    {
        if (str_starts_with($e::class, __NAMESPACE__.'\\Exceptions\\')) {
            return $e->getMessage();
        }

        Log::error('Plan transition failed with an unexpected error.', ['exception' => $e]);

        return (string) __('The plan change failed due to an unexpected error.');
    }

    /**
     * @param  array<int, int>  $quantityOverrides
     */
    private function createLicenseFromItem(
        Model $subscriber,
        Plan $plan,
        PlanItem $item,
        CarbonInterface $startsAt,
        ?CarbonInterface $endsAt,
        ?int $parentId,
        array $quantityOverrides,
    ): License {
        $slotTotal = $this->effectiveQuantity($item, $quantityOverrides);

        return EntitlementModels::license()::query()->create([
            'subscriber_type' => $subscriber->getMorphClass(),
            'subscriber_id' => $subscriber->getKey(),
            'plan_id' => $plan->id,
            'parent_id' => $parentId,
            'type' => $item->type->value,
            'slot_total' => $slotTotal,
            'slot_used' => 0,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ]);
    }
}
