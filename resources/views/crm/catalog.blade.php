@extends('layouts.app')
@section('title', 'Catalogue')
@section('subtitle', 'What your AI team sells. They quote only what is written here.')
@section('actions')
    <button class="btn primary" data-open="dlg-product" data-title="Add product" data-fill='{"is_active":1,"stock":0}'><x-icon name="plus" /> Add product</button>
@endsection

@section('content')
<div class="grid g3">
    @forelse ($products as $p)
        <div class="card stack" style="gap:10px">
            <div class="row"><span class="ico"><x-icon name="catalog" /></span><div class="grow"><h2 class="truncate">{{ $p->name }}</h2><div class="tiny muted">SKU {{ $p->sku }}</div></div><span class="chip {{ $p->is_active ? 'mint' : '' }}">{{ $p->is_active ? 'Selling' : 'Hidden' }}</span></div>
            <div class="row"><span class="num" style="font-size:24px;font-weight:650">₹{{ \App\Pilot\Orders::money($p->price) }}</span>@if ($p->mrp > $p->price)<span class="muted" style="text-decoration:line-through">₹{{ \App\Pilot\Orders::money($p->mrp) }}</span>@endif<span class="chip right {{ $p->stock <= 5 ? 'rose' : '' }}">{{ $p->stock }} in stock</span></div>
            @if ($p->prices)<div class="row tiny muted" style="gap:10px;flex-wrap:wrap">@foreach ((array) $p->prices as $k => $v)@if ($v)<span>{{ \App\Models\Product::TYPES[$k] ?? $k }} ₹{{ \App\Pilot\Orders::money($v) }}</span>@endif @endforeach</div>@endif
            <p class="small muted">{{ \Illuminate\Support\Str::limit($p->description, 140) }}</p>
            @if ($p->reorder_days || $p->season_months)<div class="tiny muted">@if ($p->reorder_days)Reorder reminder after {{ $p->reorder_days }} days. @endif @if ($p->season_months)Season: {{ collect(explode(',', $p->season_months))->map(fn ($m) => \Carbon\Carbon::create(null, (int) trim($m) ?: 1)->format('M'))->implode(', ') }}@endif</div>@endif
            <div class="row">
                <button class="btn sm" data-open="dlg-product" data-title="Edit product" data-fill="{{ json_encode($p->only(['id', 'name', 'sku', 'price', 'mrp', 'stock', 'description', 'benefits', 'unit', 'hsn', 'reorder_days', 'season_months']) + ['gst_rate' => $p->gst_rate !== null ? (string) (int) $p->gst_rate : '', 'is_active' => (int) $p->is_active] + collect(['retailer', 'dealer', 'distributor'])->mapWithKeys(fn ($k) => ['price_'.$k => $p->prices[$k] ?? ''])->all()) }}"><x-icon name="edit" /> Edit</button>
                <form class="right" method="post" action="{{ route('catalog.delete', $p) }}" data-confirm="Remove {{ $p->name }}? Past orders are kept.">@csrf @method('delete')<button class="btn sm danger"><x-icon name="trash" /></button></form>
            </div>
        </div>
    @empty
        <div class="card empty" style="grid-column:1/-1"><b>No products yet</b>Add your products so your team can sell them.</div>
    @endforelse
</div>

<dialog id="dlg-product">
    <form method="post" action="{{ route('catalog.save') }}">
        @csrf
        <input type="hidden" name="id">
        <div class="dh"><h2 data-title="Product">Product</h2><button type="button" class="btn icon right" data-close><x-icon name="x" /></button></div>
        <div class="db fields">
            <div class="full"><label class="f">Product name</label><input type="text" name="name" required></div>
            <div><label class="f">SKU (short code)</label><input type="text" name="sku" required placeholder="HG-1"></div>
            <div><label class="f">Stock</label><input type="number" name="stock" required></div>
            <div><label class="f">Selling price (₹)</label><input type="number" step="0.01" name="price" required></div>
            <div><label class="f">MRP (₹, optional)</label><input type="number" step="0.01" name="mrp"></div>
            <div><label class="f">Unit</label><input type="text" name="unit" maxlength="12" placeholder="L, kg, Nos"></div>
            <div><label class="f">HSN code</label><input type="text" name="hsn" maxlength="12" placeholder="3808"></div>
            <div><label class="f">GST %</label><select name="gst_rate"><option value="">Accounts default</option>@foreach ([0, 5, 12, 18, 28] as $g)<option value="{{ $g }}">{{ $g }}%</option>@endforeach</select></div>
            <div></div>
            <div class="full"><label class="f">Price for each customer type (₹, leave empty to use the selling price)</label>
                <div class="price-tiers">@foreach (['retailer' => 'Retailer', 'dealer' => 'Dealer', 'distributor' => 'Distributor'] as $k => $l)<label><span>{{ $l }}</span><input type="number" step="0.01" min="0" name="price_{{ $k }}"></label>@endforeach</div>
                <div class="tiny muted">Farmers and anyone without a type pay the selling price. Set a person's type on their lead card. The AI quotes, and PIs use, the right price.</div></div>
            <div><label class="f">Remind to reorder after (days)</label><input type="number" min="0" max="365" name="reorder_days" placeholder="e.g. 45"></div>
            <div><label class="f">Season months</label><input type="text" name="season_months" maxlength="40" placeholder="6,7" pattern="[0-9, ]*">
                <div class="row season-pick" style="gap:4px;margin-top:5px"><button type="button" class="btn sm" data-season="6,7">Kharif</button><button type="button" class="btn sm" data-season="10,11">Rabi</button><button type="button" class="btn sm" data-season="2,3">Zaid</button></div></div>
            <div class="full tiny muted" style="margin-top:-6px">Past buyers get a friendly reminder when it is time to reorder, and at the start of the season. Switch these on in Follow-ups.</div>
            <div class="full"><label class="f">Description</label><textarea name="description" placeholder="What it is, size, what is in the pack, how to use"></textarea></div>
            <div class="full"><label class="f">Benefits the AI may mention</label><textarea name="benefits" placeholder="Only true, approved points"></textarea></div>
            <div class="full"><label class="switch"><input type="checkbox" name="is_active" value="1" checked><i></i> Available for sale</label></div>
        </div>
        <div class="df"><button type="button" class="btn" data-close>Cancel</button><button class="btn primary">Save product</button></div>
    </form>
</dialog>
@endsection

@push('head')
<style>.price-tiers{display:grid;grid-template-columns:repeat(3,1fr);gap:8px}.price-tiers span{display:block;font-size:12px;color:var(--muted);margin-bottom:3px}</style>
@endpush
@push('scripts')
<script>document.addEventListener('click',e=>{const b=e.target.closest('[data-season]');if(!b)return;const i=b.closest('form').elements.season_months;i.value=i.value===b.dataset.season?'':b.dataset.season;});</script>
@endpush
