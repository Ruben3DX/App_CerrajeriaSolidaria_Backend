<?php

namespace App\Http\Controllers;

use App\Models\CommerceSetting;
use App\Models\Order;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Auth;

class AlbaranController extends Controller
{
    private const VAT_RATE = 0.21;

    public function download(int $id)
    {
        $order = Order::with(['user', 'products', 'packs'])->findOrFail($id);
        $user = Auth::user();

        if ($user->role !== 'admin' && $user->role !== 1 && $order->user_id !== $user->id) {
            abort(403, 'No tienes permiso para acceder a este albarán.');
        }

        $albaran = $this->prepareAlbaranData($order);
        $pdf = Pdf::loadView('albaranes.albaran', compact('albaran'));
        $pdf->setPaper('a4', 'portrait');

        return $pdf->download('albaran-'.$order->id.'.pdf');
    }

    public function publicDownload(int $id)
    {
        $order = Order::with(['user', 'products', 'packs'])->findOrFail($id);
        $albaran = $this->prepareAlbaranData($order);
        $pdf = Pdf::loadView('albaranes.albaran', compact('albaran'));
        $pdf->setPaper('a4', 'portrait');

        return $pdf->download('albaran-'.$order->id.'.pdf');
    }

    private function prepareAlbaranData(Order $order)
    {
        $subtotalGross = 0;
        $keysAmountGross = 0;
        $items = [];
        $hasInstallation = false;

        $standaloneProducts = $order->products->filter(fn($p) => empty($p->pivot->pack_id));
        $packProducts = $order->products->filter(fn($p) => !empty($p->pivot->pack_id));

        foreach ($standaloneProducts as $product) {
            $quantity = $product->pivot->quantity;
            $grossUnitPrice = (float) $product->price;
            $discount = (float) ($product->discount ?? 0);
            $unitPriceGross = $discount > 0 ? $grossUnitPrice * (1 - ($discount / 100)) : $grossUnitPrice;
            $subtotalGross += ($quantity * $unitPriceGross);

            $itemExtras = [];
            if (!empty($product->pivot->installation_requested)) {
                $hasInstallation = true;
                $itemExtras[] = 'Amb instal·lació';
            }

            if (!empty($product->pivot->keys_requested) && (float) $product->price_keys > 0) {
                $kQty = (int) ($product->pivot->keys_quantity ?? 1);
                $kPrice = (float) $product->price_keys;
                $keysAmountGross += ($kQty * $kPrice);
                $itemExtras[] = "Amb {$kQty} clau/s extra ({$kPrice} €/unitat)";
            }

            // Total línea: (neto producto * qty) + bruto llaves íntegro
            $lineNetProducts = $this->getPriceExcludingVat($unitPriceGross) * $quantity;
            $lineGrossKeys = !empty($product->pivot->keys_requested) ? ((int) ($product->pivot->keys_quantity ?? 1) * (float) $product->price_keys) : 0;

            $items[] = (object) [
                'description' => $product->name,
                'quantity' => $quantity,
                'unit_price' => $this->getPriceExcludingVat($unitPriceGross),
                'total' => $lineNetProducts + $lineGrossKeys,
                'extras' => implode(', ', $itemExtras),
            ];
        }

        foreach ($order->packs as $pack) {
            $quantity = $pack->pivot->quantity;
            $unitPriceGross = (float) $pack->total_price;
            $subtotalGross += ($quantity * $unitPriceGross);

            $packItemExtras = [];
            $currentPackProducts = $packProducts->filter(fn($p) => $p->pivot->pack_id == $pack->id);
            $packKeysPriceGross = 0;
            
            foreach ($currentPackProducts as $p) {
                if (!empty($p->pivot->installation_requested)) {
                    $hasInstallation = true;
                    $packItemExtras[] = "Instal·lació ({$p->name})";
                }
                if (!empty($p->pivot->keys_requested) && (float) $p->price_keys > 0) {
                    $kQty = (int) ($p->pivot->keys_quantity ?? 1);
                    $kPrice = (float) $p->price_keys;
                    $keysAmountGross += ($kQty * $kPrice);
                    $packKeysPriceGross += ($kQty * $kPrice);
                    $packItemExtras[] = "{$kQty} clau/s extra ({$p->name})";
                }
            }

            $items[] = (object) [
                'description' => 'Pack: '.$pack->name,
                'quantity' => $quantity,
                'unit_price' => $this->getPriceExcludingVat($unitPriceGross),
                'total' => ($this->getPriceExcludingVat($unitPriceGross) * $quantity) + $packKeysPriceGross,
                'extras' => implode(', ', $packItemExtras),
            ];
        }

        $settings = CommerceSetting::current();
        $shippingPriceGross = 0.0;
        $installationPriceGross = 0.0;

        if ($hasInstallation) {
            $installationPriceGross = (float) ($order->installation_price ?? 0);
            if ($installationPriceGross <= 0) {
                $installationPriceGross = $settings->resolveInstallationPrice((float) $subtotalGross);
            }
            $shippingPriceGross = 0.0;
        } else {
            $shippingPriceGross = (float) ($order->shipping_price ?? 0);
            if ($shippingPriceGross <= 0) {
                $shippingPriceGross = (float) $settings->shipping_price;
            }
            $installationPriceGross = 0.0;
        }

        // Lógica de IVA final: Solo sobre subtotal de productos
        $subtotalNet = $this->getPriceExcludingVat($subtotalGross);
        $taxAmount = $subtotalGross - $subtotalNet;
        $total = $subtotalGross + $keysAmountGross + $shippingPriceGross + $installationPriceGross;

        return (object) [
            'number' => 'ALB-'.str_pad($order->id, 6, '0', STR_PAD_LEFT),
            'date' => $order->created_at,
            'customer' => (object) [
                'name' => $order->customer_name ?? $order->user->name ?? '',
                'last_name_one' => $order->customer_last_name_one ?? $order->user->last_name_one ?? '',
                'last_name_second' => $order->customer_last_name_second ?? $order->user->last_name_second ?? '',
                'dni' => $order->customer_dni ?? $order->user->dni ?? '',
                'address' => $order->customer_address ?? $order->user->shipping_address ?? $order->user->billing_address ?? '',
                'zip_code' => $order->customer_zip_code ?? $order->user->shipping_zip_code ?? $order->user->billing_zip_code ?? '',
                'province' => $order->customer_province ?? $order->user->shipping_province ?? $order->user->billing_province ?? '',
                'country' => $order->customer_country ?? $order->user->shipping_country ?? $order->user->billing_country ?? 'España',
                'email' => $order->customer_email ?? $order->user->email ?? '',
                'phone' => $order->customer_phone ?? $order->user->phone ?? '',
            ],
            'billing' => (object) [
                'address' => $order->billing_address,
                'zip_code' => $order->billing_zip_code,
                'province' => $order->billing_province,
                'country' => $order->billing_country,
            ],
            'items' => $items,
            'subtotal' => $subtotalNet,
            'keys_amount' => $keysAmountGross, // Precio íntegro de la BBDD (bruto)
            'shipping_price' => $shippingPriceGross, // Precio íntegro de la BBDD (bruto)
            'installation_price' => $installationPriceGross, // Precio íntegro de la BBDD (bruto)
            'tax_rate' => (int) (self::VAT_RATE * 100),
            'tax_amount' => $taxAmount,
            'total' => $total,
        ];
    }

    private function getPriceExcludingVat(float $price): float
    {
        return $price / (1 + self::VAT_RATE);
    }
}
