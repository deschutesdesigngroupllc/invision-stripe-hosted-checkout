<?php

namespace IPS\stripe\extensions\nexus\Gateway;

use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use IPS\DateTime;
use IPS\Helpers\Form;
use IPS\Helpers\Form\Text;
use IPS\Http\Url;
use IPS\Member;
use IPS\nexus\Customer;
use IPS\nexus\Customer\CreditCard;
use IPS\nexus\Gateway;
use IPS\nexus\Invoice;
use IPS\nexus\Money;
use IPS\nexus\Transaction;
use IPS\Request;
use IPS\stripe\Customer as StripeCustomer;
use IPS\stripe\Gateway as BaseGateway;
use IPS\stripe\Stripe;
use LogicException;
use Stripe\Checkout\Session;
use Stripe\Exception\ApiErrorException;
use Stripe\PaymentIntent;
use Stripe\PaymentMethod;

use function defined;

if (! defined('\IPS\SUITE_UNIQUE_KEY')) {
    header(($_SERVER['SERVER_PROTOCOL'] ?? 'HTTP/1.0').' 403 Forbidden');
    exit;
}

class StripeHostedCheckout extends Gateway
{
    public static string $gatewayKey = 'StripeHostedCheckout';

    const SUPPORTS_AUTOPAY = true;

    const SUPPORTS_REFUNDS = true;

    const SUPPORTS_PARTIAL_REFUNDS = true;

    public static array $webhookEvents = [
        'customer.updated',
        'customer.deleted',
        'payment_method.attached',
        'charge.succeeded',
        'charge.failed',
        'charge.refunded',
        'charge.dispute.created',
        'charge.dispute.closed',
    ];

    /**
     * @throws LogicException
     * @throws ApiErrorException
     */
    public function capture(Transaction $transaction): void
    {
        $member = $transaction->member;

        $customer = StripeCustomer::firstOrCreate($member);

        $metadata = [
            'Invoice ID' => $transaction->invoice->id,
            'Customer ID' => $member->member_id,
            'Customer Email' => $member->email,
            'IP Address' => Request::i()->ipAddress(),
            'Payment Method ID' => $this->id,
            'Transaction ID' => $transaction->id,
        ];

        $amount = $transaction->invoice->amountToPay();

        try {
            $session = Stripe::factory($this)->checkout->sessions->create([
                'line_items' => [
                    [
                        'quantity' => 1,
                        'price_data' => [
                            'currency' => $amount->currency,
                            'unit_amount' => BaseGateway::amountToCents($amount),
                            'product_data' => [
                                'name' => $transaction->invoice->title ?? 'Invoice #'.$transaction->invoice->id,
                            ],
                        ],
                    ],
                ],
                'billing_address_collection' => Session::BILLING_ADDRESS_COLLECTION_REQUIRED,
                'phone_number_collection' => [
                    'enabled' => true,
                ],
                'customer_update' => [
                    'address' => 'auto',
                ],
                'metadata' => $metadata,
                'payment_intent_data' => [
                    'metadata' => $metadata,
                    'setup_future_usage' => PaymentIntent::SETUP_FUTURE_USAGE_OFF_SESSION,
                ],
                'mode' => Session::MODE_PAYMENT,
                'customer' => $customer->stripe_id,
                'success_url' => $transaction->invoice->checkoutUrl()->__toString(),
                'cancel_url' => $transaction->invoice->checkoutUrl()->__toString(),
            ]);

            header('Location: '.$session->url);
            exit;
        } catch (Exception $e) {
            throw new LogicException($e->getMessage());
        }
    }

