<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CommerceSetting;
use App\Models\Order;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    private const ORDER_RELATIONS = ['user', 'products', 'packs'];

    public function index(): JsonResponse
    {
        $user = Auth::user();
        $query = Order::with(self::ORDER_RELATIONS)
            ->where('status', '!=', 'in_cart');

        if (! $this->isAdmin($user)) {
            $query->where('user_id', $user->id);
        }

        return response()->json($query->get());
    }

    public function indexWithTrashed(): JsonResponse
    {
        $user = Auth::user();
        $query = Order::withTrashed()
            ->with(self::ORDER_RELATIONS)
            ->where('status', '!=', 'in_cart');

        if (! $this->isAdmin($user)) {
            $query->where('user_id', $user->id);
        }

        return response()->json($query->get());
    }

    public function show(int $id): JsonResponse
    {
        $user = Auth::user();
        $order = Order::with(self::ORDER_RELATIONS)->findOrFail($id);

        if (! $this->isAdmin($user) && $order->user_id !== $user->id) {
            return response()->json(['message' => 'No autorizado'], 403);
        }

        return response()->json($order);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $order = Order::findOrFail($id);
        $validated = $request->validate([
            'status' => 'sometimes|string',
            'installation_scheduled_at' => 'nullable|date',
            'customer_name' => 'sometimes|nullable|string',
            'customer_last_name_one' => 'sometimes|nullable|string',
            'customer_last_name_second' => 'sometimes|nullable|string',
            'customer_dni' => 'sometimes|nullable|string',
            'customer_phone' => 'sometimes|nullable|string',
            'customer_email' => 'sometimes|nullable|email',
            'customer_address' => 'sometimes|nullable|string',
            'customer_zip_code' => 'sometimes|nullable|string',
            'customer_province' => 'sometimes|nullable|string',
            'customer_country' => 'sometimes|nullable|string',
            'billing_address' => 'sometimes|nullable|string',
            'billing_zip_code' => 'sometimes|nullable|string',
            'billing_province' => 'sometimes|nullable|string',
            'billing_country' => 'sometimes|nullable|string',
            'shipping_address' => 'sometimes|nullable|string',
            'shipping_zip_code' => 'sometimes|nullable|string',
            'shipping_province' => 'sometimes|nullable|string',
            'shipping_country' => 'sometimes|nullable|string',
            'installation_address' => 'sometimes|nullable|string',
            'installation_zip_code' => 'sometimes|nullable|string',
            'installation_province' => 'sometimes|nullable|string',
            'installation_country' => 'sometimes|nullable|string',
            'payment_method' => 'sometimes|in:paypal,card,bizum,bank_transfer',
        ]);

        DB::beginTransaction();

        try {
            $oldStatus = $order->status;
            $newStatus = $request->status ?? $oldStatus;

            if ($oldStatus === 'in_cart' && ($newStatus === 'pending' || $newStatus === 'installation_pending')) {
                [$subtotalGross, $hasInstallation, $installationSubtotalGross] = $this->calculatePricingFromExistingOrder($order);
                $pricing = $this->resolveCheckoutPricing($subtotalGross, $hasInstallation, $installationSubtotalGross);

                $validated['status'] = $hasInstallation ? 'installation_pending' : 'pending';
                $validated['subtotal'] = $pricing['subtotal'];
                $validated['shipping_price'] = $pricing['shipping_price'];
                $validated['installation_price'] = $pricing['installation_price'];
            }

            if ($newStatus === 'shipped' && ! $order->shipped_at) {
                $validated['shipped_at'] = now();
            }

            if ($newStatus === 'installation_confirmed' && isset($validated['installation_scheduled_at'])) {
                $validated['status'] = 'installation_confirmed';
            }

            $order->update($validated);

            if ($oldStatus === 'in_cart' && $order->status !== 'in_cart') {
                $this->decrementOrderStock($order);
            }

            $this->archiveOtherActiveCarts($order);

            DB::commit();

            return response()->json($this->loadOrderRelations($order));
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json(['message' => $e->getMessage()], 500);
        }
    }

    public function destroy(int $id): JsonResponse
    {
        $order = Order::findOrFail($id);
        $order->delete();

        return response()->json(['message' => 'Eliminado']);
    }

    public function restore(int $id): JsonResponse
    {
        $order = Order::withTrashed()->findOrFail($id);
        $order->restore();

        return response()->json(['message' => 'Restaurado', 'order' => $order]);
    }

    public function forceDelete(int $id): JsonResponse
    {
        $order = Order::withTrashed()->findOrFail($id);
        $order->forceDelete();

        return response()->json(['message' => 'Eliminado permanente']);
    }

    private function isAdmin($user): bool
    {
        return $user->role === 'admin' || $user->role === 1;
    }

    private function loadOrderRelations(Order $order): Order
    {
        return $order->load(self::ORDER_RELATIONS);
    }

    private function calculatePricingFromExistingOrder(Order $order): array
    {
        $order->loadMissing(['products', 'packs']);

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

    private function getProductSalePrice(Product $product): float
    {
        $price = (float) $product->price;
        $discount = (float) ($product->discount ?? 0);

        return $discount <= 0 ? $price : $price * (1 - ($discount / 100));
    }
}
