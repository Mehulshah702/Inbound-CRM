<?php

namespace App\Http\Controllers;

use App\Models\Broadcast;
use App\Models\Campaign;
use App\Models\CampaignSpend;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\ContentDraft;
use App\Models\FollowupRule;
use App\Models\Lead;
use App\Models\Order;
use App\Pilot\Agents\AdsAnalyst;
use App\Pilot\Ai\Brain;
use App\Pilot\Log;
use App\Pilot\Settings;
use App\Pilot\Team;
use Illuminate\Http\Request;

class GrowthController extends Controller
{
    public function ads(AdsAnalyst $analyst, Request $request)
    {
        $days = in_array((int) $request->query('days'), [7, 30, 90]) ? (int) $request->query('days') : 30;
        $phone = preg_replace('/\D+/', '', (string) (Channel::where('driver', 'walite')->whereNotNull('phone')->value('phone') ?: Settings::get('business_phone', '')));

        return view('growth.ads', ['rows' => $analyst->table($days), 'insights' => $analyst->insights($days), 'days' => $days, 'phone' => $phone]);
    }

    public function adSave(Request $request)
    {
        $id = $request->input('id');
        $data = $request->validate([
            'name' => 'required|max:150', 'platform' => 'required|max:30', 'ref_code' => 'required|alpha_num|max:30|unique:campaigns,ref_code'.($id ? ','.$id : ''),
            'keyword' => 'nullable|max:100', 'daily_budget' => 'nullable|numeric|min:0', 'status' => 'in:active,paused',
        ]);
        $data['ref_code'] = strtoupper($data['ref_code']);
        $data['daily_budget'] = $data['daily_budget'] ?? 0;
        Campaign::updateOrCreate(['id' => $id], $data);

        return back()->with('ok', 'Ad saved. Use its WhatsApp link in the ad so every lead is tracked.');
    }

    public function spend(Request $request, Campaign $campaign)
    {
        $data = $request->validate(['date' => 'required|date', 'amount' => 'required|numeric|min:0', 'clicks' => 'nullable|integer|min:0', 'impressions' => 'nullable|integer|min:0']);
        CampaignSpend::updateOrCreate(['campaign_id' => $campaign->id, 'date' => date('Y-m-d', strtotime($data['date']))],
            ['amount' => $data['amount'], 'clicks' => $data['clicks'] ?? 0, 'impressions' => $data['impressions'] ?? 0]);

        return back()->with('ok', 'Spend recorded.');
    }

    public function adDelete(Campaign $campaign)
    {
        $campaign->spends()->delete();
        $campaign->delete();

        return back()->with('ok', 'Ad removed. Its leads and orders are kept.');
    }

    public function followups()
    {
        return view('growth.followups', [
            'rules' => FollowupRule::orderBy('trigger')->orderBy('step')->get()->groupBy('trigger'),
            'due' => Lead::with('contact')->whereNotNull('next_followup_at')->where('mode', 'ai')->orderBy('next_followup_at')->limit(40)->get(),
        ]);
    }

    /** After-sale reminders and the evening summary (Follow-ups page). */
    public function afterSale(Request $request)
    {
        $data = $request->validate(['pay_remind_days' => ['nullable', 'max:40', 'regex:/^[0-9 ,]*$/'], 'pay_remind_msg' => 'required|max:600',
            'reorder_remind_msg' => 'required|max:600', 'season_remind_msg' => 'required|max:600', 'digest_hour' => 'required|integer|min:17|max:23']);
        foreach (['pay_remind_on', 'reorder_remind_on', 'season_remind_on', 'digest_on'] as $k) {
            \App\Pilot\Settings::set($k, $request->boolean($k) ? '1' : '0');
        }
        $days = implode(',', array_unique(array_filter(array_map('trim', explode(',', (string) ($data['pay_remind_days'] ?? ''))), 'strlen'))) ?: '0,7,15';
        \App\Pilot\Settings::set('pay_remind_days', $days);
        foreach (['pay_remind_msg', 'reorder_remind_msg', 'season_remind_msg', 'digest_hour'] as $k) {
            \App\Pilot\Settings::set($k, (string) $data[$k]);
        }

        return back()->with('ok', 'Saved. Reminders follow these settings from the next minute.');
    }