    /**
     * @throws ApiErrorException
     */
    public function auth(Transaction $transaction, array|CreditCard $values, ?\IPS\nexus\Fraud\MaxMind\Request $maxMind = null, array $recurrings = [], ?string $source = null): DateTime|array|null
    {
        if (! in_array($source, ['manual', 'renewal'])) {
            return null;
        }

        $member = $transaction->member;

        $customer = StripeCustomer::firstOrCreate($member);

        $paymentScreenValue = data_get($values, 'stripehostedcheckout_no_payment_methods_form');

        if ($paymentScreenValue === 'no_payment_methods') {
            throw new LogicException('No payment methods available for the customer.');
        }

        $paymentMethod = data_get($values, 'stripehostedcheckout_payment_method')
            ?? $customer->payment_method_id
            ?? $customer->defaultPaymentMethod()
            ?? Collection::wrap($customer->paymentMethods()->data)->first();

        if (blank($paymentMethod)) {
            return null;
        }

        if ($paymentMethod instanceof PaymentMethod) {
            $paymentMethod = $paymentMethod->id;
        }

        $transaction->status = Transaction::STATUS_PENDING;
        $transaction->save();

        $maxMind?->setTransactionType('creditcard');

        $metadata = [
            'Invoice ID' => $transaction->invoice->id,
            'Customer ID' => $member->member_id,
            'Customer Email' => $member->email,
            'IP Address' => Request::i()->ipAddress(),
            'Payment Method ID' => $this->id,
            'Transaction ID' => $transaction->id,
        ];

        try {
            $paymentIntent = Stripe::factory($this)->paymentIntents->create([
                'payment_method' => $paymentMethod,
                'amount' => BaseGateway::amountToCents($transaction->invoice->amountToPay()),
                'currency' => $transaction->invoice->currency,
                'customer' => $customer->stripe_id,
                'metadata' => $metadata,
                'confirm' => true,
                'off_session' => true,
            ]);

            $transaction->gw_id = $paymentIntent->id;
            $transaction->save();

            $transaction->member->log('transaction', [
                'type' => 'paid',
                'status' => Transaction::STATUS_PAID,
                'id' => $transaction->id,
                'invoice_id' => $transaction->invoice->id,
                'invoice_title' => $transaction->invoice->title,
                'automatic' => $source === 'renewal',
            ], false);
        } catch (Exception $e) {
            $transaction->status = Transaction::STATUS_REFUSED;
            $extra = $transaction->extra;
            $extra['history'][] = ['s' => Transaction::STATUS_REFUSED, 'noteRaw' => $e->getMessage()];
            $transaction->extra = $extra;
            $transaction->save();

            $transaction->member->log('transaction', [
                'type' => 'paid',
                'status' => Transaction::STATUS_REFUSED,
                'id' => $transaction->id,
                'invoice_id' => $transaction->invoice->id,
                'invoice_title' => $transaction->invoice->title,
                'automatic' => $source === 'renewal',
            ], false);

            throw new LogicException($e->getMessage());
        }

        if ($source === 'renewal') {
            return null;
        }

        return [];
    }

    /**
     * @throws ApiErrorException
     */
    public function autopay(Invoice $invoice): array
    {
        $customer = StripeCustomer::firstOrCreate($invoice->member);

        if (blank($customer)) {
            return [];
        }

        $transaction = new Transaction;
        $transaction->member = $invoice->member;
        $transaction->invoice = $invoice;
        $transaction->method = $this;
        $transaction->amount = $invoice->amountToPay();
        $transaction->currency = $invoice->amountToPay()->currency;
        $transaction->extra = ['automatic' => true];

        try {
            $this->auth($transaction, [], null, [], 'renewal');
        } catch (Exception $e) {
        }

        return [$transaction];
    }

    public function refund(Transaction $transaction, mixed $amount = null, ?string $reason = null): mixed
    {
        return $this->parentGateway()->refund($transaction, $amount, $reason);
    }

    public static function refundReasons(): array
    {
        return Gateway\Stripe::refundReasons();
    }

    public function settings(Form $form): void
    {
        $settings = json_decode($this->settings ?? '', true);

        $form->addHeader('stripe_keys');
        $form->addMessage('stripe_keys_blurb');
        $form->add(new Text('stripehostedcheckout_publishable_key', data_get($settings, 'publishable_key'), true));
        $form->add(new Text('stripehostedcheckout_secret_key', data_get($settings, 'secret_key'), true));

        $form->addHeader('stripe_webhook');
        $form->addMessage('stripe_webhook_blurb');
        Member::loggedIn()->language()->words['stripe_webhook_blurb'] = sprintf(Member::loggedIn()->language()->get('stripe_webhook_blurb'),
            (string) Url::internal('applications/stripe/interface/stripe/webhook.php', 'interface'),
            Member::loggedIn()->language()->formatList(StripeHostedCheckout::$webhookEvents));
        $form->add(new Text('stripehostedcheckout_webhook_secret', data_get($settings, 'webhook_secret'), true));
    }

