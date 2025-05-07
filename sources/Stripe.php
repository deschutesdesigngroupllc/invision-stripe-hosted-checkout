<?php

namespace IPS\stripe;

use Illuminate\Support\Collection;
use IPS\nexus\Gateway;
use IPS\stripe\extensions\nexus\Gateway\StripeHostedCheckout;
use LogicException;
use Stripe\StripeClient;

class Stripe
{
    public static function factory(?StripeHostedCheckout $gateway = null): StripeClient
    {
        $gateway ??= Stripe::gateway();

        if (blank($gateway)) {
            throw new LogicException('No Stripe gateway found.');
        }

        $settings = json_decode($gateway->settings ?? '', true);

        return new StripeClient(data_get($settings, 'secret_key') ?? []);
    }

    public static function gateway(): ?StripeHostedCheckout
    {
        return Collection::wrap(Gateway::roots(
            where: ['m_gateway=?', 'StripeHostedCheckout']
        ))->values()->first();
    }
}
