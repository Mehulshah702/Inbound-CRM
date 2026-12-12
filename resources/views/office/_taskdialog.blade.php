{{-- Assign a task: to one or several AI employees, with an optional hand-over of the result to someone else. --}}
@php $aiTeam = $agents->where('type', 'ai')->where('enabled', true); $pre = isset($agent) ? $agent->id : null; @endphp
<dialog id="dlg-task" style="width:min(680px, calc(100vw - 32px))">
    <form method="post" action="{{ route('tasks.store') }}">
        @csrf
        <div class="dh"><h2>Assign a task</h2><button type="button" class="btn icon right" data-close aria-label="Close"><x-icon name="x" /></button></div>
        <div class="db fields">
            <div class="full voice-task" id="voice-task">
                <button type="button" class="voice-mic" data-voice-task aria-label="Say the task"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><rect x="9" y="3" width="6" height="11" rx="3"/><path d="M5.500 11a6.500 6.500 0 0013 0M12 17.500V21"/></svg></button>
                <div class="voice-copy">
                    <b data-voice-state>Say the task</b>
                    <span data-voice-live class="muted small">Tap the microphone and speak, in any language. For example: "Ravi, find 10 agri shops in Vadodara with phone numbers, urgent."</span>
                </div>
            </div>
            <div class="full"><label class="f">Who should do it? <span class="muted" style="font-weight:400">Pick one or several</span></label>
                <div class="pick" id="task-who">
                    @foreach ($aiTeam as $a)
                        <label><input type="checkbox" name="agent_ids[]" value="{{ $a->id }}" @checked($pre === $a->id)><span><i class="orb sm" style="--c:{{ $a->color }}">{{ mb_substr($a->name, 0, 1) }}</i><b>{{ $a->name }}</b><small>{{ $a->title }}</small></span></label>
                    @endforeach
                </div>
                <select name="agent_id" hidden aria-hidden="true" tabindex="-1"><option value=""></option>@foreach ($aiTeam as $a)<option value="{{ $a->id }}">{{ $a->name }}</option>@endforeach</select>
            </div>
            <div class="full"><label class="f" for="task-title">What is the task?</label><input id="task-title" type="text" name="title" required maxlength="200" placeholder="e.g. Collect 10 agri retail stores in Vadodara with phone numbers"></div>
            <div class="full"><label class="f" for="task-details">Details (optional)</label><textarea id="task-details" name="details" maxlength="4000" placeholder="Area, what to include, the format you want, anything to avoid…"></textarea></div>
            <div class="full"><label class="f">Kind of work</label>
                <div class="seg" data-radio="kind">
                    @foreach (['auto' => 'Decide for me', 'research' => 'Find on the web', 'write' => 'Write something', 'analyse' => 'Analyse our data'] as $k => $v)<label><input type="radio" name="kind" value="{{ $k }}" @checked($k === 'auto')><span>{{ $v }}</span></label>@endforeach
                </div>
                <div class="hint">"Find on the web" needs an AI key: it searches the live web and lists its sources.</div>
            </div>
            <div><label class="f" for="task-next">Then give the result to (optional)</label><select id="task-next" name="next_agent_id"><option value="">Nobody, just file it</option>@foreach ($aiTeam as $a)<option value="{{ $a->id }}">{{ $a->name }} – {{ $a->title }}</option>@endforeach</select></div>
            <div><label class="f" for="task-next-what">…who should then</label><input id="task-next-what" type="text" name="next_instructions" maxlength="1000" placeholder="e.g. write an intro message for each one"></div>
            <div><label class="f" for="task-prio">Priority</label><select id="task-prio" name="priority"><option value="normal">Normal</option><option value="high">High</option><option value="low">Low</option></select></div>
            <div><label class="f" for="task-repeat">Repeat</label><select id="task-repeat" name="repeat"><option value="">Just once</option><option value="daily">Every day</option><option value="weekly">Every week</option></select></div>
            <div class="full"><label class="f" for="task-due">Start at (optional)</label><input id="task-due" type="datetime-local" name="due_at"><div class="hint">Leave empty to start right away. Every result is filed in the Data room.</div></div>
        </div>
        <div class="df"><button type="button" class="btn" data-close>Cancel</button><button class="btn primary">Assign task</button></div>
    </form>
</dialog>
