<?php

use Illuminate\Http\Request;
use IPS\nexus\Transaction;
use IPS\Output;
use IPS\Session\Front;
use IPS\stripe\Customer;
use IPS\stripe\Stripe;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;

require_once '../../../../init.php';
Front::i();

class WebhookHandler
{
    public function __construct(protected Request $request)
    {
        $this->authenticateRequest();
    }

    /**
     * @throws Exception
     */
    public function handle(): string
    {
        $event = $this->request->json('type');

        match ($event) {
            'customer.updated' => $this->customerUpdated(),
            'customer.deleted' => $this->customerDeleted(),
            'payment_method.attached' => $this->paymentMethodAttached(),
            'payment_intent.created' => $this->paymentIntentCreated(),
            'payment_intent.succeeded' => $this->paymentIntentSucceeded(),
            default => null
        };

        return 'Webhook event handled successfully.';
    }

    /**
     * @throws Exception
     */
    protected function customerUpdated(): void
    {
        $customerId = $this->request->json('data.object.id');

        if (blank($customerId)) {
            return;
        }

        try {
            $customer = Customer::load($customerId, 'stripe_id');
            $customer->updateDefaultPaymentMethod();
        } catch (OutOfRangeException $e) {
            throw new Exception('Customer not found.');
        }
    }

    /**
     * @throws Exception
     */
    protected function customerDeleted(): void
    {
        $customerId = $this->request->json('data.object.customer');

        if (blank($customerId)) {
            return;
        }

        try {
            $customer = Customer::load($customerId, 'stripe_id');
            $customer->delete();
        } catch (OutOfRangeException $e) {
            throw new Exception('Customer not found.');
        }
    }

    /**
     * @throws Exception
     */
    protected function paymentMethodAttached(): void
    {
        $customerId = $this->request->json('data.object.customer');

        if (blank($customerId)) {
            return;
        }

        try {
            $customer = Customer::load($customerId, 'stripe_id');
            $customer->updateDefaultPaymentMethod();
        } catch (OutOfRangeException $e) {
            throw new Exception('Customer not found.');
        }
    }

    /**
     * @throws Exception
     */
    protected function paymentIntentCreated(): void
    {
        $transactionId = $this->request->json('data.object.metadata.Transaction ID');

        if (blank($transactionId)) {
            return;
        }

        try {
            $transaction = Transaction::load($transactionId);
            $transaction->gw_id = $this->request->json('data.object.id');
            $transaction->save();
        } catch (OutOfRangeException $e) {
            throw new Exception('Transaction not found.');
        }
    }

    /**
     * @throws Exception
     */
    protected function paymentIntentSucceeded(): void
    {
        $transactionId = $this->request->json('data.object.metadata.Transaction ID');

        if (blank($transactionId)) {
            return;
        }

        try {
            $transaction = Transaction::load($transactionId);
            $transaction->approve();
            $transaction->sendNotification();
        } catch (OutOfRangeException $e) {
            throw new Exception('Transaction not found.');
        }
    }

    protected function authenticateRequest(): void
    {
        if ($this->request->getMethod() !== 'POST') {
            Output::i()->json([
                'error' => 'Method Not Allowed',
                'message' => 'This webhook endpoint only supports POST requests.',
            ], 405);
        }

        if (IN_DEV) {
            return;
        }

        try {
            $gateway = Stripe::gateway();

            $settings = json_decode($gateway->settings ?? '', true);

            Webhook::constructEvent(
                payload: $this->request->getContent(),
                sigHeader: $this->request->headers->get('Stripe-Signature') ?? '',
                secret: data_get($settings, 'webhook_secret') ?? ''
            );
        } catch (SignatureVerificationException $e) {
            Output::i()->json([
                'error' => 'Invalid Signature',
                'message' => $e->getMessage(),
            ], 403);
        }
    }
}

$handler = new WebhookHandler(
    request: Request::createFromGlobals()
);

try {
    $response = $handler->handle();
    Output::i()->json([
        'status' => 'Success',
        'message' => $response,
    ]);
} catch (Exception $e) {
    Output::i()->json([
        'status' => 'Error',
        'message' => $e->getMessage(),
    ], 500);
}
