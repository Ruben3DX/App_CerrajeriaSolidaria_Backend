<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\OrderPurchaseConfirmation;
use App\Models\CommerceSetting;
use App\Models\Order;
use App\Models\Pack;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Stripe\Checkout\Session as StripeCheckoutSession;
use Stripe\StripeClient;

class CheckoutController extends Controller
{
    private const ORDER_RELATIONS = ['products', 'packs'];

    public function checkout(Request $request): JsonResponse
    {
        $validated = $request->validate($this->checkoutPayloadRules([
            'order.payment_method' => 'required|in:paypal,card,bizum,bank_transfer',
        ]));

        DB::beginTransaction();

        try {
            $order = $this->createOrderFromCheckoutPayload($validated, $this->resolveCheckoutUser()?->id, false);

            DB::commit();

            $this->sendPurchaseConfirmationEmail($order);

            return response()->json($this->loadOrderRelations($order), 201);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Error checkout: '.$e->getMessage());

            return response()->json(['message' => $e->getMessage()], 500);
        }
    }

    public function createStripeCheckoutSession(Request $request): JsonResponse
    {
        $validated = $request->validate($this->checkoutPayloadRules([
            'order.payment_method' => 'required|in:card',
            'success_url' => ['required', 'string', 'max:2048', 'regex:/^https?:\/\/.+/i'],
            'cancel_url' => ['required', 'string', 'max:2048', 'regex:/^https?:\/\/.+/i'],
            'cart_order_id' => 'nullable|integer|exists:orders,id',
        ]));

        $this->ensureStripeIsConfigured();

        DB::beginTransaction();

        try {
            $order = $this->upsertStripeDraftOrder($validated);
            $session = $this->createStripeCardCheckoutSession($order, $validated);

            $order->update([
                'payment_method' => 'card',
                'stripe_checkout_session_id' => $session->id,
                'stripe_payment_status' => $session->payment_status,
                'stripe_payment_intent_id' => is_string($session->payment_intent) ? $session->payment_intent : null,
                'stripe_paid_at' => null,
            ]);

            DB::commit();

            return response()->json([
                'id' => $session->id,
                'url' => $session->url,
                'payment_status' => $session->payment_status,
                'order_id' => $order->id,
            ], 201);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Error Stripe checkout session: '.$e->getMessage());

            return response()->json(['message' => $e->getMessage()], 500);
        }
    }

