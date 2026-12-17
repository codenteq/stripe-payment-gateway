<?php

namespace Webkul\Stripe\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Stripe\Checkout\Session;
use Stripe\Stripe as StripeClient;
use Webkul\Checkout\Facades\Cart;
use Webkul\Sales\Models\OrderPayment;
use Webkul\Sales\Repositories\InvoiceRepository;
use Webkul\Sales\Repositories\OrderRepository;
use Webkul\Sales\Transformers\OrderResource;
use Webkul\Stripe\Payment\Stripe;

class PaymentController extends Controller
{
    /**
     * Create a new controller instance.
     *
     * @return void
     */
    public function __construct(
        protected OrderRepository $orderRepository,
        protected InvoiceRepository $invoiceRepository,
        protected Stripe $stripe
    ) {
        //
    }

    /**
     * Redirects to the Stripe server.
     */
    public function redirect(): RedirectResponse
    {
        $cart = Cart::getCart();

        if (! $cart || $cart->items->isEmpty()) {
            return redirect()->route('shop.checkout.cart.index')
                ->with('error', 'Your shopping cart is empty.');
        }

        $apiKey = $this->stripe->getApiKey();

        if (empty($apiKey)) {
            return redirect()->route('shop.checkout.cart.index')
                ->with('error', 'Stripe payment gateway is not properly configured.');
        }

        $unitAmount = (int) round((float) $cart->grand_total * 100);

        if ($unitAmount <= 0) {
            return redirect()->route('shop.checkout.cart.index')
                ->with('error', 'Invalid order amount.');
        }

        StripeClient::setApiKey($apiKey);

        try {
            $checkoutSession = Session::create([
                'line_items'          => [[
                    'price_data' => [
                        'currency'     => strtolower((string) $cart->cart_currency_code),
                        'product_data' => [
                            'name' => 'Order #'.$cart->id,
                        ],
                        'unit_amount'  => $unitAmount,
                    ],
                    'quantity'   => 1,
                ]],
                'mode'                => 'payment',
                'client_reference_id' => (string) $cart->id,
                'metadata'            => [
                    'cart_id' => (string) $cart->id,
                ],
                'success_url'         => route('stripe.success').'?session_id={CHECKOUT_SESSION_ID}',
                'cancel_url'          => route('stripe.cancel'),
            ]);
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('shop.checkout.cart.index')
                ->with('error', 'Unable to initialize Stripe Checkout session.');
        }

        session([
            'stripe_checkout_session_id' => $checkoutSession->id,
            'stripe_cart_id'             => $cart->id,
        ]);

        return redirect()->away($checkoutSession->url);
    }

    /**
     * Verify Stripe Checkout session server-to-server before placing an order.
     */
    public function success(Request $request): RedirectResponse
    {
        $sessionId = (string) $request->query('session_id', '');
        $expectedSessionId = (string) session('stripe_checkout_session_id', '');

        if ($sessionId === '' || ($expectedSessionId !== '' && ! hash_equals($expectedSessionId, $sessionId))) {
            return redirect()->route('shop.checkout.cart.index')
                ->with('error', 'Invalid Stripe payment session.');
        }

        $lock = Cache::lock("stripe_session_{$sessionId}", 30);

        if (! $lock->get()) {
            return redirect()->route('shop.checkout.cart.index');
        }

        try {
            $completedOrderId = Cache::get("stripe_completed_{$sessionId}");

            if ($completedOrderId) {
                session()->flash('order_id', $completedOrderId);

                return redirect()->route('shop.checkout.onepage.success');
            }

            $cart = Cart::getCart();

            if (! $cart) {
                return redirect()->route('shop.checkout.cart.index');
            }

            $apiKey = $this->stripe->getApiKey();

            if (empty($apiKey)) {
                return redirect()->route('shop.checkout.cart.index')
                    ->with('error', 'Stripe payment gateway is not properly configured.');
            }

            StripeClient::setApiKey($apiKey);

            try {
                $checkoutSession = Session::retrieve($sessionId);
            } catch (\Throwable $e) {
                report($e);

                return redirect()->route('shop.checkout.cart.index')
                    ->with('error', 'Unable to verify Stripe payment session.');
            }

            $expectedAmount = (int) round((float) $cart->grand_total * 100);

            if (
                $checkoutSession->payment_status !== 'paid'
                || (string) $checkoutSession->client_reference_id !== (string) $cart->id
                || (int) $checkoutSession->amount_total !== $expectedAmount
            ) {
                logger()->warning('Stripe payment verification mismatch', [
                    'session_id'     => $sessionId,
                    'payment_status' => $checkoutSession->payment_status,
                    'cart_id'        => $cart->id,
                    'client_ref'     => $checkoutSession->client_reference_id,
                    'amount_total'   => $checkoutSession->amount_total,
                    'expected'       => $expectedAmount,
                ]);

                return redirect()->route('shop.checkout.cart.index')
                    ->with('error', 'Stripe payment verification failed.');
            }

            $data = (new OrderResource($cart))->jsonSerialize();

            $order = $this->orderRepository->create($data);

            OrderPayment::where('order_id', $order['id'])->update([
                'additional' => json_encode([
                    'session_id'     => $checkoutSession->id,
                    'payment_intent' => $checkoutSession->payment_intent,
                ]),
            ]);

            if ($order->canInvoice()) {
                $this->invoiceRepository->create($this->prepareInvoiceData($order));
            }

            Cart::deActivateCart();

            Cache::put("stripe_completed_{$sessionId}", $order->id, now()->addHours(2));
            session()->forget(['stripe_checkout_session_id', 'stripe_cart_id']);

            session()->flash('order_id', $order->id);

            return redirect()->route('shop.checkout.onepage.success');
        } finally {
            $lock->release();
        }
    }

    /**
     * Redirect to the cart page when Stripe payment is cancelled.
     */
    public function failure(): RedirectResponse
    {
        session()->forget(['stripe_checkout_session_id', 'stripe_cart_id']);
        session()->flash('error', 'Stripe payment was cancelled or failed.');

        return redirect()->route('shop.checkout.cart.index');
    }

    /**
     * Prepares order's invoice data for creation.
     */
    protected function prepareInvoiceData($order): array
    {
        $invoiceData = [
            'order_id' => $order->id,
            'invoice'  => ['items' => []],
        ];

        foreach ($order->items as $item) {
            $invoiceData['invoice']['items'][$item->id] = $item->qty_to_invoice;
        }

        return $invoiceData;
    }
}
