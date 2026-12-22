@php
    $n = fn ($v) => rtrim(rtrim(number_format((float) $v, 3), '0'), '.');
    $title = $printing ? __('Outside press printing bill') : __('Outer office work bill');
    $fields = $printing ? ['press_name', 'book_name', 'form_numbers', 'colour', 'rate', 'rims'] : ['press_name', 'book_name', 'forms', 'rate', 'books', 'pinning', 'pinning_rate'];
    $rows = array_values(array_filter((array) old('rows', []), fn ($r) => is_array($r) && collect($r)->except(['pinning', 'to_board'])->contains(fn ($v) => filled($v))));
    // Always one empty row at the end; filling it opens the next one.
    $rows[] = [];
@endphp
<x-layouts.app :title="$title">
    <x-page-head :title="$title" :subtitle="$printing
        ? __('Printed rims an outside press sent back, billed per rim: the rate is per colour, so four colour is 4 × the rate. One row per bill; a new row opens as you fill one.')
        : __('Work done at an outer office: rate × formas is the price of 1,000 books, × the books (in thousands). Tick pinning to add its rate per 1,000 books. One row per bill; a new row opens as you fill one.')" />
    @if ($errors->any())<div class="flash err" role="alert"><x-icon name="alert" />{{ $errors->first() }}</div>@endif

    @can('orders.manage')
        <form method="POST" action="{{ route('outside-bills.store') }}" class="card" id="billForm">
            @csrf
            <input type="hidden" name="kind" value="{{ $kind }}">
            <div class="card-h">
                <div><h3>{{ __('New bills') }}</h3><div class="sub">{{ __('Pick a name from the list or type a new one.') }}</div></div>
                <div style="display:flex;gap:8px;align-items:center"><label for="f_billed_on" class="muted">{{ __('Date') }}</label><input class="select" type="date" id="f_billed_on" name="billed_on" value="{{ old('billed_on', today()->toDateString()) }}" max="{{ today()->toDateString() }}" required></div>
            </div>
            <div class="tbl-wrap"><table class="fmt-table no-stack">
                <thead><tr>
                    <th style="width:54px">{{ __('Bill no.') }}</th>
                    <th style="min-width:170px">{{ $printing ? __('From which press') : __('Outer office') }}</th>
                    @if ($printing)
                        <th style="min-width:170px">{{ __('Book') }}</th>
                        <th style="width:100px">{{ __('Forma no.') }}</th>
                        <th style="width:130px">{{ __('Colour') }}</th>
                        <th class="r" style="width:100px">{{ __('Rate') }}</th>
                        <th class="r" style="width:100px">{{ __('Rims') }}</th>
                    @else
                        <th style="min-width:200px">{{ __('Book and format') }}</th>
                        <th class="r" style="width:84px">{{ __('Formas') }}</th>
                        <th class="r" style="width:100px">{{ __('Rate') }}</th>
                        <th class="r" style="width:110px">{{ __('Books (thousand)') }}</th>
                        <th style="width:150px">{{ __('Pinning') }}</th>
                        <th style="width:150px">{{ __('Sent to board') }}</th>
                    @endif
                    <th class="r" style="width:130px">{{ __('Bill') }}</th>
                    <th style="width:40px"></th>
                </tr></thead>
                <tbody id="billRows">
                @foreach ($rows as $i => $row)
                    <tr>
                        <td class="num" data-no>{{ $nextNo + $loop->index }}</td>
                        <td><input type="text" name="rows[{{ $i }}][press_name]" value="{{ $row['press_name'] ?? '' }}" list="pressList" maxlength="150" autocomplete="off" aria-label="{{ $printing ? __('From which press') : __('Outer office') }}" data-press></td>
                        @if ($printing)
                            <td><input type="text" name="rows[{{ $i }}][book_name]" value="{{ $row['book_name'] ?? '' }}" list="bookList" maxlength="150" autocomplete="off" aria-label="{{ __('Book') }}"></td>
                            <td><input type="text" name="rows[{{ $i }}][form_numbers]" value="{{ $row['form_numbers'] ?? '' }}" list="formList" maxlength="80" autocomplete="off" aria-label="{{ __('Forma no.') }}"></td>
                            <td><input type="text" name="rows[{{ $i }}][colour]" value="{{ $row['colour'] ?? '' }}" list="colourList" maxlength="40" autocomplete="off" aria-label="{{ __('Colour') }}" data-colour></td>
                            <td><input type="number" step="0.01" min="0" name="rows[{{ $i }}][rate]" value="{{ $row['rate'] ?? '' }}" aria-label="{{ __('Rate') }}" style="text-align:end" data-rate></td>
                            <td><input type="number" step="0.01" min="0" name="rows[{{ $i }}][rims]" value="{{ $row['rims'] ?? '' }}" aria-label="{{ __('Rims') }}" style="text-align:end" data-qty></td>
                        @else
                            <td><input type="text" name="rows[{{ $i }}][book_name]" value="{{ $row['book_name'] ?? '' }}" list="bookList" maxlength="150" autocomplete="off" aria-label="{{ __('Book and format') }}" data-book></td>
                            <td><input type="number" step="0.001" min="0" name="rows[{{ $i }}][forms]" value="{{ $row['forms'] ?? '' }}" aria-label="{{ __('Formas') }}" style="text-align:end" data-forms></td>
                            <td><input type="number" step="0.01" min="0" name="rows[{{ $i }}][rate]" value="{{ $row['rate'] ?? '' }}" aria-label="{{ __('Rate') }}" style="text-align:end" data-rate></td>
                            <td><input type="number" step="0.001" min="0" name="rows[{{ $i }}][books]" value="{{ $row['books'] ?? '' }}" aria-label="{{ __('Books (thousand)') }}" style="text-align:end" data-qty></td>
                            <td style="white-space:nowrap">
                                <label style="display:inline-flex;gap:6px;align-items:center;cursor:pointer"><input type="checkbox" name="rows[{{ $i }}][pinning]" value="1" @checked(! empty($row['pinning'])) data-pin> {{ __('Pinning') }}</label>
                                <input type="number" step="0.01" min="0" name="rows[{{ $i }}][pinning_rate]" value="{{ $row['pinning_rate'] ?? '' }}" placeholder="{{ __('Rate / 1000') }}" aria-label="{{ __('Pinning rate per 1,000 books') }}" style="width:96px;text-align:end" data-pin-rate @if (empty($row['pinning'])) hidden @endif>
                            </td>
                            <td style="white-space:nowrap">
                                <label style="display:inline-flex;gap:6px;align-items:center;cursor:pointer"><input type="checkbox" name="rows[{{ $i }}][to_board]" value="1" @checked(! empty($row['to_board'])) data-board> {{ __('Board') }}</label>
                                <input type="number" step="1" min="1" name="rows[{{ $i }}][board_books]" value="{{ $row['board_books'] ?? '' }}" placeholder="{{ __('Books') }}" aria-label="{{ __('Books sent to the board office') }}" style="width:96px;text-align:end" data-board-books @if (empty($row['to_board'])) hidden @endif>
                            </td>
                        @endif
                        <td class="r num"><b data-line>Rs 0</b><div class="meta" data-each></div></td>
                        <td><button type="button" class="icon-btn danger" data-remove aria-label="{{ __('Remove') }}"><x-icon name="x" /></button></td>
                    </tr>
                @endforeach
                </tbody>
                <tfoot><tr><td colspan="{{ $printing ? 7 : 8 }}" style="font-weight:700">{{ __('Total') }}</td><td class="r num"><b id="billTotal">Rs 0</b></td><td></td></tr></tfoot>
            </table></div>
            <datalist id="pressList">@foreach ($presses as $p)<option value="{{ $p }}">@endforeach</datalist>
            <datalist id="bookList">@foreach ($books as $b => $forms)<option value="{{ $b }}">@if ($forms){{ __(':n formas', ['n' => $n($forms)]) }}@endif</option>@endforeach</datalist>
            @if ($printing)
                <datalist id="formList">@foreach ($formNumbers as $f)<option value="{{ $f }}">@endforeach</datalist>
                <datalist id="colourList">@foreach ($colours as $c)<option value="{{ $c }}">@endforeach</datalist>
            @endif
            @foreach ($errors->get('rows.*') as $messages)<div class="err" style="padding:0 18px">{{ $messages[0] }}</div>@endforeach
            <div class="form-actions">
                <button class="btn" type="submit" name="pay_now" value="0"><x-icon name="check" />{{ __('Save bills') }}</button>
                <button class="btn primary" type="submit" name="pay_now" value="1" onclick="return confirm(@js(__('Save these bills and pay them now off the manager\'s cash?')))"><x-icon name="wallet" />{{ __('Save & pay now') }}</button>
            </div>
        </form>
    @endcan

    <div class="card">
        <div class="card-h"><div><h3>{{ __('Bills') }}</h3><div class="sub">{{ __('Click a name to open its page with all its bills, payments and advances.') }}</div></div></div>
        <div class="tbl-wrap"><table>
            <thead><tr>
                <th>{{ __('Bill no.') }}</th><th>{{ __('Date') }}</th><th>{{ $printing ? __('Press') : __('Outer office') }}</th><th>{{ __('Book') }}</th>
                @if ($printing)<th>{{ __('Colour') }}</th><th class="r">{{ __('Rate per rim') }}</th><th class="r">{{ __('Rims') }}</th>
                @else<th class="r">{{ __('Formas') }}</th><th class="r">{{ __('Rate') }}</th><th class="r">{{ __('Books (thousand)') }}</th>@endif
                <th class="r">{{ __('Bill') }}</th><th>{{ __('Paid') }}</th><th></th>
            </tr></thead>
            <tbody>
            @forelse ($bills as $b)
                @php $got = $paid[$b->id] ?? 0; @endphp
                <tr>
                    <td class="num"><b>{{ $b->bill_no }}</b></td>
                    <td><bdi dir="ltr">{{ $b->billed_on->format('j M Y') }}</bdi></td>
                    <td><a href="{{ route('paper-presses.show', ['press' => $b->press_name]) }}"><b>{{ $b->press_name }}</b></a></td>
                    <td>{{ $b->book_name }}@if ($b->form_numbers)<div class="meta">{{ __('Forma no.') }} {{ $b->form_numbers }}</div>@endif</td>
                    @if ($printing)
                        <td>{{ $b->colour ?: '—' }}<div class="meta">{{ trans_choice(':count colour|:count colours', $b->colours) }}</div></td>
                        <td class="r num">Rs {{ $n($b->ratePerRim()) }}<div class="meta">{{ $n($b->rate) }} × {{ $b->colours }}</div></td>
                        <td class="r num">{{ $n($b->rims) }}</td>
                    @else
                        <td class="r num">{{ $n($b->forms) }}</td>
                        <td class="r num">{{ $n($b->rate) }}@if ($b->pinning_rate !== null)<div class="meta">{{ __('Pinning :r', ['r' => $n($b->pinning_rate)]) }}</div>@endif</td>
                        <td class="r num">{{ $n($b->books) }}</td>
                    @endif
                    <td class="r num"><b>Rs {{ number_format($b->amount) }}</b></td>
                    <td>@if ($got >= $b->amount)<x-badge tone="good">{{ __('Paid') }}</x-badge>@elseif ($got > 0)<x-badge tone="warn">{{ __('Rs :n paid', ['n' => number_format($got)]) }}</x-badge>@else<x-badge tone="bad">{{ __('Unpaid') }}</x-badge>@endif</td>
                    <td class="r">@can('orders.manage')<x-delete-button :action="route('records.destroy', ['outside-bill', $b->id])" :confirm="__('Delete bill :no?', ['no' => $b->bill_no])" :label="''" small aria-label="{{ __('Delete') }}" />@endcan</td>
                </tr>
            @empty
                <tr><td colspan="10"><div class="empty"><b>{{ __('No bills yet') }}</b></div></td></tr>
            @endforelse
            </tbody>
        </table></div>
    </div>

    @unless ($printing)
        {{-- What each outer office made, sent on to the board office, and still has; more is entered on its page. --}}
        <div class="card" id="board">
            <div class="card-h"><div><h3>{{ __('Books sent to the board office') }}</h3><div class="sub">{{ __(':sent sent · :left still with the outer offices. Open an office to enter more sent to the board.', ['sent' => number_format($board->sum('sent')), 'left' => number_format($board->sum('left'))]) }}</div></div></div>
            <div class="tbl-wrap"><table>
                <thead><tr><th>{{ __('Outer office') }}</th><th>{{ __('Book') }}</th><th class="r">{{ __('Books made') }}</th><th class="r">{{ __('Sent to board') }}</th><th class="r">{{ __('Still with them') }}</th><th>{{ __('Last sent') }}</th></tr></thead>
                <tbody>
                @forelse ($board as $office)
                    @foreach ($office['books'] as $row)
                        <tr>
                            <td>@if ($loop->first)<a href="{{ route('paper-presses.show', ['press' => $office['office']]) }}#board"><b>{{ $office['office'] }}</b></a>@endif</td>
                            <td>{{ $row['book'] }}</td>
                            <td class="r num">{{ number_format($row['made']) }}</td>
                            <td class="r num"><b>{{ number_format($row['sent']) }}</b></td>
                            <td class="r num" @style(['color:var(--bad)' => $row['left'] < 0])>{{ number_format($row['left']) }}</td>
                            <td>@if ($row['last'])<bdi dir="ltr">{{ $row['last']->format('j M Y') }}</bdi>@else — @endif</td>
                        </tr>
                    @endforeach
                @empty
                    <tr><td colspan="6"><div class="empty"><b>{{ __('No books sent to the board yet') }}</b></div></td></tr>
                @endforelse
                </tbody>
            </table></div>
        </div>
    @endunless

    @push('scripts')
        <script>
            (() => {
                const rows = document.getElementById('billRows');
                if (!rows) { return; }
                const printing = @js($printing), nextNo = @js($nextNo), total = document.getElementById('billTotal');
                const key = s => (s || '').trim().replace(/\s+/g, ' ').toLowerCase();
                const unbilled = Object.fromEntries(Object.entries(@js($unbilledRims)).map(([k, v]) => [key(k), v]));
                const forms = Object.fromEntries(Object.entries(@js($books)).filter(([, v]) => v).map(([k, v]) => [key(k), v]));
                const fmt = n => 'Rs ' + Math.round(n).toLocaleString('en-PK');
                const num = (tr, sel) => +(tr.querySelector(sel)?.value || 0);
                // How many colours the typed colour means: a number in it, or the word; otherwise 1.
                const colours = text => {
                    const t = key(text), d = t.match(/\d+/);
                    if (d) { return Math.max(1, Math.min(12, +d[0])); }
                    const words = { single: 1, one: 1, two: 2, double: 2, three: 3, four: 4, five: 5, six: 6 };
                    for (const [w, c] of Object.entries(words)) { if (t.includes(w)) { return c; } }
                    return 1;
                };
                const line = tr => {
                    if (printing) {
                        const perRim = num(tr, '[data-rate]') * colours(tr.querySelector('[data-colour]').value);
                        return [perRim * num(tr, '[data-qty]'), perRim ? 'Rs ' + perRim.toLocaleString('en-PK') + ' ' + @js(__('per rim')) : ''];
                    }
                    const pin = tr.querySelector('[data-pin]').checked ? num(tr, '[data-pin-rate]') : 0;
                    const per1000 = num(tr, '[data-forms]') * num(tr, '[data-rate]');
                    return [(per1000 + pin) * num(tr, '[data-qty]'), per1000 ? 'Rs ' + per1000.toLocaleString('en-PK') + ' ' + @js(__('per 1,000 books')) : ''];
                };
                const filled = tr => [...tr.querySelectorAll('input')].some(el => el.type === 'checkbox' ? el.checked : el.value.trim() !== '');
                const refresh = () => {
                    let t = 0;
                    [...rows.children].forEach((tr, i) => {
                        tr.querySelector('[data-no]').textContent = nextNo + i;
                        const [amount, each] = line(tr);
                        tr.querySelector('[data-line]').textContent = fmt(amount);
                        tr.querySelector('[data-each]').textContent = each;
                        t += Math.round(amount);
                    });
                    total.textContent = fmt(t);
                };
                let next = rows.children.length;
                // Once the last row has anything in it, a fresh row opens below with the same press or office.
                const ensureBlankRow = () => {
                    const last = rows.lastElementChild;
                    if (!last || !filled(last)) { return; }
                    const tr = last.cloneNode(true);
                    tr.querySelectorAll('input').forEach(el => {
                        el.name = el.name.replace(/rows\[\d+]/, `rows[${next}]`);
                        if (el.type === 'checkbox') { el.checked = false; } else { el.value = ''; }
                    });
                    tr.querySelectorAll('[data-pin-rate], [data-board-books]').forEach(el => el.setAttribute('hidden', ''));
                    next++;
                    rows.appendChild(tr);
                };
                const onEdit = e => {
                    const tr = e.target.closest('tr');
                    // The rims a press sent back and are not billed yet; they can be typed over.
                    if (printing && e.target.matches('[data-press]')) {
                        const rims = tr.querySelector('[data-qty]'), left = unbilled[key(e.target.value)];
                        if (rims.value === '' && left) { rims.value = left; }
                    }
                    if (!printing && e.target.matches('[data-book]')) {
                        const f = tr.querySelector('[data-forms]'), known = forms[key(e.target.value)];
                        if (f.value === '' && known) { f.value = known; }
                    }
                    if (e.target.matches('[data-pin], [data-board]')) {
                        const rate = tr.querySelector(e.target.matches('[data-pin]') ? '[data-pin-rate]' : '[data-board-books]');
                        rate.hidden = !e.target.checked;
                        rate.required = e.target.checked;
                        if (e.target.checked) { rate.focus(); }
                    }
                    if (e.type === 'change' || e.target.type !== 'checkbox') { ensureBlankRow(); }
                    refresh();
                };
                rows.addEventListener('input', onEdit);
                rows.addEventListener('change', onEdit);
                rows.addEventListener('click', e => {
                    const btn = e.target.closest('[data-remove]');
                    if (!btn) { return; }
                    const tr = btn.closest('tr');
                    if (rows.children.length > 1) { tr.remove(); } else { tr.querySelectorAll('input').forEach(el => { if (el.type === 'checkbox') { el.checked = false; } else { el.value = ''; } }); }
                    ensureBlankRow();
                    refresh();
                });
                // Empty rows are not sent, so they do not trip the checks.
                document.getElementById('billForm').addEventListener('submit', () => {
                    [...rows.children].forEach(tr => { if (!filled(tr)) { tr.querySelectorAll('input').forEach(el => el.disabled = true); } });
                });
                refresh();
            })();
        </script>
    @endpush
</x-layouts.app>
