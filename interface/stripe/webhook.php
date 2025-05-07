<?php

use Illuminate\Http\Request;
use IPS\core\AdminNotification;
use IPS\Db;
use IPS\nexus\Invoice;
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
    protected ?Transaction $transaction = null;

    public function __construct(protected Request $request)
    {
        $this->authenticateRequest();
        $this->findTransaction();
    }

    /**
     * @throws Exception
     */
    public function handle(): void
    {
        $event = $this->request->json('type');

        match ($event) {
            'customer.updated' => $this->customerUpdated(),
            'customer.deleted' => $this->customerDeleted(),
            'payment_method.attached' => $this->paymentMethodAttached(),
            'charge.succeeded' => $this->chargeSucceeded(),
            'charge.failed' => $this->chargeFailed(),
            'charge.refunded' => $this->chargeRefunded(),
            'charge.dispute.created' => $this->chargeDisputeCreated(),
            'charge.dispute.closed' => $this->chargeDisputeClosed(),
            default => null
        };
    }

    private function findTransaction(): void
    {
        if (blank($this->transaction) && filled($metaTransactionId = $this->request->json('data.object.metadata.Transaction ID'))) {
            try {
                $this->transaction = Transaction::load($metaTransactionId);
            } catch (OutOfRangeException $e) {
            }
        }

        if (blank($this->transaction) && filled($paymentIntentId = $this->request->json('data.object.payment_intent'))) {
            try {
                $this->transaction = Transaction::constructFromData(Db::i()->select('*', 'nexus_transactions', ['t_gw_id=?', $paymentIntentId])->first());
            } catch (UnderflowException $e) {
            }
        }
    }

    protected function chargeDisputeCreated(): void
    {
        if (blank($this->transaction)) {
            return;
        }

        $extra = $this->transaction->extra ?? [];
        $extra['history'][] = [
            's' => Transaction::STATUS_DISPUTED,
            'on' => $this->request->json('data.object.created'),
            'ref' => $this->request->json('data.object.id'),
        ];

        $this->transaction->extra = $extra;
        $this->transaction->status = Transaction::STATUS_DISPUTED;
        $this->transaction->save();

        $this->transaction->invoice->markUnpaid(Invoice::STATUS_CANCELED);

        AdminNotification::send('nexus', 'Transaction', Transaction::STATUS_DISPUTED, true, $this->transaction);
    }

    protected function chargeDisputeClosed(): void
    {
        if (blank($this->transaction)) {
            return;
        }

        $status = $this->request->json('data.object.status');

        if ($status === 'lost') {
            $extra = $this->transaction->extra ?? [];
            $extra['history'][] = [
                's' => Transaction::STATUS_REFUNDED,
                'on' => $this->request->json('data.object.created'),
                'ref' => $this->request->json('data.object.id'),
            ];

            $this->transaction->extra = $extra;
            $this->transaction->status = Transaction::STATUS_REFUNDED;
            $this->transaction->save();
        }

        if (in_array($status, ['won', 'warning_closed'])) {
            $extra = $this->transaction->extra ?? [];
            $extra['history'][] = [
                's' => Transaction::STATUS_PAID,
                'on' => $this->request->json('data.object.created'),
                'ref' => $this->request->json('data.object.id'),
            ];

            $this->transaction->extra = $extra;
            $this->transaction->status = Transaction::STATUS_PAID;
            $this->transaction->save();
        }
    }

    protected function customerUpdated(): void
    {
        $customerId = $this->request->json('data.object.id');

        if (blank($customerId)) {
            return;
        }

        try {
            $customer = Customer::load($customerId, 'stripe_id');
        } catch (OutOfRangeException $e) {
            $customer = new Customer;
            $customer->stripe_id = $customerId;
            $customer->save();
        }

        if (blank($customer)) {
            return;
        }

        try {
            $customer->updateDefaultPaymentMethod();
        } catch (Exception $ex) {
        }
    }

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
        }
    }

    protected function paymentMethodAttached(): void
    {
        $customerId = $this->request->json('data.object.customer');

        if (blank($customerId)) {
            return;
        }

        try {
            $customer = Customer::load($customerId, 'stripe_id');
        } catch (OutOfRangeException $e) {
            $customer = new Customer;
            $customer->stripe_id = $customerId;
            $customer->save();
        }

        if (blank($customer)) {
            return;
        }

        try {
            $customer->updateDefaultPaymentMethod();
        } catch (Exception $ex) {
        }
    }

    protected function chargeFailed(): void
    {
        if (blank($this->transaction)) {
            return;
        }

        $this->transaction->gw_id = $this->request->json('data.object.payment_intent');
        $this->transaction->status = Transaction::STATUS_REFUSED;
        $this->transaction->save();
        $this->transaction->sendNotification();
    }

    protected function chargeRefunded(): void
    {
        if (blank($this->transaction)) {
            return;
        }

        $amountCaptured = $this->request->json('data.object.amount_captured');
        $amountRefunded = $this->request->json('data.object.amount_refunded');

        $this->transaction->gw_id = $this->request->json('data.object.payment_intent');

        $extra = $this->transaction->extra ?? [];
        if (! in_array($this->transaction->status, [Transaction::STATUS_REFUNDED, Transaction::STATUS_PART_REFUNDED])) {
            $this->transaction->status = match (true) {
                $amountCaptured === $amountRefunded => Transaction::STATUS_REFUNDED,
                default => Transaction::STATUS_PART_REFUNDED,
            };

            $extra['history'][] = [
                's' => $this->transaction->status,
                'to' => 'gateway',
            ];
        }

        if ($this->transaction->invoice->status === Invoice::STATUS_PAID) {
            $this->transaction->invoice->status = Invoice::STATUS_CANCELED;
            $this->transaction->invoice->save();
        }

        $this->transaction->extra = $extra;
        $this->transaction->save();

        $this->transaction->sendNotification();
    }

    protected function chargeSucceeded(): void
    {
        if (blank($this->transaction)) {
            return;
        }

        $this->transaction->gw_id = $this->request->json('data.object.payment_intent');
        $this->transaction->approve();
        $this->transaction->sendNotification();
    }

    protected function authenticateRequest(): void
    {
        if ($this->request->getMethod() !== 'POST') {
            Output::i()->json([
                'error' => 'Method Not Allowed',
                'message' => 'This webhook endpoint only supports POST requests.',
            ], 405);
        }

        if (\IPS\IN_DEV) {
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
    $handler->handle();
    Output::i()->json([
        'status' => 'Success',
        'message' => 'Webhook handled successfully.',
    ]);
} catch (Exception $e) {
    Output::i()->json([
        'status' => 'Error',
        'message' => $e->getMessage(),
    ], 500);
}
