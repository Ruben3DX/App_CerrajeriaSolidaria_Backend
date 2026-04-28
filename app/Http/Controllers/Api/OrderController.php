<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CommerceSetting;
use App\Models\Order;
use App\Models\Pack;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class OrderController extends Controller
{
    public function index(): JsonResponse
    {
        $user = Auth::user();
        $query = Order::with(['user', 'products', 'packs']);
        if ($user->role !== 'admin' && $user->role !== 1) {
            $query->where('user_id', $user->id);
        }
        return response()->json($query->get());
    }

    public function indexWithTrashed(): JsonResponse
    {
        $user = Auth::user();
        $query = Order::withTrashed()->with(['user', 'products', 'packs']);
        if ($user->role !== 'admin' && $user->role !== 1) {
            $query->where('user_id', $user->id);
        }
        return response()->json($query->get());
    }

    public function show(int $id): JsonResponse
    {
        $user = Auth::user();
        $order = Order::with(['user', 'products', 'packs'])->findOrFail($id);
        if ($user->role !== 'admin' && $user->role !== 1 && $order->user_id !== $user->id) {
            return response()->json(['message' => 'No autorizado'], 403);
        }
        return response()->json($order);
    }

    public function cart(): JsonResponse
    {
        $user = Auth::user();
        $cart = Order::with(['products.category', 'products.images', 'packs.images', 'packs.products'])
            ->where('user_id', $user->id)
            ->where('status', 'in_cart')
            ->latest()
            ->first();
        return response()->json($cart);
    }

    public function addProductToCart(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'product_id' => 'required|exists:products,id',
            'quantity' => 'required|integer|min:1',
            'installation_requested' => 'nullable|boolean',
            'keys_requested' => 'nullable|boolean',
            'keys_quantity' => 'nullable|integer|min:1',
        ]);

        $user = Auth::user();
        $product = Product::findOrFail($validated['product_id']);
        $order = $this->getOrCreateCart($user);

        if ($order->products()->where('products.id', $product->id)->whereNull('pack_id')->exists()) {
            return response()->json(['added' => false, 'message' => 'Ja és al carret.', 'order' => $order->load(['products', 'packs'])]);
        }

        $order->products()->attach($product->id, [
            'quantity' => $validated['quantity'],
            'installation_requested' => $product->is_installable && (bool)($validated['installation_requested'] ?? false),
            'keys_requested' => $product->price_keys > 0 && (bool)($validated['keys_requested'] ?? false),
            'keys_quantity' => $validated['keys_quantity'] ?? 1,
        ]);

        return response()->json(['added' => true, 'order' => $order->load(['products', 'packs'])]);
    }

    public function addPackToCart(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'pack_id' => 'required|exists:packs,id',
            'quantity' => 'required|integer|min:1',
        ]);

        $user = Auth::user();
        $pack = Pack::with('products')->findOrFail($validated['pack_id']);
        $order = $this->getOrCreateCart($user);

        if ($order->packs()->where('packs.id', $pack->id)->exists()) {
            return response()->json(['added' => false, 'message' => 'Ja és al carret.', 'order' => $order->load(['products', 'packs'])]);
        }

        $order->packs()->attach($pack->id, ['quantity' => $validated['quantity']]);
        foreach ($pack->products as $product) {
            $order->products()->attach($product->id, [
                'quantity' => $validated['quantity'],
                'installation_requested' => false,
                'keys_requested' => false,
                'keys_quantity' => 1,
                'pack_id' => $pack->id,
            ]);
        }

        return response()->json(['added' => true, 'order' => $order->load(['products', 'packs'])]);
    }

    private function getOrCreateCart($user)
    {
        $order = Order::where('user_id', $user->id)->where('status', 'in_cart')->latest()->first();
        if (!$order) {
            $order = Order::create(['user_id' => $user->id, 'status' => 'in_cart', 'shipping_address' => $user->shipping_address ?? 'Pendent de confirmar', 'payment_method' => 'bizum']);
        }
        return $order;
    }

    public function checkout(Request $request): JsonResponse
    {
        $validated = $request->validate([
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
            'order.payment_method' => 'required|in:paypal,card,bizum,bank_transfer',
            'items' => 'required|array',
        ]);

        DB::beginTransaction();
        try {
            $hasInstallation = false;
            $subtotalGross = 0;
            $productPivotData = [];
            $packPivotData = [];

            foreach ($request->items as $item) {
                if ($item['type'] === 'product') {
                    $product = Product::findOrFail($item['id']);
                    $isInst = (bool)($item['installation_requested'] ?? false);
                    if ($isInst) $hasInstallation = true;
                    $subtotalGross += ($this->getProductSalePrice($product) * $item['quantity']);
                    $productPivotData[] = [
                        'id' => $item['id'],
                        'pivot' => [
                            'quantity' => $item['quantity'],
                            'installation_requested' => $isInst,
                            'keys_requested' => (bool)($item['keys_requested'] ?? false),
                            'keys_quantity' => $item['keys_quantity'] ?? 1
                        ]
                    ];
                } else {
                    $pack = Pack::with('products')->findOrFail($item['id']);
                    $subtotalGross += ($pack->total_price * $item['quantity']);
                    $packPivotData[$item['id']] = ['quantity' => $item['quantity']];
                    foreach ($pack->products as $p) {
                        $pInst = false;
                        $pKeysReq = false;
                        $pKeysQty = 1;
                        if (isset($item['products'])) {
                            foreach ($item['products'] as $pReq) {
                                if ($pReq['id'] == $p->id) {
                                    $pInst = !empty($pReq['pivot']['installation_requested']);
                                    if ($pInst) $hasInstallation = true;
                                    $pKeysReq = !empty($pReq['pivot']['keys_requested']);
                                    $pKeysQty = $pReq['pivot']['keys_quantity'] ?? 1;
                                }
                            }
                        }
                        $productPivotData[] = [
                            'id' => $p->id,
                            'pivot' => [
                                'quantity' => $item['quantity'],
                                'installation_requested' => $pInst,
                                'keys_requested' => $pKeysReq,
                                'keys_quantity' => $pKeysQty,
                                'pack_id' => $pack->id
                            ]
                        ];
                    }
                }
            }

            $settings = CommerceSetting::current();
            $customer = $request->customer;
            $orderData = $request->order;

            $order = Order::create([
                'user_id' => Auth::id(),
                'status' => $hasInstallation ? 'installation_pending' : 'pending',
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
                'shipping_price' => $hasInstallation ? 0 : $settings->shipping_price,
                'installation_price' => $hasInstallation ? $settings->resolveInstallationPrice($subtotalGross) : 0,
            ]);

            foreach ($productPivotData as $entry) { $order->products()->attach($entry['id'], $entry['pivot']); }
            foreach ($packPivotData as $id => $pivot) { $order->packs()->attach($id, $pivot); }

            DB::commit();
            return response()->json($order->load(['products', 'packs']), 201);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Error checkout: " . $e->getMessage());
            return response()->json(['message' => $e->getMessage()], 500);
        }
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $order = Order::findOrFail($id);
        $validated = $request->validate([
            'status' => 'sometimes|string',
            'installation_scheduled_at' => 'nullable|date',
        ]);

        DB::beginTransaction();
        try {
            $oldStatus = $order->status;
            $newStatus = $request->status ?? $oldStatus;

            if ($oldStatus === 'in_cart' && ($newStatus === 'pending' || $newStatus === 'installation_pending')) {
                $hasInstallation = $order->products()->where('installation_requested', true)->exists();
                $subtotalGross = 0;
                foreach ($order->products()->whereNull('pack_id')->get() as $p) $subtotalGross += ($this->getProductSalePrice($p) * $p->pivot->quantity);
                foreach ($order->packs as $p) $subtotalGross += ($p->total_price * $p->pivot->quantity);
                $settings = CommerceSetting::current();
                $validated['status'] = $hasInstallation ? 'installation_pending' : 'pending';
                $validated['shipping_price'] = $hasInstallation ? 0 : $settings->shipping_price;
                $validated['installation_price'] = $hasInstallation ? $settings->resolveInstallationPrice($subtotalGross) : 0;
            }

            if ($newStatus === 'shipped' && !$order->shipped_at) $validated['shipped_at'] = now();
            if ($newStatus === 'installation_confirmed' && isset($validated['installation_scheduled_at'])) {
                $validated['status'] = 'installation_confirmed';
            }

            $order->update($validated);
            DB::commit();
            return response()->json($order->load(['products', 'packs']));
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['message' => $e->getMessage()], 500);
        }
    }

    public function updateCartProduct(Request $request, int $productId): JsonResponse
    {
        $order = $this->getOrCreateCart(Auth::user());
        $packId = $request->pack_id;
        
        $query = DB::table('order_products')
            ->where('order_id', $order->id)
            ->where('product_id', $productId);
            
        if ($packId) {
            $query->where('pack_id', $packId);
        } else {
            $query->whereNull('pack_id');
        }

        $updateData = $request->only(['quantity', 'installation_requested', 'keys_requested', 'keys_quantity']);
        // Asegurar tipos correctos para evitar errores de BD
        if (isset($updateData['installation_requested'])) $updateData['installation_requested'] = (bool)$updateData['installation_requested'];
        if (isset($updateData['keys_requested'])) $updateData['keys_requested'] = (bool)$updateData['keys_requested'];

        $query->update($updateData);

        return response()->json($order->load(['products.category', 'products.images', 'packs.images', 'packs.products']));
    }

    public function updateCartPack(Request $request, int $packId): JsonResponse
    {
        $order = $this->getOrCreateCart(Auth::user());
        $qty = $request->quantity;

        $order->packs()->updateExistingPivot($packId, ['quantity' => $qty]);
        DB::table('order_products')
            ->where('order_id', $order->id)
            ->where('pack_id', $packId)
            ->update(['quantity' => $qty]);

        return response()->json($order->load(['products.category', 'products.images', 'packs.images', 'packs.products']));
    }

    public function removeCartProduct(Request $request, int $productId): JsonResponse
    {
        $order = $this->getOrCreateCart(Auth::user());
        $packId = $request->pack_id;

        $query = DB::table('order_products')
            ->where('order_id', $order->id)
            ->where('product_id', $productId);
            
        if ($packId) {
            $query->where('pack_id', $packId);
        } else {
            $query->whereNull('pack_id');
        }

        $query->delete();

        return response()->json($order->load(['products.category', 'products.images', 'packs.images', 'packs.products']));
    }

    public function removeCartPack(int $packId): JsonResponse
    {
        $order = $this->getOrCreateCart(Auth::user());
        DB::table('order_products')
            ->where('order_id', $order->id)
            ->where('pack_id', $packId)
            ->delete();
            
        $order->packs()->detach($packId);
        
        return response()->json($order->load(['products.category', 'products.images', 'packs.images', 'packs.products']));
    }

    public function destroy(int $id): JsonResponse { $order = Order::findOrFail($id); $order->delete(); return response()->json(['message' => 'Eliminado']); }
    public function restore(int $id): JsonResponse { $order = Order::withTrashed()->findOrFail($id); $order->restore(); return response()->json(['message' => 'Restaurado', 'order' => $order]); }
    public function forceDelete(int $id): JsonResponse { $order = Order::withTrashed()->findOrFail($id); $order->forceDelete(); return response()->json(['message' => 'Eliminado permanente']); }

    private function getProductSalePrice(Product $product): float {
        $price = (float)$product->price;
        $discount = (float)($product->discount ?? 0);
        return $discount <= 0 ? $price : $price * (1 - ($discount / 100));
    }
}
