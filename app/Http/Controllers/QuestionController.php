<?php

namespace App\Http\Controllers;

use App\Models\Question;
use App\Pilot\Questions;
use Illuminate\Http\Request;

/** "AI asks you": questions and handovers from the AI team, answered by a person. */
class QuestionController extends Controller
{
    public function index(Request $request)
    {
        $tab = $request->query('tab') === 'done' ? 'done' : 'open';
        $items = Question::with(['conversation.contact', 'lead', 'agent', 'answerer'])
            ->when($tab === 'open', fn ($q) => $q->where('status', 'open')->orderByRaw("CASE kind WHEN 'complaint' THEN 0 WHEN 'handoff' THEN 1 ELSE 2 END")->orderBy('created_at'))
            ->when($tab === 'done', fn ($q) => $q->where('status', '!=', 'open')->latest('updated_at'))
            ->limit(100)->get();
        $chats = [];
        foreach ($items as $q) {
            if ($tab === 'open' && $q->conversation) {
                $chats[$q->id] = $q->conversation->messages()->orderByDesc('id')->limit(8)->get()->reverse()->values();
            }
        }

        return view('questions.index', ['items' => $items, 'chats' => $chats, 'tab' => $tab,
            'counts' => ['open' => Question::where('status', 'open')->count(), 'done' => Question::where('status', '!=', 'open')->count()]]);
    }

    /** Preview: the reply the AI would send from this answer (nothing is sent). */
    public function preview(Request $request, Question $question)
    {
        $data = $request->validate(['answer' => 'required|string|max:4000']);

        return response()->json(['reply' => Questions::compose($question, $data['answer'])]);
    }

    public function answer(Request $request, Question $question)
    {
        abort_if($question->status !== 'open', 422, 'This question was already answered.');
        $data = $request->validate(['answer' => 'required|string|max:4000', 'mode' => 'nullable|in:ai,exact', 'reply' => 'nullable|string|max:4000',
            'remember' => 'nullable|boolean', 'give_back' => 'nullable|boolean']);
        // A reply checked in the preview is sent exactly as shown.
        if (! empty($data['reply'])) {
            $data['mode'] = 'exact';
            $text = Questions::answer($question, $request->user(), $data['reply'], 'exact', false, (bool) ($data['give_back'] ?? true));
            $question->update(['answer' => $data['answer']]);
            if (! empty($data['remember']) && $question->kind === 'question') {
                $a = \App\Models\KbArticle::create(['category' => 'faq', 'question' => mb_substr(trim($question->question), 0, 500), 'answer' => mb_substr($data['answer'], 0, 20000), 'origin' => 'owner', 'is_active' => true, 'always_use' => false]);
                \App\Pilot\Knowledge\Knowledge::indexArticle($a);
            }
        } else {
            $text = Questions::answer($question, $request->user(), $data['answer'], $data['mode'] ?? 'ai', (bool) ($data['remember'] ?? false), (bool) ($data['give_back'] ?? true));
        }

        return $request->expectsJson() ? response()->json(['ok' => true, 'sent' => $text]) : back()->with('ok', 'Answer sent to the customer.');
    }

    public function dismiss(Request $request, Question $question)
    {
        $question->update(['status' => 'dismissed', 'answered_by' => $request->user()->id, 'answered_at' => now()]);

        return $request->expectsJson() ? response()->json(['ok' => true]) : back()->with('ok', 'Marked as done.');
    }
}
