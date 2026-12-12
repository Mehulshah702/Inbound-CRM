<?php

namespace Database\Seeders;

use App\Models\Campaign;
use App\Models\CampaignSpend;
use App\Models\Channel;
use App\Models\Order;
use App\Pilot\Engine;
use App\Pilot\Orders;
use App\Pilot\Settings;
use App\Pilot\WhatsApp\Inbound;
use Illuminate\Database\Seeder;

/** Sample customers who chat with the AI team through the simulator, so every screen has something to show. */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        $channel = Channel::where('driver', 'simulator')->firstOrFail();
        $delay = Settings::get('reply_delay_seconds');
        $typing = Settings::get('typing_seconds');
        Settings::set('reply_delay_seconds', '0');
        Settings::set('typing_seconds', '0');
        $engine = app(Engine::class);

        $scripts = [
            ['919820011001', 'Rohit Sharma', ['Hi! I saw your ad and want details (Ref: IG01)', 'price kitna hai?', 'I want to order combo pack', '1', 'Rohit Sharma', 'Flat 12, Shanti Nagar, Andheri East, Mumbai 400069', 'cod', 'yes']],
            ['919820011002', 'Priya Patel', ['Hello, interested in hydrogel (Ref: IG01)', 'Is it original?', 'ok I want to buy single pack', '2', 'Priya Patel', '45 Satellite Road, Ahmedabad 380015', 'upi', 'yes']],
            ['919820011003', 'Amit Verma', ['Hi (Ref: FB01)', 'how much?', 'can you give 20% discount?']],
            ['919820011004', 'Sneha Iyer', ['Hello I need info (Ref: FB01)', 'I want dealership for my city']],
            ['919820011005', 'Karan Mehta', ['hi', 'kitne din me delivery hogi?']],
            ['919820011006', 'Neha Gupta', ['Hi, details please (Ref: IG01)', 'My last order came damaged, I want a replacement']],
        ];

        foreach ($scripts as [$phone, $name, $lines]) {
            foreach ($lines as $line) {
                Inbound::receive($channel, $phone, $name, $line);
                $engine->tick();
                $engine->tick();
            }
        }

        // Move the two orders along so the order screens and reports have data.
        if ($order = Order::where('payment_method', 'cod')->first()) {
            Orders::ship($order, 'Delhivery', 'DL'.random_int(10000000, 99999999));
        }
        if ($order = Order::where('payment_method', 'upi')->first()) {
            Orders::markPaid($order);
        }

        foreach (Campaign::all() as $i => $campaign) {
            for ($d = 6; $d >= 0; $d--) {
                CampaignSpend::updateOrCreate(['campaign_id' => $campaign->id, 'date' => now()->subDays($d)->toDateString()], [
                    'amount' => $i === 0 ? 150 : 110, 'impressions' => 4000 + $d * 310, 'clicks' => 60 + $d * 7,
                ]);
            }
        }

        $engine->tick();
        Settings::set('reply_delay_seconds', $delay);
        Settings::set('typing_seconds', $typing);
    }
}
