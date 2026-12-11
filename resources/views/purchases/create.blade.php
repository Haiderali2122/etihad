@php
    $rows = array_values(array_filter((array) old('items', []), fn ($r) => is_array($r) && collect(['item', 'quantity', 'rate'])->contains(fn ($f) => filled($r[$f] ?? null))));
    if ($rows === [] && $startItem) {
        $rows[] = ['item' => $startItem, 'quantity' => '', 'rate' => $lastRates[$startItem] ?? ''];
    }
    // Always one empty row at the end; filling it adds the next one.
    $rows[] = ['item' => '', 'quantity' => '', 'rate' => ''];
    $back = route('inventory.index', ['tab' => 'purchases']);
@endphp
<x-layouts.app :title="__('Add purchase')">
    <x-page-head :back="$back" :title="__('Add purchase')" :subtitle="__('One supplier\'s bill: a row per item with its quantity and rate; the total is worked out and a new row appears as you fill one. Stock items go into stock straight away.')" />
    @if ($errors->any())<div class="flash err" role="alert"><x-icon name="alert" />{{ $errors->first() }}</div>@endif

    <form method="POST" action="{{ route('purchases.store-bill') }}" enctype="multipart/form-data" class="card form-card">
        @csrf
        <div class="card-b"><div class="form">
            <x-field name="purchased_on" type="date" :label="__('Date')" :value="today()->toDateString()" :max="today()->toDateString()" required />
            <x-supplier-picker :parties="$parties" :selected="$supplierId" />
            <x-field name="bill_no" :label="__('Bill no.')" />

            <div @class(['field', 'full', 'has-err' => $errors->has('items') || $errors->has('items.*')])>
                <div class="tbl-wrap"><table class="fmt-table no-stack">
                    <thead><tr>
                        <th style="width:44px">#</th>
                        <th style="min-width:200px">{{ __('Item') }}</th>
                        <th class="r" style="width:120px">{{ __('Quantity') }}</th>
                        <th class="r" style="width:140px">{{ __('Rate (Rs)') }}</th>
                        <th class="r" style="width:140px">{{ __('Total') }}</th>
                        <th style="width:44px"></th>
                    </tr></thead>
                    <tbody id="itemRows">
                    @foreach ($rows as $i => $row)
                        <tr>
                            <td class="num" data-no>{{ $loop->iteration }}</td>
                            <td><input type="text" name="items[{{ $i }}][item]" value="{{ $row['item'] ?? '' }}" list="itemList" maxlength="120" autocomplete="off" aria-label="{{ __('Item') }}" data-item></td>
                            <td><input type="number" step="0.01" min="0" name="items[{{ $i }}][quantity]" value="{{ $row['quantity'] ?? '' }}" aria-label="{{ __('Quantity') }}" style="text-align:end" data-qty></td>
                            <td><input type="number" step="0.01" min="0" name="items[{{ $i }}][rate]" value="{{ $row['rate'] ?? '' }}" aria-label="{{ __('Rate (Rs)') }}" style="text-align:end" data-rate></td>
                            <td class="r num" data-line>Rs 0</td>
                            <td><button type="button" class="icon-btn danger" data-remove aria-label="{{ __('Remove item') }}"><x-icon name="x" /></button></td>
                        </tr>
                    @endforeach
                    </tbody>
                    <tfoot><tr><td colspan="4" style="font-weight:700">{{ __('Total bill') }}</td><td class="r num"><b id="itemsTotal">Rs 0</b></td><td></td></tr></tfoot>
                </table></div>
                {{-- Type a new item or pick one; a new name becomes a new stock item with a tab of its own. --}}
                <datalist id="itemList">@foreach ($labels as $text => $item)<option value="{{ $text }}">{{ $item->category?->localName() }} · {{ $item->unit }}</option>@endforeach</datalist>
                @error('items')<span class="err">{{ $message }}</span>@enderror
                @foreach ($errors->get('items.*') as $messages)<span class="err">{{ $messages[0] }}</span>@endforeach
            </div>

            <x-field name="paid_now" type="number" min="0" step="1" :label="__('Paid now (Rs)')" :hint="__('Leave empty if nothing is paid yet; pay later from the supplier\'s page. Comes off the manager\'s cash.')" />
            <x-field name="attachment" type="file" :label="__('Bill photo / PDF')" />
            <x-field name="note" :label="__('Note')" full />
        </div></div>
        <div class="form-actions"><a class="btn" href="{{ $back }}">{{ __('Cancel') }}</a><button class="btn primary" type="submit"><x-icon name="check" />{{ __('Save purchase') }}</button></div>
    </form>
    @push('scripts')
        <script>
            (() => {
                const rows = document.getElementById('itemRows'), total = document.getElementById('itemsTotal');
                const rates = @js($lastRates);
                const fmt = n => 'Rs ' + Math.round(n).toLocaleString('en-PK');
                const lineTotal = tr => (+tr.querySelector('[data-qty]').value || 0) * (+tr.querySelector('[data-rate]').value || 0);
                const filled = tr => [...tr.querySelectorAll('input')].some(el => el.value.trim() !== '');
                const refresh = () => {
                    let t = 0;
                    [...rows.children].forEach((tr, i) => {
                        tr.querySelector('[data-no]').textContent = i + 1;
                        const a = lineTotal(tr);
                        tr.querySelector('[data-line]').textContent = fmt(a);
                        t += Math.round(a);
                    });
                    total.textContent = fmt(t);
                };
                let next = rows.children.length;
                // Once the last row has anything in it, a fresh empty row is added below it.
                const ensureBlankRow = () => {
                    const last = rows.lastElementChild;
                    if (!last || !filled(last)) { return; }
                    const tr = last.cloneNode(true);
                    tr.querySelectorAll('input').forEach(el => {
                        el.name = el.name.replace(/items\[\d+]/, `items[${next}]`);
                        el.value = '';
                    });
                    next++;
                    rows.appendChild(tr);
                };
                // Picking an item fills in the rate paid last time, when the rate is still empty.
                const fillRate = item => {
                    const rate = item.closest('tr').querySelector('[data-rate]');
                    if (rates[item.value.trim()] !== undefined && rate.value === '') { rate.value = rates[item.value.trim()]; }
                };
                const onEdit = e => {
                    const item = e.target.closest('[data-item]');
                    if (item) { fillRate(item); }
                    ensureBlankRow();
                    refresh();
                };
                rows.addEventListener('input', onEdit);
                rows.addEventListener('change', onEdit);
                rows.addEventListener('click', e => {
                    const btn = e.target.closest('[data-remove]');
                    if (!btn) { return; }
                    const tr = btn.closest('tr');
                    if (rows.children.length > 1) { tr.remove(); } else { tr.querySelectorAll('input').forEach(el => { el.value = ''; }); }
                    ensureBlankRow();
                    refresh();
                });
                // Empty rows are not sent, so they do not trip the checks.
                rows.closest('form').addEventListener('submit', () => {
                    [...rows.children].forEach(tr => { if (!filled(tr)) { tr.querySelectorAll('input').forEach(el => el.disabled = true); } });
                });
                refresh();
            })();
        </script>
    @endpush
</x-layouts.app>
