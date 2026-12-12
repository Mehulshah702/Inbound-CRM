<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Models\Document;
use App\Models\Task;
use App\Pilot\DataRoom;
use App\Pilot\GoogleDrive;
use App\Pilot\Log;
use App\Pilot\Settings;
use Illuminate\Http\Request;

/** The data room: everything the team has collected or written, in one place. */
class DataRoomController extends Controller
{
    /** The data center is locked with a passcode (Settings → Security). Google Drive sign-in pages stay reachable. */
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            if (\App\Pilot\DataCenter::open($request)) {
                return $next($request);
            }
            if ($request->expectsJson()) {
                return response()->json(['message' => 'The data center is locked. Enter the passcode first.', 'locked' => true], 423);
            }

            return response()->view('dataroom.locked', ['allowed' => $request->user()->can_do('datacenter'), 'isDefault' => \App\Pilot\DataCenter::isDefault() && $request->user()->is_director]);
        })->except(['googleConnect', 'googleCallback', 'googleDisconnect']);
    }

    public function index(Request $request)
    {
        $q = trim((string) $request->query('q'));
        $docs = Document::with('agent')
            ->when($q !== '', fn ($x) => $x->where(fn ($y) => $y->where('title', 'like', "%{$q}%")->orWhere('body', 'like', "%{$q}%")))
            ->when($request->query('by'), fn ($x, $by) => $x->where('agent_id', $by))
            ->when($request->query('kind'), fn ($x, $k) => $x->where('kind', $k))
            ->latest('id')->paginate(30)->withQueryString();

        return view('dataroom.index', [
            'docs' => $docs, 'q' => $q, 'agents' => Agent::orderBy('name')->get(),
            'counts' => Document::selectRaw('kind, count(*) as n')->groupBy('kind')->pluck('n', 'kind'),
            'folder' => (string) Settings::get('drive_folder', ''), 'google' => GoogleDrive::connected(),
        ]);
    }

    public function show(Document $document)
    {
        return view('dataroom.show', [
            'doc' => $document->load('agent', 'task'), 'html' => DataRoom::html($document->body), 'hasTable' => DataRoom::csv($document) !== null,
            'agents' => Agent::where('enabled', true)->orderBy('name')->get(),
            'used' => Task::with('agent')->where('parent_task_id', $document->task_id)->whereNotNull('parent_task_id')->latest('id')->get(),
        ]);
    }

    public function download(Document $document, string $format)
    {
        abort_unless(in_array($format, ['md', 'csv']), 404);
        $body = $format === 'csv' ? DataRoom::csv($document) : DataRoom::markdown($document);
        abort_if($body === null, 404, 'This document has no table to export.');

        return response($body, 200, ['Content-Type' => $format === 'csv' ? 'text/csv; charset=UTF-8' : 'text/markdown; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.DataRoom::fileName($document, $format).'"']);
    }

    /** Give this document to another employee as the material for a new task. */
    public function forward(Request $request, Document $document)
    {
        $data = $request->validate(['agent_id' => 'required|exists:agents,id', 'instructions' => 'required|max:1000']);
        $source = $document->task ?? Task::create(['agent_id' => $document->agent_id ?? $data['agent_id'], 'title' => $document->title, 'status' => 'done', 'result' => $document->body, 'document_id' => $document->id, 'finished_at' => now(), 'source' => 'system']);
        if (! $document->task_id) {
            $document->update(['task_id' => $source->id]);
        }
        $task = Task::create(['agent_id' => $data['agent_id'], 'parent_task_id' => $source->id, 'title' => mb_substr($data['instructions'], 0, 200), 'details' => 'Work from the document "'.$document->title.'" in the Data room. '.$data['instructions'], 'status' => 'queued', 'source' => 'handoff']);
        Log::add($task->agent, 'task_new', 'Received "'.mb_substr($document->title, 0, 60).'" from the Data room to work on');

        return back()->with('ok', 'Sent to '.$task->agent->name.'. The new result will appear here when it is ready.');
    }

    public function resync(Document $document)
    {
        DataRoom::sync($document);
        $document->save();

        return back()->with($document->drive_status === 'failed' ? 'err' : 'ok', $document->drive_status === 'saved' ? 'Saved a copy.' : ($document->drive_status === 'failed' ? 'Could not save a copy: '.$document->drive_ref : 'No folder or Google Drive is set up yet (Settings → Data room).'));
    }

    public function destroy(Document $document)
    {
        if ($document->file_path && is_file($document->file_path)) {
            @unlink($document->file_path);
        }
        $document->delete();

        return redirect()->route('dataroom')->with('ok', 'Document removed from the Data room. Copies already saved elsewhere are not touched.');
    }

    // ---- Google Drive sign-in ----

    // ---------------------------------------------------------------- folder on this computer

    private function mayChangeFolder(Request $request): void
    {
        abort_unless($request->user()->is_director || $request->user()->can_do('settings'), 403, 'Only the Director (or someone with Settings access) can change the folder.');
    }

    /** Opens the Mac's "Choose folder" window, then saves the chosen folder. */
    public function chooseFolder(Request $request)
    {
        $this->mayChangeFolder($request);
        @set_time_limit(320);
        try {
            $picked = DataRoom::pickFolder();
            if ($picked === null) {
                return response()->json(['cancelled' => true]);
            }

            return $this->useFolder($picked);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    /** Saves a typed folder path, or stops copying when it is empty. */
    public function saveFolder(Request $request)
    {
        $this->mayChangeFolder($request);
        $path = trim((string) $request->validate(['folder' => 'nullable|string|max:400'])['folder']);
        if ($path === '') {
            Settings::set('drive_folder', '');

            return response()->json(['ok' => true, 'folder' => '', 'message' => 'Copies are no longer saved to a folder. Everything stays in Pilot.']);
        }
        try {
            return $this->useFolder($path);
        } catch (\Throwable $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }
    }

    private function useFolder(string $path)
    {
        $folder = DataRoom::checkFolder($path);
        Settings::set('drive_folder', $folder);
        \App\Pilot\Log::add(null, 'dataroom', 'Data room copies now go to '.$folder);

        return response()->json(['ok' => true, 'folder' => $folder, 'documents' => Document::count(),
            'message' => 'New documents are saved to '.$folder.'. Use "Copy all documents now" for the ones already here.']);
    }

    /** Copies every document already in the data room into the folder (and to Google Drive when connected). */
    public function copyAll(Request $request)
    {
        $this->mayChangeFolder($request);
        if (trim((string) Settings::get('drive_folder', '')) === '' && ! GoogleDrive::connected()) {
            return response()->json(['error' => 'Choose a folder first.'], 422);
        }
        @set_time_limit(600);
        $ok = $failed = 0;
        $last = null;
        foreach (Document::orderBy('id')->limit(2000)->get() as $doc) {
            DataRoom::sync($doc);
            $doc->save();
            $doc->drive_status === 'failed' ? $failed++ : $ok++;
            $last = $doc->drive_status === 'failed' ? $doc->drive_ref : $last;
        }

        return response()->json(['ok' => true, 'saved' => $ok, 'failed' => $failed,
            'message' => "Copied {$ok} document".($ok === 1 ? '' : 's').($failed ? ", {$failed} failed: ".mb_substr((string) $last, 0, 160) : '.')]);
    }

    /** Shows the folder in Finder on this Mac. */
    public function openFolder(Request $request)
    {
        $folder = (string) Settings::get('drive_folder', '');
        if ($folder === '' || ! is_dir($folder)) {
            return response()->json(['error' => 'No folder chosen yet.'], 422);
        }
        if (PHP_OS_FAMILY === 'Darwin') {
            exec('open '.escapeshellarg($folder).' > /dev/null 2>&1 &');
        } elseif (PHP_OS_FAMILY === 'Windows') {
            pclose(popen('start "" explorer '.escapeshellarg($folder), 'r'));
        } else {
            return response()->json(['error' => 'Open this folder yourself: '.$folder], 422);
        }

        return response()->json(['ok' => true]);
    }

    public function googleConnect(Request $request)
    {
        abort_unless($request->user()->allows('settings'), 403);
        if (! GoogleDrive::configured()) {
            return redirect()->to(route('settings').'#data')->with('err', 'Save the Google client ID and client secret first.');
        }
        $request->session()->put('google_state', $state = bin2hex(random_bytes(16)));

        return redirect()->away(GoogleDrive::authUrl($state));
    }

    public function googleCallback(Request $request)
    {
        abort_unless($request->user()->allows('settings'), 403);
        $back = redirect()->to(route('settings').'#data');
        if ($request->query('error') || ! hash_equals((string) $request->session()->pull('google_state', ''), (string) $request->query('state'))) {
            return $back->with('err', 'Google sign-in was cancelled or did not match. Try again.');
        }
        try {
            GoogleDrive::connect((string) $request->query('code'));
        } catch (\Throwable $e) {
            return $back->with('err', 'Google Drive could not be connected: '.mb_substr($e->getMessage(), 0, 200));
        }

        return $back->with('ok', 'Google Drive connected. New results are saved to the folder "Pilot Data Room".');
    }

    public function googleDisconnect(Request $request)
    {
        abort_unless($request->user()->allows('settings'), 403);
        GoogleDrive::disconnect();

        return redirect()->to(route('settings').'#data')->with('ok', 'Google Drive disconnected.');
    }
}
