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
        $order = Order::with(['products.category', 'products.images', 'packs.images', 'packs.products'])
            ->where('user_id', $user->id)
            ->where('status', 'in_cart')
            ->latest()
            ->first();
        return response()->json($order);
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

        $this->validateCartStock($order, 'product', $product->id, $validated['quantity']);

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

        $this->validateCartStock($order, 'pack', $pack->id, $validated['quantity']);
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
            $order = Order::create([
                'user_id' => $user->id,
                'status' => 'in_cart',
                'shipping_address' => $user->shipping_address ?? 'Pendent de confirmar',
                'payment_method' => 'bizum',
            ]);
        }
        return $order;
    }

    public function checkout(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'customer.name' => 'required|string|max:255',
            'customer.last_name_one' => 'required|string|max:255',
            'customer.last_name_second' => 'nullable|string|max:255',
            'customer.dni' => 'nullable|string|max:20',
            'customer.phone' => 'nullable|string|max:20',
            'customer.email' => 'required|string|email|max:255',
            'customer.address' => 'required|string|max:255',
            'customer.zip_code' => 'required|string|max:10',
            'customer.province' => 'nullable|string|max:255',
            'customer.country' => 'nullable|string|max:255',
            'order.installation_address' => 'nullable|string|max:255',
            'order.installation_zip_code' => 'nullable|string|max:10',
            'order.installation_province' => 'nullable|string|max:255',
            'order.installation_country' => 'nullable|string|max:255',
            'order.shipping_address' => 'required|string|max:255',
            'order.shipping_zip_code' => 'nullable|string|max:10',
            'order.shipping_province' => 'nullable|string|max:255',
            'order.shipping_country' => 'nullable|string|max:255',
            'order.billing_address' => 'nullable|string|max:255',
            'order.billing_zip_code' => 'nullable|string|max:10',
            'order.billing_province' => 'nullable|string|max:255',
            'order.billing_country' => 'nullable|string|max:255',
            'order.payment_method' => 'required|in:paypal,card,bizum,bank_transfer',
            'items' => 'required|array|min:1',
            'items.*.type' => 'required|in:product,pack',
            'items.*.id' => 'required|integer',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.installation_requested' => 'nullable|boolean',
            'items.*.keys_requested' => 'nullable|boolean',
            'items.*.keys_quantity' => 'nullable|integer|min:1',
        ]);

        DB::beginTransaction();
        try {
            $user = Auth::user();
            $customer = $validated['customer'];
            $orderData = $validated['order'];
            $hasInstallation = false;
            $productPivotData = [];
            $packPivotData = [];
            $subtotalGross = 0;

            foreach ($validated['items'] as $item) {
                if ($item['type'] === 'product') {
                    $product = Product::findOrFail($item['id']);
                    $isInst = $product->is_installable && (bool)($item['installation_requested'] ?? false);
                    if ($isInst) $hasInstallation = true;
                    
                    $subtotalGross += ($this->getProductSalePrice($product) * $item['quantity']);
                    $productPivotData[$item['id']] = [
                        'quantity' => $item['quantity'],
                        'installation_requested' => $isInst,
                        'keys_requested' => $product->price_keys > 0 && (bool)($item['keys_requested'] ?? false),
                        'keys_quantity' => $item['keys_quantity'] ?? 1,
                    ];
                } else {
                    $pack = Pack::with('products')->findOrFail($item['id']);
                    $packPivotData[$item['id']] = ['quantity' => $item['quantity']];
                    $subtotalGross += ($pack->total_price * $item['quantity']);

                    foreach ($pack->products as $p) {
                        $isInst = false;
                        if (isset($item['products'])) {
                            foreach ($item['products'] as $pReq) {
                                if ($pReq['id'] == $p->id && !empty($pReq['pivot']['installation_requested'])) {
                                    $isInst = true;
                                    $hasInstallation = true;
                                }
                            }
                        }
                        $productPivotData[$p->id] = [
                            'quantity' => $item['quantity'],
                            'installation_requested' => $isInst,
                            'pack_id' => $pack->id,
                        ];
                    }
                }
            }

            $settings = CommerceSetting::current();
            $installationPrice = $hasInstallation ? $settings->resolveInstallationPrice($subtotalGross) : 0;
            $shippingPrice = $hasInstallation ? 0 : (float)$settings->shipping_price;

            $order = Order::create([
                'user_id' => $user?->id,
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
                'installation_address' => $orderData['installation_address'] ?? null,
                'installation_zip_code' => $orderData['installation_zip_code'] ?? null,
                'installation_province' => $orderData['installation_province'] ?? null,
                'installation_country' => $orderData['installation_country'] ?? 'España',
                'shipping_address' => $orderData['shipping_address'],
                'shipping_zip_code' => $orderData['shipping_zip_code'] ?? null,
                'shipping_province' => $orderData['shipping_province'] ?? null,
                'shipping_country' => $orderData['shipping_country'] ?? 'España',
                'shipping_price' => $shippingPrice,
                'installation_price' => $installationPrice,
                'payment_method' => $orderData['payment_method'],
            ]);

            foreach ($productPivotData as $pId => $data) { $order->products()->attach($pId, $data); }
            foreach ($packPivotData as $pId => $data) { $order->packs()->attach($pId, $data); }

            DB::commit();
            return response()->json($order->load(['products', 'packs']), 201);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['message' => $e->getMessage()], 500);
        }
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $order = Order::with(['products', 'packs'])->findOrFail($id);
        $validated = $request->validate([
            'status' => 'sometimes|in:pending,shipped,installation_pending,installation_confirmed,installation_finished',
            'installation_scheduled_at' => 'nullable|date',
        ]);

        if (isset($validated['status'])) {
            if ($validated['status'] === 'shipped' && !$order->shipped_at) $order->shipped_at = now();
            if ($validated['status'] === 'installation_confirmed' && !$order->installation_scheduled_at && !isset($validated['installation_scheduled_at'])) {
                 return response()->json(['message' => 'Falta data'], 422);
            }
        }

        $order->update($validated);
        return response()->json($order->load(['products', 'packs']));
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

    private function getProductSalePrice(Product $product): float
    {
        $price = (float)$product->price;
        $discount = (float)($product->discount ?? 0);
        return $discount <= 0 ? $price : $price * (1 - ($discount / 100));
    }

    private function validateCartStock($order, $type, $id, $qty) {
        if ($type === 'product') {
            $p = Product::findOrFail($id);
            if ($qty > $p->stock) throw ValidationException::withMessages(['stock' => 'No hay stock']);
        }
    }

    public function updateCartProduct(Request $request, int $productId): JsonResponse
    {
        $order = $this->getOrCreateCart(Auth::user());
        $order->products()->updateExistingPivot($productId, $request->only(['quantity', 'installation_requested', 'keys_requested', 'keys_quantity']));
        return response()->json($order->load(['products', 'packs']));
    }

    public function updateCartPack(Request $request, int $packId): JsonResponse
    {
        $order = $this->getOrCreateCart(Auth::user());
        $order->packs()->updateExistingPivot($packId, $request->only(['quantity']));
        $order->products()->where('pack_id', $packId)->update(['quantity' => $request->quantity]);
        return response()->json($order->load(['products', 'packs']));
    }

    public function removeCartProduct(int $productId): JsonResponse
    {
        $order = $this->getOrCreateCart(Auth::user());
        $order->products()->where('products.id', $productId)->whereNull('pack_id')->detach();
        return response()->json($order->load(['products', 'packs']));
    }

    public function removeCartPack(int $packId): JsonResponse
    {
        $order = $this->getOrCreateCart(Auth::user());
        $order->products()->where('pack_id', $packId)->detach();
        $order->packs()->detach($packId);
        return response()->json($order->load(['products', 'packs']));
    }
}
