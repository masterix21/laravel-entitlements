<?php

declare(strict_types=1);

namespace LucaLongo\LaravelEntitlements\Strategies;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LucaLongo\LaravelEntitlements\Contracts\EntitlementStrategy;
use LucaLongo\LaravelEntitlements\Contracts\EntitlementType;
use LucaLongo\LaravelEntitlements\Enums\LicenseUsageStatus;
use LucaLongo\LaravelEntitlements\Events\LicenseConsumed;
use LucaLongo\LaravelEntitlements\Events\LicenseReleased;
use LucaLongo\LaravelEntitlements\Exceptions\NoEntitlementAvailableException;
use LucaLongo\LaravelEntitlements\Models\License;
use LucaLongo\LaravelEntitlements\Models\LicenseUsage;
use LucaLongo\LaravelEntitlements\Support\EntitlementModels;

final class PoolStrategy implements EntitlementStrategy
{
    public function consume(Model $subscriber, EntitlementType $type, Model $subject, int $amount = 1): LicenseUsage
    {
        if ($amount <= 0) {
            throw new \InvalidArgumentException('Amount must be greater than zero.');
        }

        /** @var array<int, LicenseUsage> $created */
        $created = DB::transaction(function () use ($subscriber, $type, $subject, $amount): array {
            $licenses = EntitlementModels::license()::query()
                ->where('subscriber_type', $subscriber->getMorphClass())
                ->where('subscriber_id', $subscriber->getKey())
                ->valid()
                ->ofType($type)
                ->whereColumn('slot_used', '<', 'slot_total')
                ->orderByRaw('ends_at IS NULL, ends_at ASC')
                ->lockForUpdate()
                ->get();

            $available = $licenses->sum(fn (License $license): int => $license->remaining);

            if ($available < $amount) {
                throw NoEntitlementAvailableException::forSubscriber($subscriber, $type, $amount);
            }

            $remaining = $amount;
            $created = [];

            foreach ($licenses as $license) {
                if ($remaining <= 0) {
                    break;
                }

                $take = min($remaining, $license->remaining);

                if ($take <= 0) {
                    continue;
                }

                $created[] = EntitlementModels::licenseUsage()::query()->create([
                    'license_id' => $license->getKey(),
                    'subject_type' => $subject->getMorphClass(),
                    'subject_id' => $subject->getKey(),
                    'amount' => $take,
                    'status' => LicenseUsageStatus::Active,
                ]);

                $license->increment('slot_used', $take);
                $remaining -= $take;
            }

            if ($created === []) {
                throw NoEntitlementAvailableException::forSubscriber($subscriber, $type, $amount);
            }

            return $created;
        });

        foreach ($created as $usage) {
            LicenseConsumed::dispatch($usage);
        }

        return $created[0];
    }

    public function requestRelease(LicenseUsage $usage): void
    {
        $this->forceRelease($usage);
    }

    public function confirmRelease(LicenseUsage $usage): void
    {
        $this->forceRelease($usage);
    }

    public function forceRelease(LicenseUsage $usage): void
    {
        if ($usage->status === LicenseUsageStatus::Released) {
            return;
        }

        $released = DB::transaction(function () use ($usage): bool {
            $locked = EntitlementModels::licenseUsage()::query()
                ->whereKey($usage->getKey())
                ->lockForUpdate()
                ->first();

            if ($locked === null) {
                return false;
            }

            if ($locked->status === LicenseUsageStatus::Released) {
                return false;
            }

            $locked->update(['status' => LicenseUsageStatus::Released]);

            $affected = EntitlementModels::license()::query()
                ->whereKey($locked->license_id)
                ->where('slot_used', '>=', $locked->amount)
                ->decrement('slot_used', $locked->amount);

            if ($affected === 0) {
                Log::warning('Slot decrement skipped on release: license counters out of sync, reconcile needed.', [
                    'license_id' => $locked->license_id,
                    'license_usage_id' => $locked->getKey(),
                ]);
            }

            return true;
        });

        if (! $released) {
            return;
        }

        $usage->refresh();

        LicenseReleased::dispatch($usage);
    }

    public function supportsTwoPhaseRelease(): bool
    {
        return false;
    }
}
