@php $sfx = $first ? 'a' : 'b'; @endphp
<div class="lf-get" data-get>
    <div class="seg lf-get-tabs" role="tablist">
        <button type="button" class="on" data-tab="sheet">Upload a sheet</button>
        <button type="button" data-tab="google">Search Google</button>
    </div>

    <div class="lf-pane" data-pane="sheet">
        <label class="lf-drop" for="lf-file-{{ $sfx }}">
            <x-icon name="upload" />
            <b>Drop an Excel or CSV file here</b>
            <span class="small muted">or click to choose · .xlsx or .csv, up to 5,000 rows · Pilot finds the phone, name and city columns</span>
            <input type="file" id="lf-file-{{ $sfx }}" accept=".xlsx,.csv,.txt,.tsv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv" data-file hidden>
        </label>
    </div>

    <form class="lf-pane stack" data-pane="google" data-google hidden>
        @if (! $canSearch)
            <p class="small lf-warn-inline"><x-icon name="alert" /> Google search needs an AI key with web search (Claude, OpenAI or Gemini). <a href="{{ route('settings') }}#ai">Add one in Settings → AI</a>.</p>
        @endif
        <div class="lf-two">
            <div><label class="f">Who are you looking for?</label><input name="what" required maxlength="200" placeholder="e.g. pesticide and fertiliser dealers"></div>
            <div><label class="f">Where?</label><input name="where" maxlength="120" placeholder="e.g. Rajkot, Gujarat"></div>
        </div>
        <div class="lf-two">
            <div><label class="f">Anything else? (optional)</label><input name="hints" maxlength="400" placeholder="e.g. wholesale only, has a shop, sells seeds too"></div>
            <div><label class="f">About how many</label><select name="count"><option>10</option><option selected>20</option><option>30</option><option>40</option></select></div>
        </div>
        <p class="hint">The AI searches Google, IndiaMART, JustDial and business sites and lists only businesses it actually found, with the page link. It never makes up numbers. Takes up to a minute.</p>
        <div class="row"><button class="btn primary right" {{ $canSearch ? '' : 'disabled' }}><x-icon name="search" /> Find leads</button></div>
    </form>
</div>