    public function confirmStripeCheckoutSession(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'session_id' => 'required|string',
        ]);

        $this->ensureStripeIsConfigured();

        $session = $this->stripeClient()->checkout->sessions->retrieve($validated['session_id'], []);
        [$order, $shouldSendConfirmation] = $this->syncStripeOrderFromSession($session);

        if ($shouldSendConfirmation) {
            $this->sendPurchaseConfirmationEmail($order);
        }

        return response()->json([
            'session_id' => $session->id,
            'status' => $session->status,
            'payment_status' => $session->payment_status,
            'order' => $this->loadOrderRelations($order),
        ]);
    }

    private function checkoutPayloadRules(array $extraRules = []): array
    {
        return array_merge([
            'customer.name' => 'required|string',
            'customer.last_name_one' => 'required|string',
            'customer.last_name_second' => 'nullable|string',
            'customer.dni' => 'nullable|string',
            'customer.phone' => 'nullable|string',
            'customer.email' => 'required|email',
            'customer.address' => 'required|string',
            'customer.zip_code' => 'required|string',
            'customer.province' => 'nullable|string',
            'customer.country' => 'nullable|string',
            'customer.billing_address' => 'nullable|string',
            'customer.billing_zip_code' => 'nullable|string',
            'customer.billing_province' => 'nullable|string',
            'customer.billing_country' => 'nullable|string',
            'order.shipping_address' => 'required|string',
            'order.shipping_zip_code' => 'nullable|string',
            'order.shipping_province' => 'nullable|string',
            'order.shipping_country' => 'nullable|string',
            'order.billing_address' => 'nullable|string',
            'order.billing_zip_code' => 'nullable|string',
            'order.billing_province' => 'nullable|string',
            'order.billing_country' => 'nullable|string',
            'order.installation_address' => 'nullable|string',
            'order.installation_zip_code' => 'nullable|string',
            'order.installation_province' => 'nullable|string',
            'order.installation_country' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.type' => 'required|in:product,pack',
            'items.*.id' => 'required|integer',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.installation_requested' => 'nullable|boolean',
            'items.*.keys_requested' => 'nullable|boolean',
            'items.*.keys_quantity' => 'nullable|integer|min:1',
            'items.*.products' => 'nullable|array',
            'items.*.products.*.id' => 'required_with:items.*.products|integer',
            'items.*.products.*.pivot.installation_requested' => 'nullable|boolean',
            'items.*.products.*.pivot.keys_requested' => 'nullable|boolean',
            'items.*.products.*.pivot.keys_quantity' => 'nullable|integer|min:1',
        ], $extraRules);
    }

    private function createOrderFromCheckoutPayload(array $validated, ?int $userId, bool $asDraft): Order
    {
        [$productPivotData, $packPivotData, $subtotalGross, $hasInstallation, $installationSubtotalGross] = $this->buildOrderItemPayloads($validated['items']);
        $pricing = $this->resolveCheckoutPricing($subtotalGross, $hasInstallation, $installationSubtotalGross);

        $order = Order::create($this->buildOrderAttributes($validated['customer'], $validated['order'], $pricing, [
            'user_id' => $userId,
            'status' => $asDraft ? 'in_cart' : $this->resolveFinalStatus($hasInstallation),
        ]));

        foreach ($productPivotData as $entry) {
            $order->products()->attach($entry['id'], $entry['pivot']);
        }

        foreach ($packPivotData as $id => $pivot) {
            $order->packs()->attach($id, $pivot);
        }

        if (! $asDraft) {
            $this->decrementOrderStock($order);
        }

        $this->archiveOtherActiveCarts($order);

        return $order;
    }

    private function upsertStripeDraftOrder(array $validated): Order
    {
        $user = $this->resolveCheckoutUser();

        if ($user) {
            $order = Order::with(self::ORDER_RELATIONS)
                ->where('user_id', $user->id)
                ->where('status', 'in_cart')
                ->when($validated['cart_order_id'] ?? null, fn ($query, $orderId) => $query->whereKey($orderId))
                ->latest()
                ->firstOrFail();

            [$subtotalGross, $hasInstallation, $installationSubtotalGross] = $this->calculatePricingFromExistingOrder($order);
            $pricing = $this->resolveCheckoutPricing($subtotalGross, $hasInstallation, $installationSubtotalGross);

            $order->update($this->buildOrderAttributes($validated['customer'], $validated['order'], $pricing, [
                'payment_method' => 'card',
                'stripe_payment_status' => 'unpaid',
                'stripe_payment_intent_id' => null,
                'stripe_paid_at' => null,
            ]));

            return $order->fresh(self::ORDER_RELATIONS);
        }

        return $this->createOrderFromCheckoutPayload($validated, null, true);
    }

    private function resolveCheckoutUser()
    {
        return Auth::guard('sanctum')->user() ?? Auth::user();
    }

    private function buildOrderItemPayloads(array $items): array
    {
        $hasInstallation = false;
        $subtotalGross = 0;
        $installationSubtotalGross = 0;
        $productPivotData = [];
        $packPivotData = [];

        foreach ($items as $item) {
            if ($item['type'] === 'product') {
                $product = Product::findOrFail($item['id']);
                $quantity = (int) $item['quantity'];
                $keysRequested = $product->price_keys > 0 && (bool) ($item['keys_requested'] ?? false);
                $keysQuantity = $keysRequested ? (int) ($item['keys_quantity'] ?? 1) : 1;
                $isInstallationRequested = $product->is_installable && (bool) ($item['installation_requested'] ?? false);

                if ($isInstallationRequested) {
                    $hasInstallation = true;
                    $installationSubtotalGross += $this->getProductSalePrice($product) * $quantity;
                }

                $subtotalGross += $this->getProductSalePrice($product) * $quantity;

                if ($keysRequested) {
                    $subtotalGross += (float) $product->price_keys * $keysQuantity;
                }

                $productPivotData[] = [
                    'id' => $item['id'],
                    'pivot' => [
                        'quantity' => $quantity,
                        'installation_requested' => $isInstallationRequested,
                        'keys_requested' => $keysRequested,
                        'keys_quantity' => $keysQuantity,
                    ],
                ];

                continue;
            }

            $pack = Pack::with('products')->findOrFail($item['id']);
            $quantity = (int) $item['quantity'];
            $subtotalGross += (float) $pack->total_price * $quantity;
            $packPivotData[$item['id']] = ['quantity' => $quantity];
            $packProductsById = collect($item['products'] ?? [])->keyBy('id');

            foreach ($pack->products as $product) {
                $packProductPivot = ($packProductsById->get($product->id, []))['pivot'] ?? [];
                $isInstallationRequested = $product->is_installable && (bool) ($packProductPivot['installation_requested'] ?? false);
                $keysRequested = $product->price_keys > 0 && (bool) ($packProductPivot['keys_requested'] ?? false);
                $keysQuantity = $keysRequested ? (int) ($packProductPivot['keys_quantity'] ?? 1) : 1;

                if ($isInstallationRequested) {
                    $hasInstallation = true;
                    $installationSubtotalGross += $this->getProductSalePrice($product) * $quantity;
                }

                if ($keysRequested) {
                    $subtotalGross += (float) $product->price_keys * $keysQuantity;
                }

                $productPivotData[] = [
                    'id' => $product->id,
                    'pivot' => [
                        'quantity' => $quantity,
                        'installation_requested' => $isInstallationRequested,
                        'keys_requested' => $keysRequested,
                        'keys_quantity' => $keysQuantity,
                        'pack_id' => $pack->id,
                    ],
                ];
            }
        }

        return [$productPivotData, $packPivotData, $subtotalGross, $hasInstallation, $installationSubtotalGross];
    }

    private function calculatePricingFromExistingOrder(Order $order): array
    {
        $order->loadMissing(self::ORDER_RELATIONS);

        $subtotalGross = 0;
        $hasInstallation = false;
        $installationSubtotalGross = 0;

        foreach ($order->products as $product) {
            if ($product->pivot->pack_id === null) {
                $subtotalGross += $this->getProductSalePrice($product) * (int) $product->pivot->quantity;
            }

            if ((bool) ($product->pivot->keys_requested ?? false) && (float) $product->price_keys > 0) {
                $subtotalGross += (float) $product->price_keys * (int) ($product->pivot->keys_quantity ?? 1);
            }

            if ((bool) $product->pivot->installation_requested) {
                $hasInstallation = true;
                $installationSubtotalGross += $this->getProductSalePrice($product) * (int) $product->pivot->quantity;
            }
        }

        foreach ($order->packs as $pack) {
            $subtotalGross += (float) $pack->total_price * (int) $pack->pivot->quantity;
        }

        return [$subtotalGross, $hasInstallation, $installationSubtotalGross];
    }

    private function resolveCheckoutPricing(float $subtotalGross, bool $hasInstallation, float $installationSubtotalGross): array
    {
        $settings = CommerceSetting::current();

        return [
            'subtotal' => round($subtotalGross, 2),
            'shipping_price' => $hasInstallation ? 0 : (float) $settings->shipping_price,
            'installation_price' => $hasInstallation ? $settings->resolveInstallationPrice($installationSubtotalGross) : 0,
        ];
    }

    private function buildOrderAttributes(array $customer, array $orderData, array $pricing, array $overrides = []): array
    {
        return array_merge([
            'customer_name' => $customer['name'],
            'customer_last_name_one' => $customer['last_name_one'],
            'customer_last_name_second' => $customer['last_name_second'] ?? null,
            'customer_dni' => $customer['dni'] ?? null,
            'customer_phone' => $customer['phone'] ?? null,
            'customer_email' => $customer['email'],
            'customer_address' => $customer['address'],
            'customer_zip_code' => $customer['zip_code'],
            'customer_province' => $customer['province'] ?? null,
            'customer_country' => $customer['country'] ?? 'España',
            'billing_address' => $orderData['billing_address'] ?? null,
            'billing_zip_code' => $orderData['billing_zip_code'] ?? null,
            'billing_province' => $orderData['billing_province'] ?? null,
            'billing_country' => $orderData['billing_country'] ?? 'España',
            'shipping_address' => $orderData['shipping_address'],
            'shipping_zip_code' => $orderData['shipping_zip_code'] ?? null,
            'shipping_province' => $orderData['shipping_province'] ?? null,
            'shipping_country' => $orderData['shipping_country'] ?? 'España',
            'installation_address' => $orderData['installation_address'] ?? null,
            'installation_zip_code' => $orderData['installation_zip_code'] ?? null,
            'installation_province' => $orderData['installation_province'] ?? null,
            'installation_country' => $orderData['installation_country'] ?? 'España',
            'payment_method' => $orderData['payment_method'],
            'subtotal' => $pricing['subtotal'],
            'shipping_price' => $pricing['shipping_price'],
            'installation_price' => $pricing['installation_price'],
        ], $overrides);
    }

    private function resolveFinalStatus(bool $hasInstallation): string
    {
        return $hasInstallation ? 'installation_pending' : 'pending';
    }

    private function createStripeCardCheckoutSession(Order $order, array $validated)
    {
        return $this->stripeClient()->checkout->sessions->create([
            'mode' => 'payment',
            'payment_method_types' => ['card'],
            'customer_email' => $order->customer_email,
            'success_url' => $validated['success_url'],
            'cancel_url' => $validated['cancel_url'],
            'line_items' => $this->buildStripeLineItems($order),
            'metadata' => [
                'order_id' => (string) $order->id,
            ],
            'payment_intent_data' => [
                'metadata' => [
                    'order_id' => (string) $order->id,
                ],
            ],
            'billing_address_collection' => 'required',
            'locale' => 'es',
        ]);
    }

    private function buildStripeLineItems(Order $order): array
    {
        $order->loadMissing(['products.category', 'packs']);

        $lineItems = [];

        foreach ($order->products as $product) {
            if ($product->pivot->pack_id === null) {
                $lineItems[] = [
                    'price_data' => [
                        'currency' => 'eur',
                        'unit_amount' => (int) round($this->getProductSalePrice($product) * 100),
                        'product_data' => [
                            'name' => $product->name,
                            'description' => $product->category?->name,
                        ],
                    ],
                    'quantity' => (int) $product->pivot->quantity,
                ];
            }

            if ((bool) ($product->pivot->keys_requested ?? false) && (float) $product->price_keys > 0) {
                $lineItems[] = [
                    'price_data' => [
                        'currency' => 'eur',
                        'unit_amount' => (int) round((float) $product->price_keys * 100),
                        'product_data' => [
                            'name' => 'Claus extra - '.$product->name,
                            'description' => $product->pivot->pack_id !== null ? 'Copia/addicional de claus del pack' : 'Copia/addicional de claus',
                        ],
                    ],
                    'quantity' => (int) ($product->pivot->keys_quantity ?? 1),
                ];
            }
        }

        foreach ($order->packs as $pack) {
            $lineItems[] = [
                'price_data' => [
                    'currency' => 'eur',
                    'unit_amount' => (int) round((float) $pack->total_price * 100),
                    'product_data' => [
                        'name' => $pack->name,
                        'description' => 'Pack',
                    ],
                ],
                'quantity' => (int) $pack->pivot->quantity,
            ];
        }

        if ((float) $order->shipping_price > 0) {
            $lineItems[] = [
                'price_data' => [
                    'currency' => 'eur',
                    'unit_amount' => (int) round((float) $order->shipping_price * 100),
                    'product_data' => [
                        'name' => 'Enviament',
                    ],
                ],
                'quantity' => 1,
            ];
        }

        if ((float) $order->installation_price > 0) {
            $lineItems[] = [
                'price_data' => [
                    'currency' => 'eur',
                    'unit_amount' => (int) round((float) $order->installation_price * 100),
                    'product_data' => [
                        'name' => 'Instal·lació',
                    ],
                ],
                'quantity' => 1,
            ];
        }

        return $lineItems;
    }

    private function syncStripeOrderFromSession(StripeCheckoutSession $session): array
    {
        $order = Order::where('stripe_checkout_session_id', $session->id)
            ->when(isset($session->metadata->order_id), fn ($query) => $query->orWhere('id', (int) $session->metadata->order_id))
            ->firstOrFail();

        return DB::transaction(function () use ($order, $session) {
            $order = Order::with(self::ORDER_RELATIONS)->lockForUpdate()->findOrFail($order->id);
            $previousStatus = $order->status;

            $updatePayload = [
                'stripe_checkout_session_id' => $session->id,
                'stripe_payment_intent_id' => is_string($session->payment_intent) ? $session->payment_intent : null,
                'stripe_payment_status' => $session->payment_status,
                'payment_method' => 'card',
            ];

            if ($session->payment_status === 'paid') {
                [, $hasInstallation] = $this->calculatePricingFromExistingOrder($order);
                $updatePayload['stripe_paid_at'] = now();
                $updatePayload['status'] = $this->resolveFinalStatus($hasInstallation);
            }

            $order->update($updatePayload);

            $shouldSendConfirmation = false;

            if ($previousStatus === 'in_cart' && $order->status !== 'in_cart') {
                $this->decrementOrderStock($order);
                $shouldSendConfirmation = true;
            }

            $this->archiveOtherActiveCarts($order);

            return [$order->fresh(self::ORDER_RELATIONS), $shouldSendConfirmation];
        });
    }

    private function sendPurchaseConfirmationEmail(Order $order): void
    {
        if (empty($order->customer_email)) {
            return;
        }

        try {
            $albaranUrl = URL::temporarySignedRoute(
                'albaranes.public-download',
                now()->addDays(30),
                ['id' => $order->id]
            );

            Mail::to($order->customer_email)->send(new OrderPurchaseConfirmation(
                $order->fresh(self::ORDER_RELATIONS),
                $albaranUrl
            ));
        } catch (\Throwable $e) {
            Log::error('Error sending purchase confirmation email: '.$e->getMessage(), [
                'order_id' => $order->id,
                'email' => $order->customer_email,
            ]);
        }
    }

    private function decrementOrderStock(Order $order): void
    {
        $order->loadMissing(['products']);

        $quantitiesByProduct = [];

        foreach ($order->products as $product) {
            $quantity = (int) ($product->pivot->quantity ?? 0);

            if ($quantity <= 0) {
                continue;
            }

            $quantitiesByProduct[(int) $product->id] = ($quantitiesByProduct[(int) $product->id] ?? 0) + $quantity;
        }

        foreach ($quantitiesByProduct as $productId => $quantity) {
            Product::query()->whereKey($productId)->decrement('stock', $quantity);
        }
    }

    private function archiveOtherActiveCarts(Order $order): void
    {
        if (! $order->user_id || $order->status === 'in_cart') {
            return;
        }

        Order::query()
            ->where('user_id', $order->user_id)
            ->where('status', 'in_cart')
            ->whereKeyNot($order->id)
            ->delete();
    }

    private function loadOrderRelations(Order $order): Order
    {
        return $order->load(self::ORDER_RELATIONS);
    }

    private function ensureStripeIsConfigured(): void
    {
        if (! class_exists(StripeClient::class)) {
            throw ValidationException::withMessages([
                'stripe' => 'Falta instalar stripe/stripe-php al backend antes de activar pagos con tarjeta.',
            ]);
        }

        if ((string) config('services.stripe.secret') === '') {
            throw ValidationException::withMessages([
                'stripe' => 'Configura STRIPE_SECRET_KEY al backend abans d\'iniciar pagaments amb targeta.',
            ]);
        }
    }

    private function stripeClient(): StripeClient
    {
        return new StripeClient((string) config('services.stripe.secret'));
    }

    private function getProductSalePrice(Product $product): float
    {
        $price = (float) $product->price;
        $discount = (float) ($product->discount ?? 0);

        return $discount <= 0 ? $price : $price * (1 - ($discount / 100));
    }
}
