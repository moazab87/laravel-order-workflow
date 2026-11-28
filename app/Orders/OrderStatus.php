<?php

namespace App\Orders;

enum OrderStatus: string
{
    case Pending = 'pending';
    case Confirmed = 'confirmed';
    case Cancelled = 'cancelled';

    public function canTransitionTo(self $target): bool
    {
        return match ($this) {
            self::Pending => $target === self::Confirmed || $target === self::Cancelled,
            self::Confirmed => $target === self::Cancelled,
            self::Cancelled => false,
        };
    }
}
