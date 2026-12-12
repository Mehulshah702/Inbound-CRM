<?php

namespace App\Pilot;

use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Order;
use App\Models\Product;
use App\Pilot\WhatsApp\Outbox;

/** Order desk: creates orders from chats and keeps the customer informed at every step. */
class Orders
{
    public static function quote(array $lines, int $discountPercent = 0): array
    {
        $subtotal = 0;
        foreach ($lines as $l) {
            $subtotal += (float) $l['price'] * (int) $l['qty'];
        }
        $discount = round($subtotal * max(0, min(90, $discountPercent)) / 100, 2);
        $freeAbove = (float) Settings::get('free_shipping_above', 0);
        $shipping = ($freeAbove > 0 && ($subtotal - $discount) >= $freeAbove) ? 0 : (float) Settings::get('shipping_fee', 0);

        return ['subtotal' => $subtotal, 'discount' => $discount, 'shipping' => $shipping, 'total' => round($subtotal - $discount + $shipping, 2)];
    }

    public static function createFromChat(Lead $lead, Conversation $conversation, array $data, int $discountPercent = 0): ?Order
    {
        $lines = [];
        foreach ((array) ($data['items'] ?? []) as $item) {
            $product = Product::where('sku', $item['sku'] ?? '')->first();
            $qty = max(1, (int) ($item['qty'] ?? 1));
            if ($product) {
                $lines[] = ['product_id' => $product->id, 'name' => $product->name, 'qty' => $qty, 'price' => $product->priceFor($lead->contact?->customer_type)];
            }
        }
        if (! $lines) {
            return null;
        }

        $discountPercent = min($discountPercent, max(Settings::int('max_discount_percent'), (int) ($lead->memory['approved_discount'] ?? 0)));
        $quote = self::quote($lines, $discountPercent);
        $method = ($data['payment_method'] ?? 'upi') === 'cod' && Settings::get('cod_enabled') === '1' ? 'cod' : 'upi';

        $order = Order::create([
            'number' => 'PB'.now()->format('ymd').str_pad((string) (Order::max('id') + 1), 4, '0', STR_PAD_LEFT),
            'contact_id' => $lead->contact_id,
            'lead_id' => $lead->id,
            'campaign_id' => $lead->campaign_id,
            'status' => $method === 'cod' ? 'confirmed' : 'awaiting_payment',
            'payment_method' => $method,
            'payment_status' => 'pending',
            'subtotal' => $quote['subtotal'],
            'discount' => $quote['discount'],
            'total' => $quote['total'],
            'customer_name' => $data['name'] ?? $lead->contact->name,
            'address' => $data['address'] ?? null,
            'pincode' => $data['pincode'] ?? null,
        ]);
        foreach ($lines as $l) {
            $order->items()->create($l);
        }

        $lead->contact->update(array_filter(['name' => $data['name'] ?? null, 'address' => $data['address'] ?? null, 'pincode' => $data['pincode'] ?? null]));

        $agent = Team::get('orders');
        if ($method === 'cod') {
            self::won($order);
            Outbox::queue($conversation, "🧾 Order *{$order->number}* confirmed.\nAmount: ₹".self::money($order->total)." (Cash on Delivery)\nWe will share the tracking number as soon as it ships. Thank you! 🙏", 'ai', $agent, Settings::int('typing_seconds') * 3);
        } else {
            $lead->update(['stage' => 'order_pending']);
            Outbox::queue($conversation, self::paymentText($order), 'ai', $agent, Settings::int('typing_seconds') * 3);
        }
        Log::add($agent, 'order', "Order {$order->number} created for ₹".self::money($order->total).' ('.strtoupper($method).')', $lead->id);

        return $order;
    }

    public static function paymentText(Order $order): string
    {
        $upi = (string) Settings::get('upi_id', '');
        $text = "🧾 Order *{$order->number}*\nAmount to pay: *₹".self::money($order->total).'*';
        if ($upi !== '') {
            $link = 'upi://pay?pa='.rawurlencode($upi).'&pn='.rawurlencode((string) Settings::get('upi_name', Settings::get('business_name'))).'&am='.number_format($order->total, 2, '.', '').'&cu=INR&tn='.rawurlencode($order->number);
            $text .= "\n\nPay by UPI to: *{$upi}*\nOr tap: {$link}";
        }

        return $text."\n\nAfter paying, please send the payment screenshot here and we will confirm your order.";
    }

    private static function won(Order $order): void
    {
        foreach ($order->items as $item) {
            Product::where('id', $item->product_id)->decrement('stock', $item->qty);
        }
        $order->lead?->update(['stage' => 'won', 'won_at' => now(), 'temperature' => 'hot', 'score' => 100, 'next_followup_at' => null]);
    }

    private static function tell(Order $order, string $text): void
    {
        $conversation = Conversation::where('contact_id', $order->contact_id)->latest('last_message_at')->first();
        if ($conversation) {
            Outbox::queue($conversation, $text, 'ai', Team::get('orders'));
        }
    }

    public static function markPaid(Order $order): void
    {
        if ($order->payment_status === 'paid') {
            return;
        }
        $wasAwaiting = $order->status === 'awaiting_payment';
        $order->update(['payment_status' => 'paid', 'paid_at' => now(), 'status' => $wasAwaiting ? 'confirmed' : $order->status]);
        if ($wasAwaiting) {
            self::won($order);
            self::tell($order, "✅ Payment received for order *{$order->number}*. Thank you! We are packing it now and will share the tracking number soon.");
        }
        Log::add(Team::get('orders'), 'payment', "Payment confirmed for {$order->number} (₹".self::money($order->total).')', $order->lead_id);
    }

    public static function ship(Order $order, string $courier, string $tracking): void
    {
        $order->update(['status' => 'shipped', 'courier' => $courier, 'tracking_no' => $tracking, 'shipped_at' => now()]);
        self::tell($order, "🚚 Your order *{$order->number}* has been shipped!\nCourier: {$courier}\nTracking no: {$tracking}");
        Log::add(Team::get('orders'), 'shipping', "Order {$order->number} shipped via {$courier}", $order->lead_id);
    }

    public static function deliver(Order $order): void
    {
        $order->update(['status' => 'delivered', 'delivered_at' => now()] + ($order->payment_method === 'cod' ? ['payment_status' => 'paid', 'paid_at' => now()] : []));
        self::tell($order, "📦 Your order *{$order->number}* has been delivered. We hope you love it! If you need any help using it, just message here.");
        Log::add(Team::get('orders'), 'delivered', "Order {$order->number} delivered", $order->lead_id);
    }

    public static function cancel(Order $order, bool $refund = false): void
    {
        $restock = in_array($order->status, ['confirmed', 'packed', 'shipped', 'delivered']);
        $order->update(['status' => $refund ? 'refunded' : 'cancelled', 'payment_status' => $refund ? 'refunded' : $order->payment_status]);
        if ($restock) {
            foreach ($order->items as $item) {
                Product::where('id', $item->product_id)->increment('stock', $item->qty);
            }
        }
        self::tell($order, $refund
            ? "Your refund for order *{$order->number}* (₹".self::money($order->total).') has been processed. It can take a few working days to show in your account.'
            : "Your order *{$order->number}* has been cancelled. Message us any time if you would like to order again.");
        Log::add(Team::get('orders'), 'cancelled', "Order {$order->number} ".($refund ? 'refunded' : 'cancelled'), $order->lead_id);
    }

    public static function money($n): string
    {
        return rtrim(rtrim(number_format((float) $n, 2, '.', ','), '0'), '.');
    }
}
