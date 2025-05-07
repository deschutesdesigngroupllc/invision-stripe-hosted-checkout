<?php

namespace IPS\stripe;

use Exception;
use IPS\Member;
use IPS\Node\Model;
use LogicException;
use Stripe\Collection;
use Stripe\Customer as StripeCustomer;
use Stripe\Exception\ApiErrorException;
use Stripe\PaymentMethod;

/**
 * @property int $member_id
 * @property string|null $stripe_id
 * @property string|null $payment_method_id
 */
class Customer extends Model
{
    public static ?string $databaseTable = 'stripe_customers';

    public static string $databaseColumnId = 'member_id';

    protected static array $databaseIdFields = ['member_id', 'stripe_id'];

    /**
     * @throws ApiErrorException
     */
    public static function firstOrCreate(Member $member): static
    {
        try {
            $customer = static::load($member->member_id, 'member_id');
        } catch (\OutOfRangeException $exception) {
            $stripe = Stripe::factory()->customers->create([
                'email' => $member->email,
                'name' => $member->name,
            ]);

            $customer = new static;
            $customer->member_id = $member->member_id;
            $customer->stripe_id = $stripe->id;
            $customer->save();
        } catch (Exception $exception) {
            throw new LogicException('Unable to load customer: '.$exception->getMessage());
        }

        return $customer;
    }

    /**
     * @throws ApiErrorException
     */
    public function asStripeCustomer(): ?StripeCustomer
    {
        if (blank($this->stripe_id)) {
            return null;
        }

        return Stripe::factory()->customers->retrieve(
            id: $this->stripe_id,
        );
    }

    /**
     * @throws ApiErrorException
     */
    public function defaultPaymentMethod(): ?PaymentMethod
    {
        if (blank($this->stripe_id)) {
            return null;
        }

        $customer = $this->asStripeCustomer();

        if (blank($customer)) {
            return null;
        }

        if (filled($defaultPaymentMethod = $customer->invoice_settings->default_payment_method)) {
            return Stripe::factory()->paymentMethods->retrieve(
                id: $defaultPaymentMethod,
            );
        }

        if (filled($defaultSource = $customer->default_source)) {
            return Stripe::factory()->paymentMethods->retrieve(
                id: $defaultSource,
            );
        }

        return null;
    }

    /**
     * @throws ApiErrorException
     */
    public function updateDefaultPaymentMethod(): self
    {
        if (blank($this->stripe_id)) {
            return $this;
        }

        $defaultPaymentMethod = $this->defaultPaymentMethod();

        if (blank($defaultPaymentMethod)) {
            $this->payment_method_id = null;
            $this->save();

            return $this;
        }

        $this->payment_method_id = $defaultPaymentMethod->id;
        $this->save();

        return $this;
    }

    /**
     * @throws ApiErrorException
     */
    public function paymentMethods(): ?Collection
    {
        if (blank($this->stripe_id)) {
            return null;
        }

        return Stripe::factory()->paymentMethods->all([
            'customer' => $this->stripe_id,
        ]);
    }
}
