@php
    $n = fn ($v) => rtrim(rtrim(number_format((float) $v, 2), '0'), '.');
@endphp
<x-layouts.app :title="$press">
    <x-page-head :back="route('paper.index', ['tab' => 'issues'])" :title="$press" :subtitle="__('Paper sent to this outside press or office, the printed rims it sent back with their waste, what is still with it, and its bills and payments.')" />
    @if ($errors->any())<div class="flash err" role="alert"><x-icon name="alert" />{{ $errors->first() }}</div>@endif

    @if ($bills->isNotEmpty() || $payments->isNotEmpty())
        {{-- Its printing and outer office work bills, and the money paid or advanced to it (off the manager's cash). --}}
        <div class="grid g3">
            <x-kpi icon="file" :label="__('Bills')" :foot="trans_choice(':count bill|:count bills', $bills->count())">Rs {{ number_format($billed) }}</x-kpi>
            <x-kpi icon="wallet" tone="good" :label="__('Paid and advanced')" :foot="trans_choice(':count payment|:count payments', $payments->count())">Rs {{ number_format($moneyGiven) }}</x-kpi>
            @if ($owed < 0)
                <x-kpi icon="download" tone="good" :label="__('Advance with :press', ['press' => $press])" :foot="__('The next bills use it up')">Rs {{ number_format(-$owed) }}</x-kpi>
            @else
                <x-kpi icon="alert" :tone="$owed > 0 ? 'bad' : 'good'" :label="__('Still to pay')" :foot="__('Bills less everything paid')">Rs {{ number_format($owed) }}</x-kpi>
            @endif
        </div>
    @endif

    @can('orders.manage')
        <div class="grid g-half">
            @if ($owed > 0)
                <form method="POST" action="{{ route('outside-presses.pay') }}" class="card">
                    @csrf
                    <input type="hidden" name="press" value="{{ $press }}">
                    <div class="card-h"><div><h3>{{ __('Pay') }}</h3><div class="sub">{{ __('Goes on the oldest unpaid bills first. Comes off the manager\'s cash.') }}</div></div></div>
                    <div class="card-b"><div class="form">
                        <x-field name="amount" type="number" min="1" step="1" :max="$owed" :label="__('Amount (Rs)')" :value="$owed" required />
                        <x-field name="paid_on" type="date" :label="__('Date')" :value="today()->toDateString()" :max="today()->toDateString()" required />
                        <x-field name="note" :label="__('Note')" full />
                    </div></div>
                    <div class="form-actions"><button class="btn primary" type="submit"><x-icon name="wallet" />{{ __('Pay') }}</button></div>
                </form>
            @endif
            <form method="POST" action="{{ route('outside-presses.advance') }}" class="card">
                @csrf
                <input type="hidden" name="press" value="{{ $press }}">
                <div class="card-h"><div><h3>{{ __('Give advance') }}</h3><div class="sub">{{ __('Money ahead of the bills; the next bills use it up. Comes off the manager\'s cash.') }}</div></div></div>
                <div class="card-b"><div class="form">
                    <x-field name="amount" type="number" min="1" step="1" :label="__('Amount (Rs)')" required />
                    <x-field name="paid_on" type="date" :label="__('Date')" :value="today()->toDateString()" :max="today()->toDateString()" required />
                    <x-field name="note" :label="__('Note')" full />
                </div></div>
                <div class="form-actions"><button class="btn" type="submit"><x-icon name="wallet" />{{ __('Give advance') }}</button></div>
            </form>
        </div>
    @endcan

    @if ($bills->isNotEmpty())
        <div class="card">
            <div class="card-h"><div><h3>{{ __('Bills') }}</h3><div class="sub">{{ __('Printing bills and outer office work bills.') }}</div></div></div>
            <div class="tbl-wrap"><table>
                <thead><tr><th>{{ __('Bill no.') }}</th><th>{{ __('Date') }}</th><th>{{ __('Bill') }}</th><th>{{ __('Book') }}</th><th>{{ __('Worked out') }}</th><th class="r">{{ __('Amount') }}</th><th>{{ __('Paid') }}</th><th></th></tr></thead>
                <tbody>
                @foreach ($bills as $b)
                    @php $got = $billPaid[$b->id] ?? 0; @endphp
                    <tr>
                        <td class="num"><b>{{ $b->bill_no }}</b></td>
                        <td><bdi dir="ltr">{{ $b->billed_on->format('j M Y') }}</bdi></td>
                        <td><x-badge :tone="$b->isPrinting() ? 'info' : 'mute'">{{ $b->isPrinting() ? __('Printing') : __('Outer office work') }}</x-badge></td>
                        <td>{{ $b->book_name }}@if ($b->form_numbers)<div class="meta">{{ __('Forma no.') }} {{ $b->form_numbers }}</div>@endif</td>
                        <td>@if ($b->isPrinting()){{ $b->colour ?: __('Single colour') }}: Rs {{ $n($b->ratePerRim()) }} × {{ $n($b->rims) }} {{ __('rims') }}@else{{ __(':f formas × Rs :r × :b thousand books', ['f' => $n($b->forms), 'r' => $n($b->rate), 'b' => $n($b->books)]) }}@if ($b->pinning_rate !== null)<div class="meta">{{ __('Pinning Rs :r per 1,000', ['r' => $n($b->pinning_rate)]) }}</div>@endif @endif</td>
                        <td class="r num"><b>Rs {{ number_format($b->amount) }}</b></td>
                        <td>@if ($got >= $b->amount)<x-badge tone="good">{{ __('Paid') }}</x-badge>@elseif ($got > 0)<x-badge tone="warn">{{ __('Rs :n paid', ['n' => number_format($got)]) }}</x-badge>@else<x-badge tone="bad">{{ __('Unpaid') }}</x-badge>@endif</td>
                        <td class="r">@can('orders.manage')<x-delete-button :action="route('records.destroy', ['outside-bill', $b->id])" :confirm="__('Delete bill :no?', ['no' => $b->bill_no])" :label="''" small aria-label="{{ __('Delete') }}" />@endcan</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        </div>
    @endif

    @if ($board)
        {{-- Books this outer office made on its work bills, sent on to the board office, and still has. --}}
        <div class="grid g-half" id="board">
            <div class="card">
                <div class="card-h"><div><h3>{{ __('Books for the board office') }}</h3><div class="sub">{{ __(':sent sent · :left still with :office', ['sent' => number_format($board['sent']), 'left' => number_format($board['left']), 'office' => $press]) }}</div></div></div>
                <div class="tbl-wrap"><table>
                    <thead><tr><th>{{ __('Book') }}</th><th class="r">{{ __('Books made') }}</th><th class="r">{{ __('Sent to board') }}</th><th class="r">{{ __('Still with them') }}</th></tr></thead>
                    <tbody>
                    @foreach ($board['books'] as $row)
                        <tr><td><b>{{ $row['book'] }}</b></td><td class="r num">{{ number_format($row['made']) }}</td><td class="r num"><b>{{ number_format($row['sent']) }}</b></td><td class="r num" @style(['color:var(--bad)' => $row['left'] < 0])>{{ number_format($row['left']) }}</td></tr>
                    @endforeach
                    </tbody>
                </table></div>
            </div>
            @can('orders.manage')
                <form method="POST" action="{{ route('outside-presses.board') }}" class="card">
                    @csrf
                    <input type="hidden" name="press" value="{{ $press }}">
                    <div class="card-h"><div><h3>{{ __('Sent to board') }}</h3><div class="sub">{{ __('Each time this office sends more books to the board office.') }}</div></div></div>
                    <div class="card-b"><div class="form">
                        <x-field name="book_name" :label="__('Book')" list="boardBooks" maxlength="150" autocomplete="off" required />
                        <datalist id="boardBooks">@foreach ($board['books'] as $row)<option value="{{ $row['book'] }}">{{ __(':n still with them', ['n' => number_format($row['left'])]) }}</option>@endforeach</datalist>
                        <x-field name="books" type="number" min="1" step="1" :label="__('Books')" required />
                        <x-field name="sent_on" type="date" :label="__('Date')" :value="today()->toDateString()" :max="today()->toDateString()" required />
                        <x-field name="note" :label="__('Note')" />
                    </div></div>
                    <div class="form-actions"><button class="btn primary" type="submit"><x-icon name="send" />{{ __('Save') }}</button></div>
                </form>
            @endcan
        </div>
        @if ($boardSends->isNotEmpty())
            <div class="card">
                <div class="card-h"><div><h3>{{ __('Sent to board') }}</h3></div></div>
                <div class="tbl-wrap"><table>
                    <thead><tr><th>{{ __('Date') }}</th><th>{{ __('Book') }}</th><th class="r">{{ __('Books') }}</th><th>{{ __('Note') }}</th><th></th></tr></thead>
                    <tbody>
                    @foreach ($boardSends as $s)
                        <tr>
                            <td><bdi dir="ltr">{{ $s->sent_on->format('j M Y') }}</bdi></td>
                            <td>{{ $s->book_name }}</td>
                            <td class="r num"><b>{{ number_format($s->books) }}</b></td>
                            <td>{{ $s->note ?: ($s->outside_bill_id ? __('With its bill') : '—') }}</td>
                            <td class="r">@can('orders.manage')<x-delete-button :action="route('records.destroy', ['outside-board-send', $s->id])" :confirm="__('Delete this entry?')" :label="''" small aria-label="{{ __('Delete') }}" />@endcan</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table></div>
            </div>
        @endif
    @endif

    @if ($payments->isNotEmpty())
        <div class="card">
            <div class="card-h"><div><h3>{{ __('Money given') }}</h3><div class="sub">{{ __('Payments and advances, each in Cash-out.') }}</div></div></div>
            <div class="tbl-wrap"><table>
                <thead><tr><th>{{ __('Date') }}</th><th>{{ __('Kind') }}</th><th>{{ __('Note') }}</th><th class="r">{{ __('Amount') }}</th><th></th></tr></thead>
                <tbody>
                @foreach ($payments as $p)
                    <tr>
                        <td><bdi dir="ltr">{{ $p->paid_on->format('j M Y') }}</bdi></td>
                        <td><x-badge :tone="$p->isAdvance() ? 'warn' : 'good'">{{ $p->isAdvance() ? __('Advance') : __('Payment') }}</x-badge></td>
                        <td>{{ $p->note ?: '—' }}</td>
                        <td class="r num"><b>Rs {{ number_format($p->amount) }}</b></td>
                        <td class="r">@can('orders.manage')<x-delete-button :action="route('records.destroy', ['outside-press-payment', $p->id])" :confirm="__('Delete this payment? It is also taken out of Cash-out.')" :label="''" small aria-label="{{ __('Delete') }}" />@endcan</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
        </div>
    @endif

    @if ($issues->isNotEmpty())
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
    @endif
</x-layouts.app>
