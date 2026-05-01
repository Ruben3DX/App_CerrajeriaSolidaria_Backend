<?php

namespace App\Mail;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class OrderPurchaseConfirmation extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Order $order,
        public string $albaranUrl
    ) {
        $this->order->loadMissing(['user', 'products', 'packs']);
    }

    public function build()
    {
        return $this
            ->subject('Gràcies per la teva compra - '.$this->formatAlbaranNumber())
            ->view('vendor.notifications.email-purchase', [
                'order' => $this->order,
                'orderId' => $this->formatAlbaranNumber(),
                'customerName' => trim(implode(' ', array_filter([
                    $this->order->customer_name,
                    $this->order->customer_last_name_one,
                    $this->order->customer_last_name_second,
                ]))),
                'items' => $this->getOrderItems(),
                'addresses' => $this->getAddresses(),
                'albaranUrl' => $this->albaranUrl,
            ]);
    }

    private function getOrderItems(): array
    {
        $standaloneProducts = $this->order->products
            ->filter(fn ($product) => empty($product->pivot->pack_id))
            ->map(fn ($product) => [
                'type' => 'product',
                'name' => $product->name,
                'quantity' => (int) ($product->pivot->quantity ?? 1),
                'installation_requested' => (bool) ($product->pivot->installation_requested ?? false),
                'keys_requested' => (bool) ($product->pivot->keys_requested ?? false),
                'keys_quantity' => (int) ($product->pivot->keys_quantity ?? 1),
                'price_keys' => (float) ($product->price_keys ?? 0),
            ])
            ->values()
            ->all();

        $packProducts = $this->order->products
            ->filter(fn ($product) => ! empty($product->pivot->pack_id))
            ->groupBy(fn ($product) => (int) $product->pivot->pack_id);

        $packs = $this->order->packs
            ->map(fn ($pack) => [
                'type' => 'pack',
                'name' => $pack->name,
                'quantity' => (int) ($pack->pivot->quantity ?? 1),
                'products' => ($packProducts->get((int) $pack->id) ?? collect())
                    ->map(fn ($product) => [
                        'name' => $product->name,
                        'quantity' => (int) ($product->pivot->quantity ?? $pack->pivot->quantity ?? 1),
                        'installation_requested' => (bool) ($product->pivot->installation_requested ?? false),
                        'keys_requested' => (bool) ($product->pivot->keys_requested ?? false),
                        'keys_quantity' => (int) ($product->pivot->keys_quantity ?? 1),
                        'price_keys' => (float) ($product->price_keys ?? 0),
                    ])
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();

        return array_merge($standaloneProducts, $packs);
    }

    private function getAddresses(): array
    {
        return [
            'shipping' => $this->formatAddress(
                $this->order->shipping_address,
                $this->order->shipping_zip_code,
                $this->order->shipping_province,
                $this->order->shipping_country
            ),
            'installation' => $this->order->installation_address
                ? $this->formatAddress(
                    $this->order->installation_address,
                    $this->order->installation_zip_code,
                    $this->order->installation_province,
                    $this->order->installation_country
                )
                : '',
            'billing' => $this->order->billing_address
                ? $this->formatAddress(
                    $this->order->billing_address,
                    $this->order->billing_zip_code,
                    $this->order->billing_province,
                    $this->order->billing_country
                )
                : '',
        ];
    }

    private function formatAddress(?string $address, ?string $zipCode, ?string $province, ?string $country): string
    {
        return collect([
            $address,
            collect([$zipCode, $province])->filter()->implode(' '),
            $country,
        ])->filter()->implode(', ');
    }

    private function formatAlbaranNumber(): string
    {
        return 'ALB-'.str_pad((string) $this->order->id, 6, '0', STR_PAD_LEFT);
    }
}
