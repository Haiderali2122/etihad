@php
    $n = fn ($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
@endphp
<x-layouts.app :title="$press">
    <x-page-head :back="route('paper.index', ['tab' => 'issues'])" :title="$press" :subtitle="__('Paper sent to this outside press, the printed rims it sent back with their waste, and what is still with it.')" />
    @if ($errors->any())<div class="flash err" role="alert"><x-icon name="alert" />{{ $errors->first() }}</div>@endif

    <div class="grid g4">
        <x-kpi :href="route('details.show', ['stat' => 'press', 'press' => $press, 'show' => 'given'])" icon="send" :label="__('Total rims given')" :foot="__(':n times', ['n' => $issues->count()])">{{ number_format($given) }}</x-kpi>
        <x-kpi :href="route('details.show', ['stat' => 'press', 'press' => $press, 'show' => 'returned'])" icon="download" tone="good" :label="__('Rims returned')">{{ $n($returned) }}</x-kpi>
        <x-kpi :href="route('details.show', ['stat' => 'press', 'press' => $press, 'show' => 'waste'])" icon="alert" tone="warn" :label="__('Waste')" :foot="__('Four colour 3%, single colour 2%')">{{ $n($waste) }}</x-kpi>
        {{-- Below nothing once waste is taken off: the press owes those rims. --}}
        @if ($remaining < 0)
            <x-kpi :href="route('details.show', ['stat' => 'press', 'press' => $press])" icon="paper" tone="bad" :label="__('Owed by :press', ['press' => $press])" :foot="__('Remaining rims went below zero after waste')"><bdi dir="ltr">{{ $n($remaining) }}</bdi></x-kpi>
        @else
            <x-kpi :href="route('details.show', ['stat' => 'press', 'press' => $press])" icon="paper" :tone="$remaining > 0 ? 'warn' : 'good'" :label="__('Remaining rims')" :foot="__('Given less returned and waste')">{{ $n($remaining) }}</x-kpi>
        @endif
    </div>

    <div class="grid g-half">
        {{-- Which stocks the rims came from. --}}
        <div class="card">
            <div class="card-h"><div><h3>{{ __('Rims from each stock') }}</h3><div class="sub">{{ __('Whose paper and which paper was sent to this press.') }}</div></div></div>
            <div class="tbl-wrap"><table>
                <thead><tr><th>{{ __('Whose paper') }}</th><th>{{ __('Paper') }}</th><th class="r">{{ __('Times') }}</th><th class="r">{{ __('Rims') }}</th></tr></thead>
                <tbody>
                @foreach ($stocks as $s)
                    <tr><td><b>{{ $s['party']?->name }}</b></td><td>{{ $s['paper']?->code }}<div class="meta">{{ $s['paper']?->label() }}</div></td><td class="r num">{{ $s['times'] }}</td><td class="r num"><b>{{ number_format($s['rims']) }}</b></td></tr>
                @endforeach
                <tr><td colspan="3"><b>{{ __('Total') }}</b></td><td class="r num"><b>{{ number_format($given) }}</b></td></tr>
                </tbody>
            </table></div>
        </div>

        @can('paper.issue')
            <form method="POST" action="{{ route('paper-presses.returns.store') }}" class="card">
                @csrf
                <input type="hidden" name="press" value="{{ $press }}">
                <div class="card-h"><div><h3>{{ __('Rims returned') }}</h3><div class="sub">{{ __('Printed rims this press sent back.') }}</div></div></div>
                <div class="card-b"><div class="form">
                    <x-field name="book_name" :label="__('Book name')" list="pressBooks" maxlength="150" autocomplete="off" required />
                    <datalist id="pressBooks">@foreach ($books as $b)<option value="{{ $b }}">@endforeach</datalist>
                    <x-field name="form_numbers" :label="__('Form numbers')" :placeholder="__('e.g. 1-4')" maxlength="80" />
                    <x-field name="rims" type="number" step="0.01" min="0.01" :label="__('Number of rims')" required />
                    {{-- Tick the colour only when it was printed so; it decides the waste. Nothing ticked: no waste. --}}
                    <div @class(['field', 'has-err' => $errors->has('colour')])>
                        <label>{{ __('Colour (waste)') }}</label>
                        <div style="display:flex;gap:16px;flex-wrap:wrap;padding-top:6px">
                            @foreach ($colours as $c)
                                <label style="display:flex;gap:6px;align-items:center;cursor:pointer;font-weight:400"><input type="checkbox" name="colour" value="{{ $c->value }}" data-colour @checked(old('colour') === $c->value)> {{ $c->label() }} ({{ $c->wastePercent() }}%)</label>
                            @endforeach
                        </div>
                        @error('colour')<span class="err">{{ $message }}</span>@enderror
                    </div>
                    <div class="field"><label>{{ __('Waste') }}</label><div class="calc" style="padding:10px 14px"><div class="big num" id="pressWaste" style="font-size:20px">0</div></div></div>
                    <x-field name="returned_on" type="date" :label="__('Date')" :value="today()->toDateString()" :max="today()->toDateString()" required />
                    <x-field name="note" :label="__('Note')" full />

                    {{-- Loading the rims back is paid to Younus: optional. --}}
                    @if ($canKhata)
                        <div class="field full">
                            <label style="display:flex;gap:8px;align-items:center;cursor:pointer"><input type="hidden" name="to_khata" value="0"><input type="checkbox" name="to_khata" value="1" id="f_to_khata" @checked(old('to_khata'))> {{ __('Add to Younus ka khata (loading)') }}</label>
                        </div>
                        <div class="field" data-khata @if (! old('to_khata')) hidden @endif>
                            <label for="f_rate">{{ __('Rate per quantity (Rs)') }} <span class="muted">*</span></label>
                            <input type="number" id="f_rate" name="rate" step="0.01" min="0" value="{{ old('rate', $lastRate) }}">
                            @error('rate')<span class="err">{{ $message }}</span>@enderror
                        </div>
                        <div class="field" data-khata @if (! old('to_khata')) hidden @endif>
                            <label for="f_loaded_on">{{ __('Loading date') }} <span class="muted">*</span></label>
                            <input type="date" id="f_loaded_on" name="loaded_on" value="{{ old('loaded_on', today()->toDateString()) }}" max="{{ today()->toDateString() }}">
                            @error('loaded_on')<span class="err">{{ $message }}</span>@enderror
                        </div>
                        <div class="field" data-khata @if (! old('to_khata')) hidden @endif><label>{{ __('Loading amount') }}</label><div class="calc" style="padding:10px 14px"><div class="big num" id="khataAmount" style="font-size:20px">Rs 0</div></div></div>
                    @endif
                </div></div>
                <div class="form-actions"><button class="btn primary" type="submit"><x-icon name="check" />{{ __('Save return') }}</button></div>
            </form>
            <script>
                (() => {
                    const rims = document.getElementById('f_rims'), boxes = [...document.querySelectorAll('[data-colour]')], waste = document.getElementById('pressWaste');
                    const pct = @js(collect($colours)->mapWithKeys(fn ($c) => [$c->value => $c->wastePercent()]));
                    const tick = document.getElementById('f_to_khata'), rate = document.getElementById('f_rate'), amount = document.getElementById('khataAmount');
                    const calc = () => {
                        const r = +rims.value || 0;
                        const ticked = boxes.find(b => b.checked);
                        waste.textContent = (Math.round(r * (ticked ? pct[ticked.value] : 0)) / 100).toLocaleString('en-PK') + ' ' + @js(__('rims'));
                        if (amount) { amount.textContent = 'Rs ' + Math.round(r * (+rate.value || 0)).toLocaleString('en-PK'); }
                    };
                    // One colour at a time; ticking it again clears it.
                    boxes.forEach(b => b.addEventListener('change', () => { if (b.checked) { boxes.forEach(o => { if (o !== b) { o.checked = false; } }); } calc(); }));
                    [rims, rate].forEach(el => el?.addEventListener('input', calc)); calc();
                    tick?.addEventListener('change', () => document.querySelectorAll('[data-khata]').forEach(f => { f.hidden = !tick.checked; f.querySelectorAll('input').forEach(i => i.required = tick.checked); }));
                })();
            </script>
        @endcan
    </div>

    <div class="card">
        <div class="card-h"><div><h3>{{ __('Returns') }}</h3><div class="sub">{{ __('Each lot of printed rims sent back, with its waste.') }}</div></div></div>
        <div class="tbl-wrap"><table>
            <thead><tr><th>{{ __('Date') }}</th><th>{{ __('Book') }}</th><th>{{ __('Form numbers') }}</th><th>{{ __('Colour') }}</th><th class="r">{{ __('Rims') }}</th><th class="r">{{ __('Waste') }}</th><th>{{ __('Younus ka khata') }}</th><th></th></tr></thead>
            <tbody>
            @forelse ($returns as $r)
                <tr>
                    <td><bdi dir="ltr">{{ $r->returned_on->format('j M Y') }}</bdi></td>
                    <td><b>{{ $r->book_name ?: '—' }}</b>@if ($r->note)<div class="meta">{{ $r->note }}</div>@endif</td>
                    <td>{{ $r->form_numbers ?: '—' }}</td>
                    <td>@if ($r->colour)<x-badge :tone="$r->colour === \App\Enums\PrintColour::FourColour ? 'info' : 'mute'">{{ $r->colour->label() }}</x-badge>@else — @endif</td>
                    <td class="r num"><b>{{ $n($r->rims) }}</b></td>
                    <td class="r num">@if ((float) $r->waste_rims > 0){{ $n($r->waste_rims) }}<div class="meta">{{ $n($r->waste_percent) }}%</div>@else — @endif</td>
                    <td>@if ($r->rimLoading)<a href="{{ route('rim-loadings.index', ['week' => $r->rimLoading->loaded_on->toDateString()]) }}">Rs {{ number_format($r->rimLoading->amount) }}</a><div class="meta">{{ $r->rimLoading->loaded_on->format('j M Y') }} · {{ $r->rimLoading->isPaid() ? __('Paid') : __('Unpaid') }}</div>@else — @endif</td>
                    <td class="r">@can('paper.issue')<x-delete-button :action="route('records.destroy', ['press-return', $r->id])" :confirm="$r->rimLoading ? __('Delete this return? Its line in Younus ka khata is also removed.') : __('Delete this return?')" :label="''" small aria-label="{{ __('Delete') }}" />@endcan</td>
                </tr>
            @empty
                <tr><td colspan="8"><div class="empty"><b>{{ __('Nothing returned yet') }}</b></div></td></tr>
            @endforelse
            @if ($returns->count() > 1)
                <tr><td colspan="4"><b>{{ __('Total') }}</b></td><td class="r num"><b>{{ $n($returned) }}</b></td><td class="r num"><b>{{ $n($waste) }}</b></td><td colspan="2"></td></tr>
            @endif
            </tbody>
        </table></div>
    </div>

    <div class="card">
        <div class="card-h"><div><h3>{{ __('Paper sent') }}</h3></div></div>
        <div class="tbl-wrap"><table>
            <thead><tr><th>{{ __('Date') }}</th><th>{{ __('Reference') }}</th><th>{{ __('Paper') }}</th><th>{{ __('Whose paper') }}</th><th class="r">{{ __('Rims') }}</th></tr></thead>
            <tbody>
            @foreach ($issues as $i)
                <tr data-href="{{ route('records.show', ['paper-issue', $i->id]) }}">
                    <td><bdi dir="ltr">{{ $i->issued_on->format('j M Y') }}</bdi></td>
                    <td>{{ $i->reference ?: '—' }}<div class="meta">{{ $i->book_name }}</div></td>
                    <td>{{ $i->paperType?->code }}<div class="meta">{{ $i->paperType?->label() }}</div></td>
                    <td>{{ $i->party?->name }}</td>
                    <td class="r num"><b>{{ number_format($i->quantity) }}</b></td>
                </tr>
            @endforeach
            </tbody>
        </table></div>
    </div>
</x-layouts.app>
