<?php

namespace App\Http\Controllers;

use App\Models\KbArticle;
use App\Models\KbChunk;
use App\Models\KbSource;
use App\Pilot\Ai\Brain;
use App\Pilot\Ai\LlmClient;
use App\Pilot\Knowledge\Extractor;
use App\Pilot\Knowledge\Knowledge;
use App\Pilot\Settings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Knowledge base: written answers, notes and policies, files and company websites. */
class KnowledgeController extends Controller
{
    public function index(Request $request)
    {
        $sources = KbSource::orderByDesc('updated_at')->get();
        $articles = KbArticle::orderByRaw("origin = 'web' and is_active = 0 desc")->orderBy('category')->orderByDesc('used_count')->orderBy('id')->get();

        return view('crm.knowledge', [
            'articles' => $articles,
            'files' => $sources->where('type', 'file')->values(),
            'websites' => $sources->where('type', 'website')->values(),
            'notes' => $sources->where('type', 'note')->where('category', '!=', 'process')->values(),
            'processes' => $sources->where('category', 'process')->whereIn('type', ['note', 'file'])->values(),
            'categories' => Knowledge::CATEGORIES,
            'stats' => [
                'answers' => $articles->count(),
                'files' => $sources->where('type', 'file')->count(),
                'sendable' => $sources->where('type', 'file')->where('shareable', true)->count(),
                'websites' => $sources->where('type', 'website')->count(),
                'pages' => (int) $sources->where('type', 'website')->sum('pages'),
                'notes' => $sources->where('type', 'note')->where('category', '!=', 'process')->count(),
                'processes' => $sources->where('category', 'process')->whereIn('type', ['note', 'file'])->count(),
                'passages' => KbChunk::where('active', true)->count(),
                'chars' => (int) KbChunk::where('active', true)->sum('chars'),
                'used' => (int) $articles->sum('used_count') + (int) $sources->sum('used_count'),
            ],
            'maxUpload' => $this->maxUploadMb(),
            'website' => (string) Settings::get('business_website'),
            'tab' => in_array($request->query('tab'), ['answers', 'files', 'websites', 'notes', 'processes', 'test'], true) ? $request->query('tab') : 'all',
            'aiOn' => app(Brain::class)->mode() !== 'local',
        ]);
    }

    private function maxUploadMb(): int
    {
        $bytes = function (string $v): int {
            $v = trim($v);
            $n = (int) $v;

            return match (strtolower(substr($v, -1))) { 'g' => $n * 1073741824, 'm' => $n * 1048576, 'k' => $n * 1024, default => $n };
        };
        $limit = min($bytes((string) ini_get('upload_max_filesize')) ?: PHP_INT_MAX, $bytes((string) ini_get('post_max_size')) ?: PHP_INT_MAX, Knowledge::MAX_UPLOAD_MB * 1048576);

        return max(1, (int) floor($limit / 1048576));
    }

    /** Changing Knowledge needs the "edit_knowledge" ability. */
    private function mayEdit(Request $request): void
    {
        abort_unless($request->user()->can_do('edit_knowledge'), 403, 'Your role cannot change Knowledge. Ask the Director.');
    }

    private function done(Request $request, string $message, bool $ok = true, string $tab = 'all')
    {
        if ($request->expectsJson()) {
            return response()->json(['ok' => $ok, 'message' => $message], $ok ? 200 : 422);
        }

        return redirect()->route('knowledge', ['tab' => $tab])->with($ok ? 'ok' : 'err', $message);
    }

    // ── written answers ─────────────────────────────────────────────────────