    public function testSettings(array $settings = []): array
    {
        if (\IPS\IN_DEV) {
            return $settings;
        }

        $this->parentGateway($settings)->testSettings($settings);

        return $settings;
    }

    /**
     * @throws ApiErrorException
     */
    public function paymentScreen(Invoice $invoice, Money $amount, ?Customer $member = null, array $recurrings = [], string $type = 'checkout'): array
    {
        if ($type !== 'admin') {
            return [];
        }

        $customer = StripeCustomer::firstOrCreate($invoice->member);

        if (blank($customer)) {
            throw new LogicException('Customer does not exist.');
        }

        $paymentMethods = Collection::wrap($customer->paymentMethods()?->data)->mapWithKeys(function (PaymentMethod $paymentMethod) use ($customer) {
            return $this->mapPaymentMethod(
                paymentMethod: $paymentMethod,
                isDefault: $paymentMethod->id === $customer->payment_method_id
            );
        })->toArray();

        if (blank($paymentMethods)) {
            return [
                new Form\Radio('stripehostedcheckout_no_payment_methods_form', null, true, [
                    'options' => [
                        'no_payment_methods' => Member::loggedIn()->language()->get('stripehostedcheckout_no_payment_methods'),
                    ],
                ]),
            ];
        }

        return [
            new Form\Radio('stripehostedcheckout_payment_method', null, true, [
                'options' => $paymentMethods,
            ]),
        ];
    }

    public function gatewayUrl(Transaction $transaction): ?Url
    {
        if (blank($transaction->gw_id)) {
            return null;
        }

        if (\IPS\IN_DEV) {
            return Url::external("https://dashboard.stripe.com/test/payments/$transaction->gw_id");
        }

        return Url::external("https://dashboard.stripe.com/payments/$transaction->gw_id");
    }

    public function disputeData(Transaction $transaction, string|array $ref): string
    {
        return '';
    }

    public function canAdminCharge(Customer $customer): bool
    {
        return true;
    }

    public function canStoreCards(bool $adminCreatableOnly = false): bool
    {
        return false;
    }

    private function mapPaymentMethod(PaymentMethod $paymentMethod, bool $isDefault = false): array
    {
        $label = Str::of(match ($paymentMethod->type) {
            'blik' => 'BLIK',
            'cashapp' => 'Cash App',
            'eps' => 'EPS',
            'fpx' => 'FPX',
            'grabpay' => 'GrabPay',
            'ideal' => 'iDEAL',
            'mobilepay' => 'MobilePay',
            'oxxo' => 'OXXO',
            'payco' => 'PAYCO',
            'paynow' => 'Pay Now',
            'paypal' => 'PayPal',
            'promptpay' => 'PromptPay',
            'twint' => 'TWINT',
            'us_bank_account' => 'ACH Direct Deposit',
            'wechat_pay' => 'WeChat Pay',
            default => $paymentMethod->type,
        })
            ->replace('_', ' ')
            ->title()
            ->when(filled($paymentMethod->card), fn ($str) => $str->append(sprintf(': %s: **** **** **** %s - Exp: %s', Str::ucfirst($paymentMethod->card->brand), $paymentMethod->card->last4, $paymentMethod->card->exp_month.'/'.$paymentMethod->card->exp_year)))
            ->when(filled($paymentMethod->billing_details), fn ($str) => $str->append(sprintf(': %s', $paymentMethod->billing_details->email)))
            ->when($isDefault, fn ($str) => $str->append(' - Default'));

        return [$paymentMethod->id => $label];
    }

    private function parentGateway(?array $settings = null): Gateway\Stripe
    {
        $settings ??= json_decode($this->settings ?? '', true);

        $parent = new Gateway\Stripe;
        $parent->settings = json_encode([
            'secret_key' => data_get($settings, 'secret_key'),
            'publishable_key' => data_get($settings, 'publishable_key'),
        ]);

        return $parent;
    }
}
