<?php

declare(strict_types=1);

namespace LucaLongo\LaravelEntitlements\Exceptions;

use LucaLongo\LaravelEntitlements\Contracts\EntitlementType;
use LucaLongo\LaravelEntitlements\Support\EntitlementTypeLabel;
use RuntimeException;

final class IncompatiblePlanTransition extends RuntimeException
{
    public static function forType(EntitlementType $type): self
    {
        return new self((string) __('The selected plan does not include the “:type” feature you are currently using.', [
            'type' => EntitlementTypeLabel::resolve($type),
        ]));
    }

    public static function emptyPlan(): self
    {
        return new self((string) __('The selected plan has no resources configured.'));
    }
}