    public function answerSave(Request $request)
    {
        $this->mayEdit($request);
        $data = $request->validate([
            'id' => 'nullable|integer|exists:kb_articles,id',
            'category' => ['required', Rule::in(array_keys(Knowledge::CATEGORIES))],
            'question' => 'required|max:500',
            'answer' => 'required|max:20000',
            'keywords' => 'nullable|max:500',
        ]);
        $article = KbArticle::updateOrCreate(['id' => $data['id'] ?? null], [
            'category' => $data['category'], 'question' => trim($data['question']), 'answer' => trim($data['answer']), 'keywords' => trim((string) ($data['keywords'] ?? '')),
            'always_use' => $request->boolean('always_use'), 'is_active' => $request->has('is_active') ? $request->boolean('is_active') : true,
        ]);
        Knowledge::indexArticle($article);

        return $this->done($request, 'Saved. Your team answers from it straight away.', true, 'answers');
    }

    public function answerDelete(Request $request, KbArticle $article)
    {
        $this->mayEdit($request);
        KbChunk::where('article_id', $article->id)->delete();
        $article->delete();

        return $this->done($request, 'Answer removed.', true, 'answers');
    }

    public function answerToggle(Request $request, KbArticle $article)
    {
        $this->mayEdit($request);
        Knowledge::setActive($article, ! $article->is_active);

        return $this->done($request, $article->is_active ? 'Answer switched on.' : 'Answer switched off: your team no longer uses it.', true, 'answers');
    }

