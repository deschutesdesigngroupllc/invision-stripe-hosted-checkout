<?php

namespace IPS\stripe;

use IPS\nexus\Gateway\Stripe;
use IPS\nexus\Money;

class Gateway extends Stripe
{
    public static function amountToCents(Money $amount): string
    {
        return static::_amountAsCents($amount);
    }
}
