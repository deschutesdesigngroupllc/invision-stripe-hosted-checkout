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
use IPS\nexus\tasks\generateRenewalInvoices;
use IPS\nexus\Transaction;
use IPS\Request;
use IPS\stripe\Customer as StripeCustomer;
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
        'payment_intent.created',
        'payment_intent.succeeded',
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

        $payload = [
            'line_items' => [
                Stripe::mapInvoiceToStripeLineItems($transaction->invoice),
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
        ];

        $session = Stripe::factory($this)->checkout->sessions->create($payload);

        header('Location: '.$session->url);
        exit;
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
            throw new LogicException('No payment method found for the customer.');
        }

        if ($paymentMethod instanceof PaymentMethod) {
            $paymentMethod = $paymentMethod->id;
        }

        $transaction->status = Transaction::STATUS_PENDING;
        $transaction->save();

        $metadata = [
            'Invoice ID' => $transaction->invoice->id,
            'Customer ID' => $member->member_id,
            'Customer Email' => $member->email,
            'IP Address' => Request::i()->ipAddress(),
            'Payment Method ID' => $this->id,
            'Transaction ID' => $transaction->id,
        ];

        $paymentIntent = Stripe::factory($this)->paymentIntents->create([
            'payment_method' => $paymentMethod,
            'amount' => Stripe::amountToCents($transaction->invoice->amountToPay()->amount),
            'currency' => $transaction->invoice->currency,
            'customer' => $customer->stripe_id,
            'metadata' => $metadata,
            'confirm' => false,
            'automatic_payment_methods' => [
                'allow_redirects' => 'never',
                'enabled' => true,
            ],
        ]);

        $transaction->gw_id = $paymentIntent->id;
        $transaction->save();

        if ($paymentIntent->status === PaymentIntent::STATUS_REQUIRES_CONFIRMATION) {
            $paymentIntent->confirm();
        }

        if ($paymentIntent->status === PaymentIntent::STATUS_REQUIRES_ACTION) {
            $transaction->status = Transaction::STATUS_GATEWAY_PENDING;
            $transaction->save();

            throw new LogicException('The payment requires additional action to succeed.');
        }

        if ($paymentIntent->status !== PaymentIntent::STATUS_SUCCEEDED) {
            $transaction->status = Transaction::STATUS_REFUSED;
            $transaction->save();

            throw new LogicException('The payment capture attempt was not successful.');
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
            throw new LogicException('Customer does not exist.');
        }

        $transaction = new Transaction;
        $transaction->member = $invoice->member;
        $transaction->invoice = $invoice;
        $transaction->method = $this;
        $transaction->amount = $invoice->amountToPay();
        $transaction->currency = $invoice->amountToPay()->currency;
        $transaction->extra = ['automatic' => true];

        $this->auth($transaction, [], null, [], 'renewal');

        return [$transaction];
    }

    /**
     * @throws Exception
     */
    public function refund(Transaction $transaction, mixed $amount = null, ?string $reason = null): mixed
    {
        $settings = json_decode($this->settings ?? '', true);

        $parent = new Gateway\Stripe;
        $parent->settings = json_encode([
            'secret_key' => data_get($settings, 'secret_key'),
            'publishable_key' => data_get($settings, 'publishable_key'),
        ]);

        return $parent->refund($transaction, $amount, $reason);
    }

    public static function refundReasons(): array
    {
        $parent = new Gateway\Stripe;

        return $parent::refundReasons();
    }

    public function settings(Form $form): void
    {
        $task = new generateRenewalInvoices;
        $task->execute();

        $settings = json_decode($this->settings ?? '', true);

        $form->addHeader('stripe_keys');
        $form->addMessage('stripe_keys_blurb');
        $form->add(new Text('stripehostedcheckout_secret_key', data_get($settings, 'secret_key'), true));
        $form->add(new Text('stripehostedcheckout_publishable_key', data_get($settings, 'publishable_key'), true));

        $form->addHeader('stripe_webhook');
        $form->addMessage('stripe_webhook_blurb');
        Member::loggedIn()->language()->words['stripe_webhook_blurb'] = sprintf(Member::loggedIn()->language()->get('stripe_webhook_blurb'),
            (string) Url::internal('applications/stripe/interface/stripe/webhook.php', 'interface'),
            Member::loggedIn()->language()->formatList(StripeHostedCheckout::$webhookEvents));
        $form->add(new Text('stripehostedcheckout_webhook_secret', data_get($settings, 'webhook_secret'), true));
    }

    public function testSettings(array $settings = []): array
    {
        $parent = new Gateway\Stripe;
        $parent->settings = json_encode([
            'secret_key' => data_get($settings, 'secret_key'),
            'publishable_key' => data_get($settings, 'publishable_key'),
        ]);

        $parent->testSettings($settings);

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
            $label = Str::of(sprintf('%s **** **** **** %s - Exp: %s', Str::ucfirst($paymentMethod->card->brand), $paymentMethod->card->last4, $paymentMethod->card->exp_month.'/'.$paymentMethod->card->exp_year))
                ->when($paymentMethod->id === $customer->payment_method_id, function ($str) {
                    return $str->append(' - Default');
                });

            return [$paymentMethod->id => $label];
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

    public function canAdminCharge(Customer $customer): bool
    {
        return true;
    }

    public function canStoreCards(bool $adminCreatableOnly = false): bool
    {
        return false;
    }
}
