<?php

declare(strict_types=1);

namespace LucaLongo\LaravelEntitlements\Exceptions;

use LucaLongo\LaravelEntitlements\Contracts\EntitlementType;
use LucaLongo\LaravelEntitlements\Support\EntitlementTypeLabel;
use RuntimeException;

final class InsufficientCapacityForTransition extends RuntimeException
{
    public static function forType(EntitlementType $type, int $used, int $available): self
    {
        return new self((string) __('The selected plan offers :available “:type” but :used are already in use.', [
            'type' => EntitlementTypeLabel::resolve($type),
            'used' => $used,
            'available' => $available,
        ]));
    }
}
