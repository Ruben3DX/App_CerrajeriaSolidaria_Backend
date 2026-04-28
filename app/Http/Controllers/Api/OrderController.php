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
        return response()->json(Order::with(['products.category', 'products.images', 'packs.images', 'packs.products'])
            ->where('user_id', $user->id)->where('status', 'in_cart')->latest()->first());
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
            $keysAmountGross = 0;
            $productPivotData = []; // Array of [id, pivot]
            $packPivotData = [];

            foreach ($request->items as $item) {
                if ($item['type'] === 'product') {
                    $product = Product::findOrFail($item['id']);
                    $isInst = (bool)($item['installation_requested'] ?? false);
                    if ($isInst) $hasInstallation = true;
                    
                    $price = $this->getProductSalePrice($product);
                    $subtotalGross += ($price * $item['quantity']);
                    
                    $kReq = (bool)($item['keys_requested'] ?? false);
                    $kQty = $item['keys_quantity'] ?? 1;
                    if ($kReq) {
                        $keysAmountGross += ($kQty * (float)$product->price_keys);
                    }

                    $productPivotData[] = [
                        'id' => $item['id'],
                        'pivot' => [
                            'quantity' => $item['quantity'],
                            'installation_requested' => $isInst,
                            'keys_requested' => $kReq,
                            'keys_quantity' => $kQty,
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
                        
                        if ($pKeysReq) {
                            $keysAmountGross += ($pKeysQty * (float)$p->price_keys);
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
            $installationPrice = $hasInstallation ? $settings->resolveInstallationPrice($subtotalGross) : 0;
            $shippingPrice = $hasInstallation ? 0 : (float)$settings->shipping_price;

            $order = Order::create(array_merge($request->customer, $request->order, [
                'user_id' => Auth::id(),
                'status' => $hasInstallation ? 'installation_pending' : 'pending',
                'shipping_price' => $shippingPrice,
                'installation_price' => $installationPrice,
            ]));

            foreach ($productPivotData as $entry) {
                $order->products()->attach($entry['id'], $entry['pivot']);
            }
            foreach ($packPivotData as $id => $pivot) {
                $order->packs()->attach($id, $pivot);
            }

            DB::commit();
            return response()->json($order->load(['products', 'packs']), 201);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error("Error en checkout: " . $e->getMessage());
            return response()->json(['message' => $e->getMessage()], 500);
        }
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $order = Order::with(['products', 'packs'])->findOrFail($id);
        $validated = $request->validate([
            'status' => 'sometimes|string',
            'installation_scheduled_at' => 'nullable|date',
            'customer_name' => 'sometimes|string',
            'customer_last_name_one' => 'sometimes|string',
            'customer_last_name_second' => 'nullable|string',
            'customer_dni' => 'nullable|string',
            'customer_phone' => 'nullable|string',
            'customer_email' => 'sometimes|email',
            'customer_address' => 'sometimes|string',
            'customer_zip_code' => 'sometimes|string',
            'customer_province' => 'nullable|string',
            'customer_country' => 'nullable|string',
            'billing_address' => 'nullable|string',
            'billing_zip_code' => 'nullable|string',
            'billing_province' => 'nullable|string',
            'billing_country' => 'nullable|string',
            'shipping_address' => 'sometimes|string',
            'shipping_zip_code' => 'nullable|string',
            'shipping_province' => 'nullable|string',
            'shipping_country' => 'nullable|string',
            'installation_address' => 'nullable|string',
            'installation_zip_code' => 'nullable|string',
            'installation_province' => 'nullable|string',
            'installation_country' => 'nullable|string',
            'payment_method' => 'sometimes|string',
        ]);

        DB::beginTransaction();
        try {
            $oldStatus = $order->status;
            $newStatus = $request->status ?? $oldStatus;

            if ($oldStatus === 'in_cart' && ($newStatus === 'pending' || $newStatus === 'installation_pending')) {
                $hasInstallation = $order->products()->where('installation_requested', true)->exists();
                
                $subtotalGross = 0;
                foreach ($order->products()->whereNull('pack_id')->get() as $p) {
                    $subtotalGross += ($this->getProductSalePrice($p) * $p->pivot->quantity);
                }
                foreach ($order->packs as $p) {
                    $subtotalGross += ($p->total_price * $p->pivot->quantity);
                }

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

    public function destroy(int $id): JsonResponse { $order = Order::findOrFail($id); $order->delete(); return response()->json(['message' => 'Eliminado']); }
    public function restore(int $id): JsonResponse { $order = Order::withTrashed()->findOrFail($id); $order->restore(); return response()->json(['message' => 'Restaurado', 'order' => $order]); }
    public function forceDelete(int $id): JsonResponse { $order = Order::withTrashed()->findOrFail($id); $order->forceDelete(); return response()->json(['message' => 'Eliminado permanente']); }

    private function getProductSalePrice(Product $product): float {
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
