<?php

namespace IPS\stripe;

use Illuminate\Support\Collection;
use IPS\Math\Number;
use IPS\nexus\Gateway;
use IPS\nexus\Invoice;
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

    public static function mapInvoiceToStripeLineItems(Invoice $invoice): array
    {
        return Collection::wrap(iterator_to_array($invoice->items))->map(function (Invoice\Item $item) {
            return [
                'quantity' => $item->quantity,
                'price_data' => [
                    'currency' => $item->price->currency,
                    'unit_amount' => Stripe::amountToCents(Stripe::invoiceItemSubtotal($item)),
                    'tax_behavior' => filled($item->tax) ? 'exclusive' : 'inclusive',
                    'product_data' => [
                        'name' => $item->name,
                    ],
                ],
            ];
        })->toArray();
    }

    public static function amountToCents(Number $value): string
    {
        $value = $value->multiply(new Number(100));

        return (string) $value->round(0);
    }

    public static function invoiceItemSubtotal(Invoice\Item $item): Number
    {
        $value = $item->price->amount;

        if (filled($item->tax)) {
            $tax = $value->multiply(new Number($item->tax->rate()));
            $value = $value->add($tax);
        }

        return $value;
    }
}
