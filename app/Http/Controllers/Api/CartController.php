<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Pack;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CartController extends Controller
{
    private const ORDER_RELATIONS = ['products', 'packs'];
    private const CART_RELATIONS = ['products.category', 'products.images', 'packs.images', 'packs.products'];

    public function cart(): JsonResponse
    {
        $user = Auth::user();
        $cart = Order::with(self::CART_RELATIONS)
            ->where('user_id', $user->id)
            ->where('status', 'in_cart')
            ->where(function ($query) {
                $query->whereNull('stripe_payment_status')
                    ->orWhere('stripe_payment_status', '!=', 'paid');
            })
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

        $order = $this->getOrCreateCart(Auth::user());
        $product = Product::findOrFail($validated['product_id']);

        if ($order->products()->where('products.id', $product->id)->whereNull('pack_id')->exists()) {
            return response()->json(['added' => false, 'message' => 'Ja és al carret.', 'order' => $this->loadOrderRelations($order)]);
        }

        $order->products()->attach($product->id, [
            'quantity' => $validated['quantity'],
            'installation_requested' => $product->is_installable && (bool) ($validated['installation_requested'] ?? false),
            'keys_requested' => $product->price_keys > 0 && (bool) ($validated['keys_requested'] ?? false),
            'keys_quantity' => $validated['keys_quantity'] ?? 1,
        ]);

        return response()->json(['added' => true, 'order' => $this->loadOrderRelations($order)]);
    }

    public function addPackToCart(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'pack_id' => 'required|exists:packs,id',
            'quantity' => 'required|integer|min:1',
        ]);

        $order = $this->getOrCreateCart(Auth::user());
        $pack = Pack::with('products')->findOrFail($validated['pack_id']);

        if ($order->packs()->where('packs.id', $pack->id)->exists()) {
            return response()->json(['added' => false, 'message' => 'Ja és al carret.', 'order' => $this->loadOrderRelations($order)]);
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

        return response()->json(['added' => true, 'order' => $this->loadOrderRelations($order)]);
    }

    public function mergeCart(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'items' => 'required|array',
            'items.*.type' => 'required|in:product,pack',
            'items.*.id' => 'required|integer',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.installation_requested' => 'nullable|boolean',
            'items.*.keys_requested' => 'nullable|boolean',
            'items.*.keys_quantity' => 'nullable|integer|min:1',
        ]);

        $order = $this->getOrCreateCart(Auth::user());

        DB::beginTransaction();

        try {
            foreach ($validated['items'] as $item) {
                if ($item['type'] === 'pack') {
                    $this->mergePackIntoCart($order, $item);
                    continue;
                }

                $this->mergeProductIntoCart($order, $item);
            }

            DB::commit();

            return response()->json($this->loadCartRelations($order->fresh()));
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Error merge cart: '.$e->getMessage());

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

        if (isset($updateData['installation_requested'])) {
            $updateData['installation_requested'] = (bool) $updateData['installation_requested'];
        }

        if (isset($updateData['keys_requested'])) {
            $updateData['keys_requested'] = (bool) $updateData['keys_requested'];
        }

        $query->update($updateData);

        return response()->json($this->loadCartRelations($order));
    }

    public function updateCartPack(Request $request, int $packId): JsonResponse
    {
        $order = $this->getOrCreateCart(Auth::user());

        $order->packs()->updateExistingPivot($packId, ['quantity' => $request->quantity]);

        DB::table('order_products')
            ->where('order_id', $order->id)
            ->where('pack_id', $packId)
            ->update(['quantity' => $request->quantity]);

        return response()->json($this->loadCartRelations($order));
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

        return response()->json($this->loadCartRelations($order));
    }

    public function removeCartPack(int $packId): JsonResponse
    {
        $order = $this->getOrCreateCart(Auth::user());

        DB::table('order_products')
            ->where('order_id', $order->id)
            ->where('pack_id', $packId)
            ->delete();

        $order->packs()->detach($packId);

        return response()->json($this->loadCartRelations($order));
    }

    private function getOrCreateCart($user): Order
    {
        $order = Order::where('user_id', $user->id)->where('status', 'in_cart')->latest()->first();

        if (! $order) {
            $order = Order::create([
                'user_id' => $user->id,
                'status' => 'in_cart',
                'shipping_address' => $user->shipping_address ?? 'Pendent de confirmar',
                'payment_method' => 'bizum',
            ]);
        }

        return $order;
    }

    private function mergeProductIntoCart(Order $order, array $item): void
    {
        $product = Product::findOrFail($item['id']);
        $existingProduct = $order->products()
            ->where('products.id', $product->id)
            ->whereNull('pack_id')
            ->first();

        $newQuantity = (int) $item['quantity'];
        $installationRequested = $product->is_installable && (bool) ($item['installation_requested'] ?? false);
        $keysRequested = $product->price_keys > 0 && (bool) ($item['keys_requested'] ?? false);
        $keysQuantity = $keysRequested ? (int) ($item['keys_quantity'] ?? 1) : 1;

        if ($existingProduct) {
            DB::table('order_products')
                ->where('order_id', $order->id)
                ->where('product_id', $product->id)
                ->whereNull('pack_id')
                ->update([
                    'quantity' => (int) $existingProduct->pivot->quantity + $newQuantity,
                    'installation_requested' => (bool) $existingProduct->pivot->installation_requested || $installationRequested,
                    'keys_requested' => (bool) ($existingProduct->pivot->keys_requested ?? false) || $keysRequested,
                    'keys_quantity' => max((int) ($existingProduct->pivot->keys_quantity ?? 1), $keysQuantity),
                ]);

            return;
        }

        $order->products()->attach($product->id, [
            'quantity' => $newQuantity,
            'installation_requested' => $installationRequested,
            'keys_requested' => $keysRequested,
            'keys_quantity' => $keysQuantity,
        ]);
    }

    private function mergePackIntoCart(Order $order, array $item): void
    {
        $pack = Pack::with('products')->findOrFail($item['id']);
        $existingPack = $order->packs()->where('packs.id', $pack->id)->first();
        $newQuantity = (int) $item['quantity'];

        if ($existingPack) {
            $order->packs()->updateExistingPivot($pack->id, [
                'quantity' => (int) $existingPack->pivot->quantity + $newQuantity,
            ]);

            DB::table('order_products')
                ->where('order_id', $order->id)
                ->where('pack_id', $pack->id)
                ->increment('quantity', $newQuantity);

            return;
        }

        $order->packs()->attach($pack->id, ['quantity' => $newQuantity]);

        foreach ($pack->products as $product) {
            $order->products()->attach($product->id, [
                'quantity' => $newQuantity,
                'installation_requested' => false,
                'keys_requested' => false,
                'keys_quantity' => 1,
                'pack_id' => $pack->id,
            ]);
        }
    }

    private function loadOrderRelations(Order $order): Order
    {
        return $order->load(self::ORDER_RELATIONS);
    }

    private function loadCartRelations(Order $order): Order
    {
        return $order->load(self::CART_RELATIONS);
    }
}