    public function answersExport(Request $request)
    {
        abort_unless($request->user()->can_do('export'), 403, 'Your role cannot download data.');
        $rows = KbArticle::orderBy('category')->orderBy('id')->get();

        return response()->streamDownload(function () use ($rows) {
            $h = fopen('php://output', 'w');
            fwrite($h, "\xEF\xBB\xBF");
            fputcsv($h, ['question', 'answer', 'category', 'keywords'], ',', '"', '\\');
            foreach ($rows as $r) {
                fputcsv($h, [$r->question, $r->answer, $r->category, $r->keywords], ',', '"', '\\');
            }
            fclose($h);
        }, 'knowledge-answers-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=utf-8']);
    }

    // ── files ───────────────────────────────────────────────────────────────

    public function upload(Request $request)
    {
        $this->mayEdit($request);
        $max = $this->maxUploadMb() * 1024;
        $exts = implode(',', array_merge(Extractor::READABLE, Extractor::IMAGES, Extractor::MEDIA));
        $request->validate([
            'files' => 'required|array|min:1|max:20',
            'files.*' => "file|max:{$max}|extensions:{$exts}",
            'category' => ['nullable', Rule::in(array_keys(Knowledge::CATEGORIES))],
            'description' => 'nullable|max:1000',
        ], [
            'files.*.max' => 'A file is bigger than '.$this->maxUploadMb().' MB.',
            'files.*.extensions' => 'One of the files is a type that cannot be used. Use PDF, Word, Excel, PowerPoint, CSV, text or a picture.',
        ]);

        $added = [];
        $failed = [];
        $queued = [];
        $imported = 0;
        foreach ($request->file('files') as $upload) {
            try {
                $name = Str::limit(preg_replace('/[^\pL\pN ._()\-]+/u', '_', $upload->getClientOriginalName()) ?: 'file', 150, '');
                $ext = strtolower($upload->getClientOriginalExtension());

                // A CSV with question/answer columns becomes written answers.
                if ($ext === 'csv' && $request->boolean('qa_import')) {
                    $rows = Extractor::qaRows($upload->getRealPath());
                    foreach ($rows as $r) {
                        $a = KbArticle::create(['category' => array_key_exists($r['category'], Knowledge::CATEGORIES) ? $r['category'] : 'faq', 'question' => mb_substr($r['question'], 0, 500),
                            'answer' => mb_substr($r['answer'], 0, 20000), 'keywords' => mb_substr($r['keywords'], 0, 500), 'is_active' => true, 'always_use' => false]);
                        Knowledge::indexArticle($a);
                        $imported++;
                    }
                    if ($rows) {
                        continue;
                    }
                    $failed[] = "{$name}: no \"question\" and \"answer\" columns found";

                    continue;
                }

                $dir = 'knowledge/'.Str::random(12);
                $path = $upload->storeAs($dir, $name, 'local');
                // A Markdown file's own first heading ("# Dispatch and delivery") makes a better title than its file name.
                $title = pathinfo($name, PATHINFO_FILENAME);
                if (in_array($ext, ['md', 'markdown'], true) && preg_match('/^\s*#\s+(.+)$/m', (string) @file_get_contents($upload->getRealPath(), false, null, 0, 4000), $h)) {
                    $title = trim($h[1]);
                }
                $source = KbSource::create([
                    'type' => 'file', 'title' => Str::limit($title, 120, ''), 'category' => $request->input('category') ?: $this->guessCategory($name),
                    'path' => $path, 'file_name' => $name, 'mime' => \App\Support\Mime::of($upload->getRealPath(), $upload->getClientOriginalName()) ?: $upload->getClientMimeType(), 'size' => $upload->getSize(),
                    'description' => $request->input('description'), 'status' => 'reading', 'is_active' => true, 'always_use' => false,
                    'shareable' => $request->boolean('shareable') || in_array($ext, Extractor::IMAGES, true),
                ]);
                // Big documents are read in the background by the office engine, so the upload never times out
                // and the app stays quick. Small ones are read right away.
                if ($upload->getSize() > 2 * 1048576 && in_array($ext, ['pdf', 'docx', 'pptx', 'xlsx'], true)) {
                    $source->update(['status' => 'queued']);
                    $queued[] = $name;

                    continue;
                }
                Knowledge::readFile($source);
                $source->refresh();
                $source->status === 'failed' ? $failed[] = "{$name}: {$source->error}" : $added[] = $name;
            } catch (\Throwable $e) {
                // One file must never break the whole upload: say which file and why.
                \Illuminate\Support\Facades\Log::warning('[Pilot] knowledge upload failed: '.$e->getMessage().' @ '.$e->getFile().':'.$e->getLine());
                $failed[] = ($upload->getClientOriginalName() ?: 'A file').': could not be saved ('.mb_substr($e->getMessage(), 0, 140).')';
            }
        }

        $msg = trim(($added ? count($added).' file'.(count($added) === 1 ? '' : 's').' added and read. ' : '')
            .($queued ? count($queued).' big file'.(count($queued) === 1 ? ' is' : 's are').' being read in the background (it can take a minute); '.(count($queued) === 1 ? 'it shows' : 'they show').' Ready when done. ' : '')
            .($imported ? "{$imported} answers imported. " : '')
            .($failed ? 'Could not use: '.implode('; ', $failed) : ''));

        $back = $request->input('category') === 'process' ? 'processes' : ($imported && ! $added && ! $queued ? 'answers' : 'files');

        return $this->done($request, $msg ?: 'Nothing was added.', ! ($failed && ! $added && ! $imported && ! $queued), $back);
    }

    private function guessCategory(string $name): string
    {
        $n = strtolower($name);

        return match (true) {
            (bool) preg_match('/process|sop\b|procedure|workflow|how ?we ?work|checklist|playbook|guideline|steps/', $n) => 'process',
            (bool) preg_match('/price|rate|tariff|offer|scheme/', $n) => 'pricing',
            (bool) preg_match('/return|refund|warranty|guarantee/', $n) => 'returns',
            (bool) preg_match('/ship|deliver|courier/', $n) => 'shipping',
            (bool) preg_match('/polic|terms|condition|privacy/', $n) => 'policy',
            (bool) preg_match('/faq|question/', $n) => 'faq',
            (bool) preg_match('/script|pitch|objection/', $n) => 'script',
            (bool) preg_match('/brochure|catalog|product|spec|leaflet|manual|guide|usage/', $n) => 'product',
            (bool) preg_match('/about|company|profile/', $n) => 'company',
            default => 'other',
        };
    }

    public function download(KbSource $source)
    {
        abort_unless($source->type === 'file' && $source->filePath() && is_file($source->filePath()), 404);

        return response()->file($source->filePath(), ['Content-Type' => $source->mime ?: 'application/octet-stream', 'Content-Disposition' => 'inline; filename="'.addslashes((string) $source->file_name).'"']);
    }

    // ── websites ────────────────────────────────────────────────────────────

    public function website(Request $request)
    {
        $this->mayEdit($request);
        $data = $request->validate([
            'url' => 'required|max:1000',
            'max_pages' => 'nullable|integer|min:1|max:300',
            'category' => ['nullable', Rule::in(array_keys(Knowledge::CATEGORIES))],
        ]);
        $url = Knowledge::cleanUrl($data['url']);
        if (! filter_var($url, FILTER_VALIDATE_URL) || ! in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
            return $this->done($request, 'That does not look like a website address. Example: www.yourcompany.com', false, 'websites');
        }
        $host = preg_replace('/^www\./', '', (string) parse_url($url, PHP_URL_HOST));
        $source = KbSource::create([
            'type' => 'website', 'title' => $host, 'url' => $url, 'category' => $data['category'] ?? 'company', 'status' => 'queued', 'is_active' => true,
            'meta' => ['max' => (int) ($data['max_pages'] ?? 30)],
        ]);
        Knowledge::startWebsite($source);
        if (! Settings::get('business_website')) {
            Settings::set('business_website', $url);
        }
        Knowledge::crawlOne($source->fresh());   // the first page now, the rest in the background

        return $this->done($request, "Reading {$host}. Pages appear here as they are read (up to ".($data['max_pages'] ?? 30).').', true, 'websites');
    }

    // ── notes and policies ──────────────────────────────────────────────────

    public function note(Request $request)
    {
        $this->mayEdit($request);
        $data = $request->validate([
            'id' => 'nullable|integer|exists:kb_sources,id',
            'title' => 'required|max:200',
            'body' => 'required|max:200000',
            'category' => ['required', Rule::in(array_keys(Knowledge::CATEGORIES))],
        ]);
        $note = KbSource::updateOrCreate(['id' => $data['id'] ?? null, 'type' => 'note'], [
            'title' => $data['title'], 'body' => $data['body'], 'category' => $data['category'], 'always_use' => $request->boolean('always_use'), 'status' => 'ready',
            'is_active' => KbSource::find($data['id'] ?? 0)?->is_active ?? true,
        ]);
        Knowledge::readNote($note);

        return $note->category === 'process'
            ? $this->done($request, 'Process saved. Your whole AI team follows it from now on.', true, 'processes')
            : $this->done($request, 'Note saved. Your team uses it straight away.', true, 'notes');
    }

    /** A written note or process as a Markdown (.md) file. */
    public function noteMarkdown(KbSource $source)
    {
        abort_unless($source->type === 'note', 404);
        $name = (Str::slug($source->title) ?: 'note').'.md';

        return response((string) $source->body, 200, ['Content-Type' => 'text/markdown; charset=utf-8', 'Content-Disposition' => 'attachment; filename="'.$name.'"']);
    }

    // ── any source ──────────────────────────────────────────────────────────

    public function sourceUpdate(Request $request, KbSource $source)
    {
        $this->mayEdit($request);
        $data = $request->validate([
            'title' => 'sometimes|required|max:200',
            'category' => ['sometimes', Rule::in(array_keys(Knowledge::CATEGORIES))],
            'description' => 'nullable|max:1000',
            'max_pages' => 'nullable|integer|min:1|max:300',
        ]);
        $descChanged = array_key_exists('description', $data) && trim((string) $data['description']) !== trim((string) $source->description);
        $source->fill(collect($data)->only(['title', 'category', 'description'])->all());
        foreach (['shareable', 'always_use'] as $flag) {
            if ($request->has($flag) || $request->has('_flags')) {
                $source->{$flag} = $request->boolean($flag);
            }
        }
        if (! empty($data['max_pages']) && $source->type === 'website') {
            $source->meta = array_merge($source->meta ?? [], ['max' => (int) $data['max_pages']]);
        }
        $source->save();
        if ($request->has('is_active') && $request->boolean('is_active') !== $source->is_active) {
            Knowledge::setActive($source, $request->boolean('is_active'));
        }
        if ($descChanged && $source->type === 'file') {
            Knowledge::readFile($source);
        }

        return $this->done($request, 'Saved.', true, $source->type === 'website' ? 'websites' : ($source->type === 'note' ? 'notes' : 'files'));
    }

    public function sourceRefresh(Request $request, KbSource $source)
    {
        $this->mayEdit($request);
        match ($source->type) {
            'website' => Knowledge::startWebsite($source),
            'note' => Knowledge::readNote($source),
            default => Knowledge::readFile($source),
        };

        return $this->done($request, $source->type === 'website' ? 'Reading the website again. New pages appear as they are read.' : 'Read again.', true, $source->type.'s');
    }

    public function sourceDelete(Request $request, KbSource $source)
    {
        $this->mayEdit($request);
        KbChunk::where('source_id', $source->id)->delete();
        if ($source->path) {
            File::deleteDirectory(dirname(\App\Support\Tenant::files($source->path)));
        }
        $type = $source->type;
        $source->delete();

        return $this->done($request, 'Removed from Knowledge.', true, $type.'s');
    }

    public function preview(KbSource $source)
    {
        $chunks = KbChunk::where('source_id', $source->id)->orderBy('position')->limit(400)->get(['title', 'url', 'content']);

        return response()->json([
            'title' => $source->title, 'type' => $source->type, 'status' => $source->status, 'error' => $source->error,
            'pages' => $source->type === 'website' ? $chunks->pluck('url')->filter()->unique()->values() : [],
            'passages' => $chunks->map(fn ($c) => ['title' => $c->title, 'url' => $c->url, 'text' => $c->content]),
            'more' => KbChunk::where('source_id', $source->id)->count() > 400,
        ]);
    }

    /** Live status of files and websites being read. */
    public function status()
    {
        return response()->json(KbSource::whereIn('type', ['website', 'file'])->get(['id', 'status', 'pages', 'chars', 'error'])
            ->map(fn ($s) => ['id' => $s->id, 'status' => $s->status, 'pages' => $s->pages, 'chars' => $s->chars, 'error' => $s->error]));
    }

    // ── test ────────────────────────────────────────────────────────────────

    public function test(Request $request, Brain $brain, LlmClient $llm)
    {
        $q = trim((string) $request->validate(['q' => 'required|max:1000'])['q']);
        $hits = Knowledge::search($q, 6);
        $reply = null;
        $how = 'none';
        $web = null;
        if ($brain->mode() !== 'local') {
            try {
                $s = Settings::all();
                $web = $brain->webAnswer(['history' => [['role' => 'user', 'content' => $q]]]);
                $system = "You are {$s['assistant_name']}, the WhatsApp assistant of {$s['business_name']}. Answer the customer's message in 1 to 3 short WhatsApp messages, "
                    ."using only facts from the knowledge base below".($web ? ' and, for general facts, FROM THE INTERNET' : '').". If the answer is not there, say you will check with the team.\n\n".Brain::businessBrief($q)
                    .($web ? "\n\nFROM THE INTERNET (never use it for our prices, stock or promises):\n{$web['answer']}" : '');
                $files = Knowledge::sendableList();
                if ($files !== '') {
                    $system .= "\n\nFILES YOU CAN SEND (mention the file if you would attach one):\n{$files}";
                }
                $reply = trim($llm->complete($system, [['role' => 'user', 'content' => $q]], 600));
                $how = 'ai';
            } catch (\Throwable $e) {
                $reply = null;
                $how = 'ai_failed';
            }
        }
        if ($reply === null || $reply === '') {
            $a = Knowledge::bestAnswer($q);
            $reply = $a?->answer;
            $how = $how === 'ai_failed' ? 'ai_failed' : ($a ? 'offline' : 'none');
        }

        return response()->json(['results' => $hits, 'reply' => $reply, 'how' => $how, 'web' => $web]);
    }
}
