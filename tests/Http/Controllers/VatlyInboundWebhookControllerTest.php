<?php

declare(strict_types=1);

namespace Vatly\Laravel\Tests\Http\Controllers;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Vatly\API\Types\Mandate;
use Vatly\API\Webhooks\Events\CheckoutCanceled;
use Vatly\API\Webhooks\Events\CheckoutExpired;
use Vatly\API\Webhooks\Events\CheckoutFailed;
use Vatly\API\Webhooks\Events\CheckoutPaid;
use Vatly\API\Webhooks\Events\OneOffProductArchived;
use Vatly\API\Webhooks\Events\OneOffProductUnarchived;
use Vatly\API\Webhooks\Events\OneOffProductUpdateApproved;
use Vatly\API\Webhooks\Events\OneOffProductUpdateRejected;
use Vatly\API\Webhooks\Events\OneOffProductUpdateSubmitted;
use Vatly\API\Webhooks\Events\OrderCanceled;
use Vatly\API\Webhooks\Events\OrderChargebackReceived;
use Vatly\API\Webhooks\Events\OrderChargebackReversed;
use Vatly\API\Webhooks\Events\OrderPaymentFailed;
use Vatly\API\Webhooks\Events\RefundCanceled;
use Vatly\API\Webhooks\Events\RefundCompleted;
use Vatly\API\Webhooks\Events\RefundFailed;
use Vatly\API\Webhooks\Events\SubscriptionCanceledForNonpayment;
use Vatly\API\Webhooks\Events\SubscriptionCancellationGracePeriodCompleted;
use Vatly\API\Webhooks\Events\SubscriptionPlanArchived;
use Vatly\API\Webhooks\Events\SubscriptionPlanUnarchived;
use Vatly\API\Webhooks\Events\SubscriptionPlanUpdateApproved;
use Vatly\API\Webhooks\Events\SubscriptionPlanUpdateRejected;
use Vatly\API\Webhooks\Events\SubscriptionPlanUpdateSubmitted;
use Vatly\API\Webhooks\Events\SubscriptionStarted;
use Vatly\API\Webhooks\Events\WebhookSetupReceived;
use Vatly\Fluent\Events\OrderWasCreatedFromWebhook;
use Vatly\Fluent\Vatly;
use Vatly\Fluent\Webhooks\WebhookProcessor;
use Vatly\Laravel\Events\LaravelEventDispatcher;
use Vatly\Laravel\Models\Chargeback;
use Vatly\Laravel\Models\Order;
use Vatly\Laravel\Models\Refund;
use Vatly\Laravel\Models\Subscription;
use Vatly\Laravel\Tests\BaseTestCase;
use Vatly\Laravel\Tests\TestHelpers\PostsVatlyWebhooks;

