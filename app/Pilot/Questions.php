<?php

namespace App\Pilot;

use App\Models\Agent;
use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Question;
use App\Models\User;
use App\Pilot\Ai\Brain;
use App\Pilot\Ai\Style;
use App\Pilot\WhatsApp\Outbox;

/**
 * "AI asks you": when an AI employee needs something only a person knows (a trade price, a special request) or
 * hands a chat over (complaint, wants a person), the question lands here. You answer in your own words; the AI
 * turns your answer into a proper WhatsApp reply in the customer's language and sends it (or sends your words
 * as they are). You can keep the answer in Knowledge so the AI knows it next time.
 */
class Questions
{
    public const KINDS = ['question' => 'Question', 'handoff' => 'Needs a person', 'complaint' => 'Complaint'];

    /** One open question per chat: a new one in the same chat is added to it instead of making another. */
    public static function ask(Conversation $conversation, ?Lead $lead, ?Agent $agent, string $question, string $customerSaid = '', string $kind = 'question'): Question
    {
        $kind = isset(self::KINDS[$kind]) ? $kind : 'question';
        $open = Question::where('conversation_id', $conversation->id)->where('status', 'open')->latest('id')->first();
        if ($open) {
            $same = mb_strtolower(trim($open->question)) === mb_strtolower(trim($question));
            $open->update([
                'question' => $same ? $open->question : mb_substr($open->question."\n".$question, 0, 2000),
                'customer_said' => mb_substr(trim($open->customer_said."\n".$customerSaid), -1500),
                'kind' => $open->kind === 'question' ? $kind : $open->kind,   // a complaint or handoff outranks a plain question
            ]);

            return $open;
        }
        $q = Question::create([
            'conversation_id' => $conversation->id, 'lead_id' => $lead?->id, 'agent_id' => $agent?->id, 'kind' => $kind,
            'question' => mb_substr($question, 0, 2000), 'customer_said' => mb_substr($customerSaid, 0, 1500), 'status' => 'open',
        ]);
        $who = $conversation->contact?->name ?: $conversation->contact?->phone;
        Log::add($agent, 'question', ($kind === 'question' ? 'Asked you about ' : 'Needs you for ').$who.': '.mb_substr($question, 0, 120), $lead?->id);

        return $q;
    }

    /**
     * Answer a question. $mode "ai": the AI writes the reply from your answer; "exact": your words are sent as they are.
     * Returns the text that was sent (or would be, when $send is false).
     */
    public static function answer(Question $q, User $by, string $answer, string $mode = 'ai', bool $remember = false, bool $giveBack = true, bool $send = true): string
    {
        $conversation = $q->conversation;
        abort_if(! $conversation, 422, 'This chat no longer exists.');
        $answer = trim($answer);
        $reply = $mode === 'exact' ? $answer : self::compose($q, $answer);
        $agent = $q->agent ?: Team::forIntent('general');

        if ($send) {
            Outbox::queueMany($conversation, Style::replies([$reply], 3), $agent);
            Outbox::flush();
            $q->update(['status' => 'answered', 'answer' => $answer, 'reply' => $reply, 'answered_by' => $by->id, 'answered_at' => now()]);
            if ($giveBack && ($lead = $q->lead) && $lead->mode === 'human') {
                $lead->update(['mode' => 'ai', 'handoff_reason' => null]);
            }
            if ($remember && $q->kind === 'question') {
                $a = \App\Models\KbArticle::create(['category' => 'faq', 'question' => mb_substr(trim($q->question), 0, 500), 'answer' => mb_substr($answer, 0, 20000),
                    'origin' => 'owner', 'is_active' => true, 'always_use' => false]);
                \App\Pilot\Knowledge\Knowledge::indexArticle($a);
            }
            Log::add($by->agent, 'reply', 'Answered the AI about '.($conversation->contact?->name ?: $conversation->contact?->phone).'; the reply was sent', $q->lead_id);
        }

        return $reply;
    }

    /** The AI's reply to the customer, built from the owner's answer. Falls back to the owner's words. */
    public static function compose(Question $q, string $answer): string
    {
        $conversation = $q->conversation;
        $brain = app(Brain::class);
        if ($brain->mode() === 'local') {
            return $answer;
        }
        $recent = $conversation->messages()->orderByDesc('id')->limit(10)->get()->reverse()
            ->map(fn ($m) => ($m->direction === 'in' ? 'Customer: ' : 'Us: ').mb_substr($m->forAi(), 0, 400))->implode("\n");
        try {
            $text = trim(app(\App\Pilot\Ai\LlmClient::class)->complete(
                'You are '.Settings::get('assistant_name').' of '.Settings::get('business_name').', chatting with a customer on WhatsApp. '
                .'Earlier you told the customer you would check something with the team. The owner has now answered you. '
                .'Write the reply to the customer that passes on the owner\'s answer: in the customer\'s language and script, warm and natural, as one person. '
                .'Use only the facts in the owner\'s answer; do not add prices, promises or details that are not in it. Write only the message, nothing else.'."\n\n".Style::CUSTOMER,
                [['role' => 'user', 'content' => "RECENT CHAT:\n{$recent}\n\nWHAT YOU ASKED THE OWNER:\n{$q->question}\n\nTHE OWNER'S ANSWER:\n{$answer}"]],
                500
            ));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[Pilot] could not write the reply from the owner\'s answer: '.$e->getMessage());
            $text = '';
        }

        return $text !== '' ? Style::clean($text) : $answer;
    }
}