    public function ruleSave(Request $request)
    {
        $data = $request->validate(['trigger' => 'required|in:no_reply,payment_pending,review,reorder', 'step' => 'required|integer|min:1|max:9', 'delay_minutes' => 'required|integer|min:0', 'message' => 'required|max:1000']);
        FollowupRule::updateOrCreate(['id' => $request->input('id')], $data + ['is_active' => $request->boolean('is_active')]);

        return back()->with('ok', 'Follow-up step saved.');
    }

    public function ruleDelete(FollowupRule $rule)
    {
        $rule->delete();

        return back()->with('ok', 'Follow-up step removed.');
    }

    public function broadcasts()
    {
        return view('growth.broadcasts', [
            'broadcasts' => Broadcast::latest('id')->limit(50)->get(),
            'sizes' => ['customers' => $this->segment('customers')->count(), 'leads_open' => $this->segment('leads_open')->count(), 'all' => $this->segment('all')->count()],
        ]);
    }

    private function segment(string $segment)
    {
        $q = Contact::where('opted_out', false)->whereNull('staff_agent_id')->whereHas('conversations');   // never broadcast to office staff

        return match ($segment) {
            'customers' => $q->whereIn('id', Order::whereIn('status', AdsAnalyst::PAID)->select('contact_id')),
            'leads_open' => $q->whereIn('id', Lead::whereNotIn('stage', ['won', 'lost'])->select('contact_id')),
            default => $q,
        };
    }

    public function broadcastSave(Request $request)
    {
        if (! $request->user()->can_do('broadcast')) {
            return back()->with('err', 'Your role cannot send broadcasts. Ask the Director.');
        }
        $data = $request->validate(['name' => 'required|max:150', 'segment' => 'required|in:customers,leads_open,all', 'message' => 'required|max:1000']);
        $ids = $this->segment($data['segment'])->limit(1000)->pluck('id');
        if ($ids->isEmpty()) {
            return back()->with('err', 'Nobody is in that group yet.');
        }
        $broadcast = Broadcast::create($data + ['status' => 'sending', 'total' => $ids->count()]);
        $broadcast->recipients()->createMany($ids->map(fn ($id) => ['contact_id' => $id])->all());
        Log::add(Team::get('followup'), 'broadcast', "Started broadcast \"{$broadcast->name}\" to {$ids->count()} people");

        return back()->with('ok', "Broadcast started for {$ids->count()} people. It goes out slowly to keep your number safe.");
    }

    public function broadcastCancel(Broadcast $broadcast)
    {
        $broadcast->update(['status' => 'cancelled']);

        return back()->with('ok', 'Broadcast stopped.');
    }

    public function content()
    {
        return view('growth.content', ['drafts' => ContentDraft::latest('id')->limit(40)->get()]);
    }

    public function contentCreate(Request $request, Brain $brain)
    {
        $data = $request->validate(['kind' => 'required|in:ad_copy,broadcast,reel_script,creative_brief', 'brief' => 'required|max:1500']);
        $agent = Team::get('content');
        $body = $brain->write($data['kind'], ['role' => 'content creator', 'brief' => $data['brief']]);
        ContentDraft::create(['agent_id' => $agent?->id, 'kind' => $data['kind'], 'title' => mb_substr($data['brief'], 0, 120), 'body' => $body]);
        Log::add($agent, 'content', 'Wrote a new '.str_replace('_', ' ', $data['kind']).' draft');

        return back()->with('ok', 'Draft ready.');
    }

    public function contentDelete(ContentDraft $draft)
    {
        $draft->delete();

        return back()->with('ok', 'Draft removed.');
    }
}