class VatlyInboundWebhookControllerTest extends BaseTestCase
{
    use PostsVatlyWebhooks;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureWebhookSecret();
    }

    public function test_it_returns_201_for_a_valid_signed_webhook(): void
    {
        User::factory()->create(['vatly_id' => 'customer_foo']);

        $response = $this->postSubscriptionWebhook('subscription.started', $this->buildApiSubscription([
            'id' => 'sub_123',
            'customerId' => 'customer_foo',
            'subscriptionPlanId' => 'plan_foo',
            'name' => 'Test Plan',
            'quantity' => 1,
        ]));

        $response->assertStatus(201);
        $this->assertDatabaseCount('vatly_webhook_calls', 1);
    }

    public function test_it_handles_unknown_webhook_events(): void
    {
        $response = $this->postWebhookEvent('unknown.event.type', 'res_123', 'unknown', ['foo' => 'bar']);

        $response->assertStatus(201);
        $this->assertDatabaseCount('vatly_webhook_calls', 1);
    }

    public function test_a_webhook_that_failed_is_applied_when_vatly_retries_it(): void
    {
        User::factory()->create(['vatly_id' => 'customer_retry']);
        $payload = $this->makeWebhookPayload('subscription.started', 'sub_retry', 'subscription', $this->apiResourceToWebhookObject(
            $this->buildApiSubscription([
                'id' => 'sub_retry',
                'customerId' => 'customer_retry',
                'subscriptionPlanId' => 'plan_foo',
                'name' => 'Test Plan',
                'quantity' => 1,
            ]),
        ));

        $attempts = 0;
        $handled = 0;
        Event::listen(SubscriptionStarted::class, function () use (&$attempts, &$handled): void {
            if (++$attempts === 1) {
                throw new RuntimeException('Listener failed');
            }
            $handled++;
        });

        $this->postSignedWebhook($payload)->assertStatus(500);
        $this->postSignedWebhook($payload)->assertStatus(201);

        $this->assertSame(1, $handled);
        $this->assertDatabaseCount('vatly_webhook_calls', 1);
        $this->assertDatabaseHas('vatly_subscriptions', ['vatly_id' => 'sub_retry']);
    }

    public function test_the_debug_log_keeps_only_the_event_ids(): void
    {
        config(['app.debug' => true]);
        Log::spy();

        $this->postWebhookEvent('order.paid', 'order_123', 'order', [
            'customerDetails' => ['email' => 'jane@example.com'],
        ]);

        Log::shouldHaveReceived('info')->once()->withArgs(
            fn (string $message, array $context): bool => array_keys($context) === ['id', 'eventName', 'entityType', 'entityId']
                && $context['eventName'] === 'order.paid'
                && $context['entityId'] === 'order_123'
                && ! str_contains((string) json_encode($context), 'jane@example.com'),
        );
    }

    public function test_it_returns_403_for_an_invalid_signature(): void
    {
        $payload = $this->makeWebhookPayload('subscription.started', 'sub_123', 'subscription');

        $response = $this->call(
            'POST',
            'webhooks/vatly',
            server: ['HTTP_VATLY_SIGNATURE' => 't='.time().',v1=deadbeef', 'CONTENT_TYPE' => 'application/json'],
            content: $payload,
        );

        $response->assertStatus(403);
        $this->assertDatabaseCount('vatly_webhook_calls', 0);
    }

    public function test_it_returns_403_for_a_missing_signature(): void
    {
        $payload = $this->makeWebhookPayload('subscription.started', 'sub_123', 'subscription');

        $response = $this->call(
            'POST',
            'webhooks/vatly',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: $payload,
        );

        $response->assertStatus(403);
    }

    /**
     * @return array<string, array{?string}>
     */
    public static function missingSecrets(): array
    {
        return ['null' => [null], 'empty' => [''], 'whitespace' => ['  ']];
    }

    #[DataProvider('missingSecrets')]
    public function test_it_returns_503_and_processes_nothing_while_no_secret_is_configured(?string $missingSecret): void
    {
        $this->app['config']->set('vatly.webhook_secret', $missingSecret);
        $this->app->forgetInstance(WebhookProcessor::class);
        // Sign with the empty key, so only the missing-secret check can refuse it.
        $this->webhookSecret = '';
        Event::fake();

        $response = $this->postWebhookEvent('subscription.started', 'sub_123', 'subscription', ['id' => 'sub_123']);

        $response->assertStatus(503);
        $this->assertSame('webhook_secret_not_configured', $response->getContent());
        $this->assertDatabaseCount('vatly_webhook_calls', 0);
        Event::assertNotDispatched(SubscriptionStarted::class);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function unusableApiKeys(): array
    {
        return [
            'empty' => ['', 'api_key_not_configured'],
            'whitespace' => ['  ', 'api_key_not_configured'],
            'garbage' => ['not-a-vatly-key', 'api_key_invalid'],
            'too short' => ['test_abc', 'api_key_invalid'],
        ];
    }

    #[DataProvider('unusableApiKeys')]
    public function test_it_returns_503_and_processes_nothing_while_the_api_key_is_unusable(string $apiKey, string $expectedBody): void
    {
        $this->app['config']->set('vatly.api_key', $apiKey);
        $this->app->forgetInstance(Vatly::class);
        Log::spy();
        Event::fake();

        $response = $this->postWebhookEvent('subscription.started', 'sub_123', 'subscription', ['id' => 'sub_123']);

        $response->assertStatus(503);
        $this->assertSame($expectedBody, $response->getContent());
        $this->assertDatabaseCount('vatly_webhook_calls', 0);
        Event::assertNotDispatched(SubscriptionStarted::class);
        // The log names the setting but never repeats the key itself.
        Log::shouldHaveReceived('error')->once()->withArgs(
            fn (string $message): bool => str_contains($message, 'VATLY_KEY')
                && (trim($apiKey) === '' || ! str_contains($message, $apiKey)),
        );
    }

    public function test_it_reports_the_missing_secret_before_the_key_once_the_key_is_valid(): void
    {
        $this->app['config']->set('vatly.webhook_secret', '');
        $this->app->forgetInstance(WebhookProcessor::class);
        Log::spy();

        $response = $this->postWebhookEvent('subscription.started', 'sub_123', 'subscription', ['id' => 'sub_123']);

        $response->assertStatus(503);
        $this->assertSame('webhook_secret_not_configured', $response->getContent());
        Log::shouldHaveReceived('error')->once()->withArgs(
            fn (string $message): bool => str_contains($message, 'VATLY_WEBHOOK_SECRET'),
        );
    }

    public function test_it_returns_403_for_a_stale_timestamp(): void
    {
        $payload = $this->makeWebhookPayload('subscription.started', 'sub_123', 'subscription');
        $staleTimestamp = time() - 3600;
        $signature = hash_hmac('sha256', $staleTimestamp.'.'.$payload, $this->webhookSecret);

        $response = $this->call(
            'POST',
            'webhooks/vatly',
            server: ['HTTP_VATLY_SIGNATURE' => "t={$staleTimestamp},v1={$signature}", 'CONTENT_TYPE' => 'application/json'],
            content: $payload,
        );

        $response->assertStatus(403);
        $this->assertDatabaseCount('vatly_webhook_calls', 0);
    }

    public function test_it_creates_a_subscription_from_webhook(): void
    {
        $user = User::factory()->create(['vatly_id' => 'customer_abc']);

        $response = $this->postSubscriptionWebhook('subscription.started', $this->buildApiSubscription([
            'id' => 'sub_999',
            'customerId' => 'customer_abc',
            'subscriptionPlanId' => 'plan_premium',
            'name' => 'Premium Plan',
            'quantity' => 1,
            'mandate' => new Mandate('card', '4242'),
        ]));

        $response->assertStatus(201);
        $this->assertDatabaseHas('vatly_subscriptions', [
            'vatly_id' => 'sub_999',
            'plan_id' => 'plan_premium',
            'name' => 'Premium Plan',
            'owner_id' => $user->id,
            'mandate_method' => 'card',
            'mandate_masked_identifier' => '4242',
        ]);
    }

    public function test_it_creates_an_order_from_webhook(): void
    {
        $user = User::factory()->create(['vatly_id' => 'customer_abc']);

        $response = $this->postOrderWebhook('order.paid', $this->buildApiOrder([
            'id' => 'order_abc123',
            'customerId' => 'customer_abc',
            'totalValue' => '99.00',
            'subtotalValue' => '81.82',
            'currency' => 'EUR',
            'invoiceNumber' => 'INV-001',
            'paymentMethod' => 'card',
            'taxRates' => [
                ['name' => 'VAT', 'percentage' => 21.0, 'taxablePercentage' => 100.0, 'amount' => '17.18'],
            ],
        ]));

        $response->assertStatus(201);
        $this->assertDatabaseHas('vatly_orders', [
            'vatly_id' => 'order_abc123',
            'status' => 'paid',
            'total' => 9900,
            'currency' => 'EUR',
            'owner_id' => $user->id,
        ]);
    }

    public function test_it_persists_tax_breakdown_when_creating_an_order_from_webhook(): void
    {
        $user = User::factory()->create(['vatly_id' => 'customer_abc']);

        $response = $this->postOrderWebhook('order.paid', $this->buildApiOrder([
            'id' => 'order_tax_1',
            'customerId' => 'customer_abc',
            'totalValue' => '49.99',
            'subtotalValue' => '41.31',
            'currency' => 'USD',
            'invoiceNumber' => null,
            'paymentMethod' => null,
            'taxRates' => [
                ['name' => 'Sales Tax', 'percentage' => 21.0, 'taxablePercentage' => 100.0, 'amount' => '8.68'],
            ],
        ]));

        $response->assertStatus(201);

        $order = Order::where('vatly_id', 'order_tax_1')->firstOrFail();
        $this->assertSame(4131, $order->subtotal);
        $this->assertSame('Sales Tax', $order->tax_summary[0]['taxRate']['name']);
        // JSON has no int/float distinction, so a whole-number percentage decodes
        // back as an int — assert by value, not type.
        $this->assertEquals(21.0, $order->tax_summary[0]['taxRate']['percentage']);
        $this->assertEquals(100.0, $order->tax_summary[0]['taxRate']['taxablePercentage']);
        $this->assertSame(868, $order->tax_summary[0]['amount']);
        $this->assertSame('USD', $order->tax_summary[0]['currency']);
        $this->assertSame($user->id, $order->owner_id);
    }

    public function test_it_persists_order_lines_when_creating_an_order_from_webhook(): void
    {
        User::factory()->create(['vatly_id' => 'customer_abc']);

        $response = $this->postOrderWebhook('order.paid', $this->buildApiOrder([
            'id' => 'order_lines_wh',
            'customerId' => 'customer_abc',
            'totalValue' => '99.00',
            'subtotalValue' => '81.82',
            'currency' => 'EUR',
            'invoiceNumber' => 'INV-010',
            'paymentMethod' => 'card',
            'taxRates' => [
                ['name' => 'VAT', 'percentage' => 21.0, 'taxablePercentage' => 100.0, 'amount' => '17.18'],
            ],
            'lines' => [
                [
                    'id' => 'order_item_wh_1',
                    'description' => 'Pro plan — monthly',
                    'quantity' => 1,
                    'basePriceValue' => '99.00',
                    'totalValue' => '99.00',
                    'subtotalValue' => '81.82',
                    'productType' => 'subscription',
                    'productId' => 'subscription_wh',
                ],
            ],
        ]));

        $response->assertStatus(201);
        $this->assertDatabaseHas('vatly_order_lines', [
            'vatly_id' => 'order_item_wh_1',
            'order_vatly_id' => 'order_lines_wh',
            'quantity' => 1,
            'base_price' => 9900,
            'total' => 9900,
            'subtotal' => 8182,
            'product_type' => 'subscription',
            'product_id' => 'subscription_wh',
        ]);
    }

    public function test_it_persists_the_subscription_link_of_an_initial_signup_line(): void
    {
        User::factory()->create(['vatly_id' => 'customer_abc']);

        $response = $this->postOrderWebhook('order.paid', $this->buildApiOrder([
            'id' => 'order_signup_wh',
            'customerId' => 'customer_abc',
            'totalValue' => '99.00',
            'subtotalValue' => '81.82',
            'currency' => 'EUR',
            'invoiceNumber' => 'INV-011',
            'paymentMethod' => 'card',
            'taxRates' => [],
            'lines' => [
                [
                    'id' => 'order_item_signup',
                    'description' => 'Pro plan — monthly',
                    'quantity' => 1,
                    'basePriceValue' => '99.00',
                    'totalValue' => '99.00',
                    'subtotalValue' => '81.82',
                    'productType' => 'subscription_plan',
                    'productId' => 'subscription_plan_pro',
                    'subscriptionId' => 'subscription_signup',
                ],
            ],
        ]));

        $response->assertStatus(201);
        $this->assertDatabaseHas('vatly_order_lines', [
            'vatly_id' => 'order_item_signup',
            'product_type' => 'subscription_plan',
            'product_id' => 'subscription_plan_pro',
            'subscription_id' => 'subscription_signup',
        ]);
    }

    public function test_it_stores_an_order_when_a_payment_fails_from_webhook(): void
    {
        $user = User::factory()->create(['vatly_id' => 'customer_abc']);

        $apiOrder = $this->buildApiOrder([
            'id' => 'order_failed_1',
            'customerId' => 'customer_abc',
            'totalValue' => '99.00',
            'subtotalValue' => '81.82',
            'currency' => 'EUR',
            'invoiceNumber' => 'INV-009',
            'paymentMethod' => 'card',
            'taxRates' => [
                ['name' => 'VAT', 'percentage' => 21.0, 'taxablePercentage' => 100.0, 'amount' => '17.18'],
            ],
        ]);
        // The reaction mirrors the upstream status verbatim — not a synthetic "failed".
        $apiOrder->status = 'pending';

        $response = $this->postOrderWebhook('order.payment_failed', $apiOrder);

        $response->assertStatus(201);
        $this->assertDatabaseHas('vatly_orders', [
            'vatly_id' => 'order_failed_1',
            'status' => 'pending',
            'total' => 9900,
            'currency' => 'EUR',
            'owner_id' => $user->id,
        ]);
    }

    public function test_it_dispatches_the_payment_failed_event_from_webhook(): void
    {
        Event::fake([OrderPaymentFailed::class]);

        User::factory()->create(['vatly_id' => 'customer_abc']);

        $apiOrder = $this->buildApiOrder([
            'id' => 'order_failed_2',
            'customerId' => 'customer_abc',
            'totalValue' => '99.00',
            'subtotalValue' => '81.82',
            'currency' => 'EUR',
            'invoiceNumber' => null,
            'paymentMethod' => null,
            'taxRates' => [
                ['name' => 'VAT', 'percentage' => 21.0, 'taxablePercentage' => 100.0, 'amount' => '17.18'],
            ],
        ]);
        $apiOrder->status = 'pending';

        $this->postOrderWebhook('order.payment_failed', $apiOrder)->assertStatus(201);

        Event::assertDispatched(
            OrderPaymentFailed::class,
            fn (OrderPaymentFailed $event): bool => $event->orderId === 'order_failed_2'
                && $event->customerId === 'customer_abc',
        );
    }

    public function test_it_persists_the_cancellation_reason_on_a_canceled_order(): void
    {
        Event::fake([OrderCanceled::class]);

        $this->makeLocalOrder('order_unpaid');

        $response = $this->postWebhookEvent('order.canceled', 'order_unpaid', 'order', [
            'customerId' => 'customer_abc',
            'status' => 'canceled',
            'cancellationReason' => 'payment_failure',
        ]);

        $response->assertStatus(201);

        $order = Order::where('vatly_id', 'order_unpaid')->first();
        $this->assertSame('canceled', $order->status);
        $this->assertSame('payment_failure', $order->cancellation_reason);

        Event::assertDispatched(
            OrderCanceled::class,
            fn (OrderCanceled $event): bool => $event->orderId === 'order_unpaid'
                && $event->cancellationReason === 'payment_failure',
        );
    }

    public function test_it_leaves_the_cancellation_reason_null_when_the_delivery_has_none(): void
    {
        $this->makeLocalOrder('order_no_reason');

        $response = $this->postWebhookEvent('order.canceled', 'order_no_reason', 'order', [
            'customerId' => 'customer_abc',
            'status' => 'canceled',
            'cancellationReason' => null,
        ]);

        $response->assertStatus(201);

        $order = Order::where('vatly_id', 'order_no_reason')->first();
        $this->assertSame('canceled', $order->status);
        $this->assertNull($order->cancellation_reason);
    }

    public function test_it_dispatches_the_order_was_created_from_webhook_event(): void
    {
        // The order analogue of SubscriptionWasCreatedFromWebhook: a driver-side
        // signal that fires once, from the order-sync reaction, when a brand-new
        // local Order row is created from an order.paid webhook.
        Event::fake([OrderWasCreatedFromWebhook::class]);

        User::factory()->create(['vatly_id' => 'customer_abc']);

        $this->postOrderWebhook('order.paid', $this->buildApiOrder([
            'id' => 'order_created_evt',
            'customerId' => 'customer_abc',
            'totalValue' => '99.00',
            'subtotalValue' => '81.82',
            'currency' => 'EUR',
            'invoiceNumber' => 'INV-100',
            'paymentMethod' => 'card',
            'taxRates' => [
                ['name' => 'VAT', 'percentage' => 21.0, 'taxablePercentage' => 100.0, 'amount' => '17.18'],
            ],
        ]))->assertStatus(201);

        Event::assertDispatched(
            OrderWasCreatedFromWebhook::class,
            fn (OrderWasCreatedFromWebhook $event): bool => $event->order->getVatlyId() === 'order_created_evt',
        );
    }

    public function test_it_dispatches_the_webhook_setup_received_event(): void
    {
        Event::fake([WebhookSetupReceived::class]);

        $this->postWebhookEvent('webhook.setup', 'webhook_endpoint_1', 'webhook', [
            'url' => 'https://example.test/webhooks/vatly',
        ])->assertStatus(201);

        $this->assertDatabaseCount('vatly_webhook_calls', 1);

        Event::assertDispatched(
            WebhookSetupReceived::class,
            fn (WebhookSetupReceived $event): bool => $event->entityType === 'webhook'
                && $event->eventName === 'webhook.setup',
        );
    }

    public function test_it_dispatches_the_checkout_paid_event_from_webhook(): void
    {
        Event::fake([CheckoutPaid::class]);

        $this->postWebhookEvent('checkout.paid', 'checkout_abc123', 'checkout', [
            'customerId' => 'customer_abc',
            'orderId' => 'order_abc123',
            'status' => 'paid',
            'metadata' => ['cart' => 'cart_1'],
        ])->assertStatus(201);

        $this->assertDatabaseCount('vatly_webhook_calls', 1);

        Event::assertDispatched(
            CheckoutPaid::class,
            fn (CheckoutPaid $event): bool => $event->checkoutId === 'checkout_abc123'
                && $event->customerId === 'customer_abc'
                && $event->orderId === 'order_abc123'
                && $event->status === 'paid'
                && $event->metadata === ['cart' => 'cart_1'],
        );
    }

    public function test_it_dispatches_the_checkout_failed_event_from_webhook(): void
    {
        Event::fake([CheckoutFailed::class]);

        $this->postWebhookEvent('checkout.failed', 'checkout_failed_1', 'checkout', [
            'customerId' => 'customer_abc',
            'orderId' => null,
            'status' => 'failed',
            'metadata' => ['cart' => 'cart_2'],
        ])->assertStatus(201);

        $this->assertDatabaseCount('vatly_webhook_calls', 1);

        Event::assertDispatched(
            CheckoutFailed::class,
            fn (CheckoutFailed $event): bool => $event->checkoutId === 'checkout_failed_1'
                && $event->customerId === 'customer_abc'
                && $event->orderId === null
                && $event->status === 'failed'
                && $event->metadata === ['cart' => 'cart_2'],
        );
    }

    public function test_it_dispatches_the_checkout_canceled_event_from_webhook(): void
    {
        Event::fake([CheckoutCanceled::class]);

        $this->postWebhookEvent('checkout.canceled', 'checkout_canceled_1', 'checkout', [
            'customerId' => 'customer_abc',
            'orderId' => null,
            'status' => 'canceled',
        ])->assertStatus(201);

        $this->assertDatabaseCount('vatly_webhook_calls', 1);

        Event::assertDispatched(
            CheckoutCanceled::class,
            fn (CheckoutCanceled $event): bool => $event->checkoutId === 'checkout_canceled_1'
                && $event->customerId === 'customer_abc'
                && $event->orderId === null
                && $event->status === 'canceled',
        );
    }

    public function test_it_dispatches_the_checkout_expired_event_from_webhook(): void
    {
        Event::fake([CheckoutExpired::class]);

        $this->postWebhookEvent('checkout.expired', 'checkout_expired_1', 'checkout', [
            'customerId' => null,
            'orderId' => null,
            'status' => 'expired',
        ])->assertStatus(201);

        $this->assertDatabaseCount('vatly_webhook_calls', 1);

        Event::assertDispatched(
            CheckoutExpired::class,
            fn (CheckoutExpired $event): bool => $event->checkoutId === 'checkout_expired_1'
                && $event->customerId === null
                && $event->orderId === null
                && $event->status === 'expired',
        );
    }

    public function test_it_dispatches_the_grace_period_completed_event_from_webhook(): void
    {
        Event::fake([SubscriptionCancellationGracePeriodCompleted::class]);

        $this->postWebhookEvent('subscription.cancellation_grace_period_completed', 'sub_grace', 'subscription', [
            'customerId' => 'customer_abc',
            'endedAt' => '2026-01-01T00:00:00+00:00',
        ])->assertStatus(201);

        $this->assertDatabaseCount('vatly_webhook_calls', 1);

        Event::assertDispatched(
            SubscriptionCancellationGracePeriodCompleted::class,
            fn (SubscriptionCancellationGracePeriodCompleted $event): bool => $event->subscriptionId === 'sub_grace'
                && $event->customerId === 'customer_abc'
                && $event->endsAt->format('Y-m-d') === '2026-01-01',
        );
    }

    public function test_it_stamps_ends_at_when_a_grace_period_completes_from_webhook(): void
    {
        $user = User::factory()->create(['vatly_id' => 'customer_abc']);

        // Simulate a subscription whose `canceled_with_grace_period` webhook was
        // missed: the local row never got an `ends_at`, so it still looks active.
        Subscription::create([
            'owner_type' => $user->getMorphClass(),
            'owner_id' => $user->getKey(),
            'vatly_id' => 'sub_grace',
            'plan_id' => 'plan_foo',
            'name' => 'Test Plan',
            'type' => 'default',
            'quantity' => 1,
            'ends_at' => null,
            'testmode' => true,
        ]);

        $response = $this->postWebhookEvent('subscription.cancellation_grace_period_completed', 'sub_grace', 'subscription', [
            'customerId' => 'customer_abc',
            'endedAt' => '2026-01-01T00:00:00+00:00',
        ]);

        $response->assertStatus(201);

        // The EndSubscriptionOnGracePeriodCompleted reaction self-heals the row:
        // ends_at is stamped to the actual end and the derived state flips to ended.
        $subscription = Subscription::where('vatly_id', 'sub_grace')->firstOrFail();
        $this->assertNotNull($subscription->ends_at);
        $this->assertSame('2026-01-01', $subscription->ends_at->format('Y-m-d'));
        $this->assertTrue($subscription->isEnded());
        $this->assertFalse($subscription->isActive());
    }

    public function test_it_corrects_a_drifted_end_date_when_a_grace_period_completes_from_webhook(): void
    {
        $user = User::factory()->create(['vatly_id' => 'customer_abc']);

        // The cancellation stamped a *scheduled* end date; the grace period then
        // ended on a different *actual* date upstream (e.g. it was shortened).
        Subscription::create([
            'owner_type' => $user->getMorphClass(),
            'owner_id' => $user->getKey(),
            'vatly_id' => 'sub_drift',
            'plan_id' => 'plan_foo',
            'name' => 'Test Plan',
            'type' => 'default',
            'quantity' => 1,
            'ends_at' => '2026-02-01T00:00:00+00:00',
            'testmode' => true,
        ]);

        $response = $this->postWebhookEvent('subscription.cancellation_grace_period_completed', 'sub_drift', 'subscription', [
            'customerId' => 'customer_abc',
            'endedAt' => '2026-01-15T00:00:00+00:00',
        ]);

        $response->assertStatus(201);

        // The reaction overwrites the scheduled end with the authoritative actual end.
        $subscription = Subscription::where('vatly_id', 'sub_drift')->firstOrFail();
        $this->assertSame('2026-01-15', $subscription->ends_at->format('Y-m-d'));
        $this->assertTrue($subscription->isEnded());
    }

    public function test_it_cancels_a_subscription_immediately_from_webhook(): void
    {
        $user = User::factory()->create(['vatly_id' => 'customer_abc']);

        // First create the subscription
        Subscription::create([
            'owner_type' => $user->getMorphClass(),
            'owner_id' => $user->getKey(),
            'vatly_id' => 'sub_cancel',
            'plan_id' => 'plan_foo',
            'name' => 'Test Plan',
            'type' => 'default',
            'quantity' => 1,
            'testmode' => true,
        ]);

        $response = $this->postWebhookEvent('subscription.canceled_immediately', 'sub_cancel', 'subscription', [
            'customerId' => 'customer_abc',
            'cancellationReason' => 'merchant_request',
        ]);

        $response->assertStatus(201);
        $subscription = Subscription::where('vatly_id', 'sub_cancel')->first();
        $this->assertTrue($subscription->isCancelled());
        $this->assertSame('merchant_request', $subscription->cancellation_reason);
    }

    public function test_it_persists_the_cancellation_reason_on_a_grace_period_cancellation_from_webhook(): void
    {
        $user = User::factory()->create(['vatly_id' => 'customer_abc']);

        Subscription::create([
            'owner_type' => $user->getMorphClass(),
            'owner_id' => $user->getKey(),
            'vatly_id' => 'sub_grace',
            'plan_id' => 'plan_foo',
            'name' => 'Test Plan',
            'type' => 'default',
            'quantity' => 1,
            'testmode' => true,
        ]);

        $response = $this->postWebhookEvent('subscription.canceled_with_grace_period', 'sub_grace', 'subscription', [
            'customerId' => 'customer_abc',
            'endedAt' => '2026-02-01T00:00:00+00:00',
            'cancellationReason' => 'customer_request',
        ]);

        $response->assertStatus(201);
        $subscription = Subscription::where('vatly_id', 'sub_grace')->first();
        $this->assertSame('customer_request', $subscription->cancellation_reason);
    }

    public function test_it_cancels_a_subscription_for_nonpayment_from_webhook(): void
    {
        Event::fake([SubscriptionCanceledForNonpayment::class]);

        $user = User::factory()->create(['vatly_id' => 'customer_abc']);

        Subscription::create([
            'owner_type' => $user->getMorphClass(),
            'owner_id' => $user->getKey(),
            'vatly_id' => 'sub_nonpay',
            'plan_id' => 'plan_foo',
            'name' => 'Test Plan',
            'type' => 'default',
            'quantity' => 1,
            'testmode' => true,
        ]);

        // A hard cancellation after payment recovery is exhausted — carries
        // cancellationReason: payment_failure and ends the local subscription
        // exactly like subscription.canceled_immediately.
        $response = $this->postWebhookEvent('subscription.canceled_for_nonpayment', 'sub_nonpay', 'subscription', [
            'customerId' => 'customer_abc',
            'cancellationReason' => 'payment_failure',
        ]);

        $response->assertStatus(201);

        $subscription = Subscription::where('vatly_id', 'sub_nonpay')->first();
        $this->assertTrue($subscription->isCancelled());
        $this->assertNotNull($subscription->ends_at);
        $this->assertSame('payment_failure', $subscription->cancellation_reason);

        Event::assertDispatched(
            SubscriptionCanceledForNonpayment::class,
            fn (SubscriptionCanceledForNonpayment $event): bool => $event->subscriptionId === 'sub_nonpay'
                && $event->customerId === 'customer_abc'
                && $event->cancellationReason === 'payment_failure',
        );
    }

    /**
     * Amounts are stored in the currency's minor unit: cents for EUR, whole
     * yen for JPY (0 decimals), fils for BHD (3 decimals).
     */
    #[DataProvider('minorUnitCurrencies')]
    public function test_money_webhooks_store_amounts_in_the_currency_minor_unit(
        string $currency,
        string $total,
        string $subtotal,
        string $tax,
        int $totalMinor,
        int $subtotalMinor,
        int $taxMinor,
    ): void {
        User::factory()->create(['vatly_id' => 'customer_abc']);
        $amounts = [
            'customerId' => 'customer_abc',
            'totalValue' => $total,
            'subtotalValue' => $subtotal,
            'currency' => $currency,
            'taxRates' => [['name' => 'VAT', 'percentage' => 10.0, 'taxablePercentage' => 100.0, 'amount' => $tax]],
        ];

        $this->postOrderWebhook('order.paid', $this->buildApiOrder($amounts + [
            'id' => 'order_minor',
            'invoiceNumber' => null,
            'paymentMethod' => null,
            'lines' => [[
                'id' => 'order_item_minor',
                'description' => 'Course',
                'quantity' => 1,
                'basePriceValue' => $total,
                'totalValue' => $total,
                'subtotalValue' => $subtotal,
            ]],
        ]))->assertStatus(201);
        $this->postRefundWebhook('refund.completed', $this->buildApiRefund($amounts + [
            'id' => 'refund_minor',
            'originalOrderId' => 'order_minor',
            'status' => 'refunded',
        ]))->assertStatus(201);
        $this->postChargebackWebhook('order.chargeback_received', $this->buildApiChargeback($amounts + [
            'id' => 'chargeback_minor',
            'originalOrderId' => 'order_minor',
            'status' => 'pending',
        ]))->assertStatus(201);

        foreach ([
            Order::where('vatly_id', 'order_minor')->firstOrFail(),
            Refund::where('vatly_id', 'refund_minor')->firstOrFail(),
            Chargeback::where('vatly_id', 'chargeback_minor')->firstOrFail(),
        ] as $row) {
            $this->assertSame($totalMinor, $row->total, $row::class.' total');
            $this->assertSame($subtotalMinor, $row->subtotal, $row::class.' subtotal');
            $this->assertSame($currency, $row->currency, $row::class.' currency');
            $this->assertSame($taxMinor, $row->tax_summary[0]['amount'], $row::class.' tax');
        }
        $this->assertDatabaseHas('vatly_order_lines', [
            'vatly_id' => 'order_item_minor',
            'base_price' => $totalMinor,
            'total' => $totalMinor,
            'subtotal' => $subtotalMinor,
        ]);
    }

    /**
     * @return array<string, array{string, string, string, string, int, int, int}>
     */
    public static function minorUnitCurrencies(): array
    {
        return [
            'EUR, unchanged: cents' => ['EUR', '99.00', '81.82', '17.18', 9900, 8182, 1718],
            'JPY: whole yen, not yen x 100' => ['JPY', '1234', '1122', '112', 1234, 1122, 112],
            'BHD: fils, no truncated third decimal' => ['BHD', '12.345', '11.223', '1.122', 12345, 11223, 1122],
        ];
    }

    public function test_it_persists_a_refund_from_webhook(): void
    {
        $user = User::factory()->create(['vatly_id' => 'customer_abc']);

        $response = $this->postRefundWebhook('refund.completed', $this->buildApiRefund([
            'id' => 'refund_abc123',
            'customerId' => 'customer_abc',
            'originalOrderId' => 'order_abc123',
            'status' => 'refunded',
            'totalValue' => '99.00',
            'subtotalValue' => '81.82',
            'currency' => 'EUR',
            'taxRates' => [
                ['name' => 'VAT', 'percentage' => 21.0, 'taxablePercentage' => 100.0, 'amount' => '17.18'],
            ],
            'metadata' => ['ticketId' => 'T-42', 'requestedBy' => 'support'],
        ]));

        $response->assertStatus(201);
        $this->assertDatabaseHas('vatly_refunds', [
            'vatly_id' => 'refund_abc123',
            'original_order_id' => 'order_abc123',
            'status' => 'refunded',
            'total' => 9900,
            'currency' => 'EUR',
            'owner_id' => $user->id,
        ]);

        $refund = Refund::where('vatly_id', 'refund_abc123')->firstOrFail();
        $this->assertSame(8182, $refund->subtotal);
        $this->assertSame(1718, $refund->tax_summary[0]['amount']);
        $this->assertTrue($refund->isCompleted());
        $this->assertSame(['ticketId' => 'T-42', 'requestedBy' => 'support'], $refund->metadata);
    }

    public function test_it_dispatches_the_refund_completed_event_from_webhook(): void
    {
        Event::fake([RefundCompleted::class]);

        User::factory()->create(['vatly_id' => 'customer_abc']);

        $this->postRefundWebhook('refund.completed', $this->buildApiRefund([
            'id' => 'refund_evt_1',
            'customerId' => 'customer_abc',
            'originalOrderId' => 'order_abc123',
            'status' => 'refunded',
            'totalValue' => '99.00',
            'subtotalValue' => '81.82',
            'currency' => 'EUR',
            'taxRates' => [
                ['name' => 'VAT', 'percentage' => 21.0, 'taxablePercentage' => 100.0, 'amount' => '17.18'],
            ],
        ]))->assertStatus(201);

        Event::assertDispatched(
            RefundCompleted::class,
            fn (RefundCompleted $event): bool => $event->refundId === 'refund_evt_1'
                && $event->customerId === 'customer_abc'
                && $event->originalOrderId === 'order_abc123'
                && $event->status === 'refunded'
                && $event->total->toCents() === 9900,
        );
    }

    public function test_it_dispatches_the_refund_failed_event_from_webhook(): void
    {
        Event::fake([RefundFailed::class]);

        User::factory()->create(['vatly_id' => 'customer_abc']);

        $this->postRefundWebhook('refund.failed', $this->buildApiRefund([
            'id' => 'refund_evt_2',
            'customerId' => 'customer_abc',
            'originalOrderId' => 'order_abc123',
            'status' => 'failed',
            'totalValue' => '99.00',
            'subtotalValue' => '81.82',
            'currency' => 'EUR',
            'taxRates' => [
                ['name' => 'VAT', 'percentage' => 21.0, 'taxablePercentage' => 100.0, 'amount' => '17.18'],
            ],
        ]))->assertStatus(201);

        Event::assertDispatched(
            RefundFailed::class,
            fn (RefundFailed $event): bool => $event->refundId === 'refund_evt_2'
                && $event->customerId === 'customer_abc'
                && $event->originalOrderId === 'order_abc123'
                && $event->status === 'failed',
        );
    }

    public function test_it_dispatches_the_refund_canceled_event_from_webhook(): void
    {
        Event::fake([RefundCanceled::class]);

        User::factory()->create(['vatly_id' => 'customer_abc']);

        $this->postRefundWebhook('refund.canceled', $this->buildApiRefund([
            'id' => 'refund_evt_3',
            'customerId' => 'customer_abc',
            'originalOrderId' => 'order_abc123',
            'status' => 'canceled',
            'totalValue' => '99.00',
            'subtotalValue' => '81.82',
            'currency' => 'EUR',
            'taxRates' => [
                ['name' => 'VAT', 'percentage' => 21.0, 'taxablePercentage' => 100.0, 'amount' => '17.18'],
            ],
        ]))->assertStatus(201);

        Event::assertDispatched(
            RefundCanceled::class,
            fn (RefundCanceled $event): bool => $event->refundId === 'refund_evt_3'
                && $event->customerId === 'customer_abc'
                && $event->originalOrderId === 'order_abc123'
                && $event->status === 'canceled',
        );
    }

    public function test_it_dispatches_the_chargeback_received_event_from_webhook(): void
    {
        Event::fake([OrderChargebackReceived::class]);

        User::factory()->create(['vatly_id' => 'customer_abc']);

        $this->postChargebackWebhook('order.chargeback_received', $this->buildApiChargeback([
            'id' => 'chargeback_evt_1',
            'customerId' => 'customer_abc',
            'originalOrderId' => 'order_abc123',
            'status' => 'pending',
            'reason' => 'fraud',
            'totalValue' => '99.00',
            'subtotalValue' => '81.82',
            'currency' => 'EUR',
            'taxRates' => [
                ['name' => 'VAT', 'percentage' => 21.0, 'taxablePercentage' => 100.0, 'amount' => '17.18'],
            ],
        ]))->assertStatus(201);

        Event::assertDispatched(
            OrderChargebackReceived::class,
            fn (OrderChargebackReceived $event): bool => $event->chargebackId === 'chargeback_evt_1'
                && $event->orderId === 'order_abc123'
                && $event->originalOrderId === 'order_abc123'
                && $event->customerId === 'customer_abc'
                && $event->status === 'pending'
                && $event->reason === 'fraud',
        );
    }

    public function test_it_dispatches_the_chargeback_reversed_event_from_webhook(): void
    {
        Event::fake([OrderChargebackReversed::class]);

        User::factory()->create(['vatly_id' => 'customer_abc']);

        $this->postChargebackWebhook('order.chargeback_reversed', $this->buildApiChargeback([
            'id' => 'chargeback_evt_2',
            'customerId' => 'customer_abc',
            'originalOrderId' => 'order_abc123',
            'status' => 'won',
            'reason' => 'fraud',
            'totalValue' => '99.00',
            'subtotalValue' => '81.82',
            'currency' => 'EUR',
            'taxRates' => [
                ['name' => 'VAT', 'percentage' => 21.0, 'taxablePercentage' => 100.0, 'amount' => '17.18'],
            ],
        ]))->assertStatus(201);

        Event::assertDispatched(
            OrderChargebackReversed::class,
            fn (OrderChargebackReversed $event): bool => $event->chargebackId === 'chargeback_evt_2'
                && $event->orderId === 'order_abc123'
                && $event->originalOrderId === 'order_abc123'
                && $event->customerId === 'customer_abc'
                && $event->status === 'won',
        );
    }

    public function test_it_persists_a_chargeback_from_webhook(): void
    {
        $user = User::factory()->create(['vatly_id' => 'customer_abc']);

        $response = $this->postChargebackWebhook('order.chargeback_received', $this->buildApiChargeback([
            'id' => 'chargeback_abc123',
            'customerId' => 'customer_abc',
            'originalOrderId' => 'order_abc123',
            'status' => 'pending',
            'reason' => 'fraud',
            'totalValue' => '99.00',
            'subtotalValue' => '81.82',
            'currency' => 'EUR',
            'taxRates' => [
                ['name' => 'VAT', 'percentage' => 21.0, 'taxablePercentage' => 100.0, 'amount' => '17.18'],
            ],
        ]));

        $response->assertStatus(201);
        $this->assertDatabaseHas('vatly_chargebacks', [
            'vatly_id' => 'chargeback_abc123',
            'original_order_id' => 'order_abc123',
            'status' => 'pending',
            'total' => 9900,
            'currency' => 'EUR',
            'reason' => 'fraud',
            'owner_id' => $user->id,
        ]);

        $chargeback = Chargeback::where('vatly_id', 'chargeback_abc123')->firstOrFail();
        $this->assertSame(8182, $chargeback->subtotal);
        $this->assertSame(1718, $chargeback->tax_summary[0]['amount']);
        $this->assertSame('fraud', $chargeback->getReason());
        $this->assertFalse($chargeback->isReversed());
    }

    public function test_it_updates_a_chargeback_on_reversal_from_webhook(): void
    {
        $user = User::factory()->create(['vatly_id' => 'customer_abc']);

        Chargeback::create([
            'owner_type' => $user->getMorphClass(),
            'owner_id' => $user->getKey(),
            'vatly_id' => 'chargeback_rev1',
            'customer_id' => 'customer_abc',
            'original_order_id' => 'order_abc123',
            'status' => 'pending',
            'total' => 9900,
            'subtotal' => 8182,
            'currency' => 'EUR',
            'reason' => 'fraud',
            'testmode' => true,
        ]);

        $response = $this->postChargebackWebhook('order.chargeback_reversed', $this->buildApiChargeback([
            'id' => 'chargeback_rev1',
            'customerId' => 'customer_abc',
            'originalOrderId' => 'order_abc123',
            'status' => 'won',
            'reason' => 'fraud',
            'totalValue' => '99.00',
            'subtotalValue' => '81.82',
            'currency' => 'EUR',
            'taxRates' => [
                ['name' => 'VAT', 'percentage' => 21.0, 'taxablePercentage' => 100.0, 'amount' => '17.18'],
            ],
        ]));

        $response->assertStatus(201);
        $this->assertDatabaseCount('vatly_chargebacks', 1);

        $chargeback = Chargeback::where('vatly_id', 'chargeback_rev1')->firstOrFail();
        $this->assertSame('won', $chargeback->status);
        $this->assertTrue($chargeback->isReversed());
    }

    /**
     * The product-moderation webhooks (`one_off_product.*` and
     * `subscription_plan.*`) carry no customer and touch no local table. The
     * wrapper records every one in `vatly_webhook_calls` and forwards the typed
     * event — hydrated from the fat payload by vatly-api-php's
     * WebhookEventFactory — straight onto the event bus (pure passthrough via
     * {@see LaravelEventDispatcher}).
     *
     * @return array<string, array{0: string, 1: string, 2: class-string, 3: string}>
     */
    public static function productEventProvider(): array
    {
        return [
            'one_off_product.update_submitted' => ['one_off_product.update_submitted', 'one_off_product', OneOffProductUpdateSubmitted::class, 'oneOffProductId'],
            'one_off_product.update_approved' => ['one_off_product.update_approved', 'one_off_product', OneOffProductUpdateApproved::class, 'oneOffProductId'],
            'one_off_product.update_rejected' => ['one_off_product.update_rejected', 'one_off_product', OneOffProductUpdateRejected::class, 'oneOffProductId'],
            'one_off_product.archived' => ['one_off_product.archived', 'one_off_product', OneOffProductArchived::class, 'oneOffProductId'],
            'one_off_product.unarchived' => ['one_off_product.unarchived', 'one_off_product', OneOffProductUnarchived::class, 'oneOffProductId'],
            'subscription_plan.update_submitted' => ['subscription_plan.update_submitted', 'subscription_plan', SubscriptionPlanUpdateSubmitted::class, 'subscriptionPlanId'],
            'subscription_plan.update_approved' => ['subscription_plan.update_approved', 'subscription_plan', SubscriptionPlanUpdateApproved::class, 'subscriptionPlanId'],
            'subscription_plan.update_rejected' => ['subscription_plan.update_rejected', 'subscription_plan', SubscriptionPlanUpdateRejected::class, 'subscriptionPlanId'],
            'subscription_plan.archived' => ['subscription_plan.archived', 'subscription_plan', SubscriptionPlanArchived::class, 'subscriptionPlanId'],
            'subscription_plan.unarchived' => ['subscription_plan.unarchived', 'subscription_plan', SubscriptionPlanUnarchived::class, 'subscriptionPlanId'],
        ];
    }

    /**
     * @param  class-string  $eventClass
     */
    #[DataProvider('productEventProvider')]
    public function test_it_stores_and_dispatches_typed_product_events(string $eventName, string $entityType, string $eventClass, string $idProperty): void
    {
        Event::fake([$eventClass]);

        $entityId = $entityType.'_Vr8kQdFhSrG4Y3DnfsdqH';

        $this->postWebhookEvent($eventName, $entityId, $entityType, [
            'id' => $entityId,
            'resource' => $entityType,
            'testmode' => true,
            'name' => 'Premium License',
            'pendingUpdates' => ['name' => 'Premium License v2'],
            'updateStatus' => 'pending',
        ])->assertStatus(201);

        $this->assertDatabaseHas('vatly_webhook_calls', [
            'event_name' => $eventName,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'vatly_customer_id' => null,
        ]);

        Event::assertDispatched(
            $eventClass,
            fn (object $event): bool => $event->{$idProperty} === $entityId
                && $event->testmode === true,
        );
    }

    private function makeLocalOrder(string $vatlyId): Order
    {
        return Order::create([
            'vatly_id' => $vatlyId,
            'status' => 'pending',
            'total' => 9900,
            'currency' => 'EUR',
            'testmode' => true,
        ]);
    }
}
