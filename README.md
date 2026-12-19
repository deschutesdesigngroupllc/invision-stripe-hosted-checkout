# Stripe Hosted Checkout for Invision Community

Stripe Hosted Checkout adds a payment gateway to Invision Community Commerce that sends customers to a Stripe-hosted Checkout page to pay their invoices. Card details are collected by Stripe rather than on your site. The payment method is saved to the customer's Stripe account so that renewals can be charged automatically, and a webhook keeps Commerce transactions in sync with payments, refunds, and disputes in Stripe.

## Features

- **Stripe Checkout**: customers are redirected to a Stripe-hosted page to pay an invoice. A billing address and phone number are collected.
- **Saved payment methods**: payment methods are saved for future off-session use and linked to a Stripe customer for each member.
- **Automatic renewals**: renewal invoices are charged automatically using the customer's saved payment method.
- **Admin charges**: administrators can charge a customer's saved payment method from the ACP.
- **Refunds**: full and partial refunds, using the same refund reasons as the built-in Stripe gateway.
- **Webhooks**: signed webhook events update transactions for successful, failed, and refunded charges and for disputes opened and closed, and keep customer and payment method details in sync.
- **Billing Portal**: an optional "Billing Portal" navigation item that opens the Stripe customer portal for logged-in members who can access the Commerce client area.
- **Stripe dashboard links**: each transaction links to the payment in the Stripe dashboard (live or test mode).

## Requirements

- Invision Community 5 with Commerce
- PHP 8.2 or later
- A Stripe account with API keys and a webhook endpoint
- The Stripe customer portal configured in your Stripe dashboard (if you use the Billing Portal navigation item)

## Installation

1. Obtain the application package (`.tar` file) from [Deschutes Design Group](https://deschutesdesigngroup.com).
2. In the Admin Control Panel, go to **System > Site Features > Applications**.
3. Click **Install**, upload the `.tar` file, and follow the prompts.

## Configuration

1. In the ACP Commerce payment settings, create a new payment method using the **Stripe Hosted Checkout** gateway.
2. Enter your Stripe **Publishable Key** and **Secret Key**. The keys are checked when you save.
3. In the Stripe dashboard, add a webhook endpoint that points to `https://example.com/applications/stripe/interface/stripe/webhook.php` (the exact URL is shown in the gateway settings) and subscribe it to these events:
   - `customer.updated`
   - `customer.deleted`
   - `payment_method.attached`
   - `charge.succeeded`
   - `charge.failed`
   - `charge.refunded`
   - `charge.dispute.created`
   - `charge.dispute.closed`
4. Copy the endpoint's signing secret into the **Webhook Secret** setting.
5. To give members access to the Stripe customer portal, add the **Billing Portal** item to your site navigation with the Menu Manager.

## Support

For support and other questions, visit [https://deschutesdesigngroup.com](https://deschutesdesigngroup.com).

## License

This is source-available software, free to use. You may install and run it on your own sites and contribute improvements back through issues and pull requests. You may not copy, redistribute, resell, or use any part of it in other works without written permission from Deschutes Design Group LLC. See [LICENSE.md](LICENSE.md) for the full terms.
