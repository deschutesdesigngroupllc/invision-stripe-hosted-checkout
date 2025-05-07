<?php

namespace IPS\stripe\extensions\core\FrontNavigation;

use DateInterval;
use IPS\Application\Module;
use IPS\core\FrontNavigation\FrontNavigationAbstract;
use IPS\Data\Cache;
use IPS\DateTime;
use IPS\Http\Url;
use IPS\Member;
use IPS\stripe\Customer;
use IPS\stripe\Stripe;
use OutOfRangeException;
use Stripe\Exception\ApiErrorException;

use function defined;

if (! defined('\IPS\SUITE_UNIQUE_KEY')) {
    header(($_SERVER['SERVER_PROTOCOL'] ?? 'HTTP/1.0').' 403 Forbidden');
    exit;
}

class CustomerPortal extends FrontNavigationAbstract
{
    public static function typeTitle(): string
    {
        return Member::loggedIn()->language()->addToStack('stripehostedcheckout_billing_portal');
    }

    public function canAccessContent(): bool
    {
        return Member::loggedIn()->member_id and Member::loggedIn()->canAccessModule(Module::get('nexus', 'clients'));
    }

    public function title(): string
    {
        return Member::loggedIn()->language()->addToStack('stripehostedcheckout_billing_portal');
    }

    /**
     * @throws ApiErrorException
     */
    public function link(): Url|string|null
    {
        $customer = Customer::firstOrCreate(Member::loggedIn());

        if (blank($customer)) {
            return null;
        }

        $cacheKey = "{$customer->id}_billing_portal_url";

        try {
            $billingPortal = Cache::i()->getWithExpire($cacheKey, true);
        } catch (OutOfRangeException $e) {
            $billingPortal = Stripe::factory()->billingPortal->sessions->create([
                'customer' => $customer->stripe_id,
                'return_url' => Url::internal('', 'front')->__toString(),
            ])->url;

            Cache::i()->storeWithExpire(
                key: $cacheKey,
                value: $billingPortal,
                expire: DateTime::create()->add(new DateInterval('PT5M')),
                fallback: true
            );
        }

        return Url::external($billingPortal);
    }

    public function active(): bool
    {
        return false;
    }
}
