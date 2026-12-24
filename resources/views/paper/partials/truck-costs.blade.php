{{--
    A truck's rent and the labour for its rims, both optional, paid one way: by the manager off his cash, or as
    bills in Younus ka khata. Used on Receive truck and Issue paper.
    $model: the slip or issue being edited (or null), $labourRate: the rate to start with, $quantityId: the rims box.
--}}
@php
    $paidInKhata = $model?->truckCostsPaidInKhata() ?? false;
    $paidBy = old('costs_paid_by', $model?->costs_paid_by);
@endphp
<x-field name="truck_rent" type="number" min="0" step="1" :label="__('Rent (truck), Rs')" :value="$model?->truck_rent" />
<div>
    <x-field name="labour_rate" type="number" min="0" step="0.01" :label="__('Labour per rim (Rs)')" :value="$labourRate" />
    <div class="muted" style="margin-top:4px">{{ __('Labour') }}: <b id="labourTotal">Rs 0</b></div>
</div>
<div class="field full">
    <label>{{ __('Truck bill (rent + labour)') }}: <b id="truckTotal" class="num">Rs 0</b></label>
    <input type="hidden" name="costs_paid_by" value="">
    <div style="display:flex;flex-wrap:wrap;gap:18px;margin-top:4px">
        <label style="display:inline-flex;gap:8px;align-items:center;cursor:pointer"><input type="checkbox" name="costs_paid_by" value="{{ \App\Models\PaperReceipt::PaidByManager }}" @checked($paidBy === \App\Models\PaperReceipt::PaidByManager) @disabled($paidInKhata) data-paid-by> {{ __('Paid by manager') }}</label>
        <label style="display:inline-flex;gap:8px;align-items:center;cursor:pointer"><input type="checkbox" name="costs_paid_by" value="{{ \App\Models\PaperReceipt::PaidByKhata }}" @checked($paidBy === \App\Models\PaperReceipt::PaidByKhata) @disabled($paidInKhata) data-paid-by> {{ __('Add to Younus ka khata') }}</label>
    </div>
    @if ($paidInKhata)<input type="hidden" name="costs_paid_by" value="{{ \App\Models\PaperReceipt::PaidByKhata }}"><span class="hint">{{ __('Already paid in Younus ka khata, so it stays there.') }}</span>@endif
    <span class="hint">{{ __('Paid by manager: the bill comes off the manager\'s cash. Younus ka khata: it is added there to pay later.') }}</span>
</div>
<script>
    (() => {
        const rims = document.getElementById(@js($quantityId)), rate = document.getElementById('f_labour_rate'), rent = document.getElementById('f_truck_rent');
        const out = document.getElementById('labourTotal'), total = document.getElementById('truckTotal'), rs = n => 'Rs ' + Math.round(n).toLocaleString('en-PK');
        const calc = () => {
            const labour = (+rims?.value || 0) * (+rate.value || 0);
            out.textContent = rs(labour);
            total.textContent = rs(Math.round(labour) + (+rent.value || 0));
        };
        [rims, rate, rent].forEach(el => { el?.addEventListener('input', calc); el?.addEventListener('change', calc); });
        document.addEventListener('DOMContentLoaded', calc);
        calc();
        // One way to pay both: ticking one unticks the other.
        const boxes = document.querySelectorAll('[data-paid-by]');
        boxes.forEach(box => box.addEventListener('change', () => { if (box.checked) { boxes.forEach(o => { if (o !== box) { o.checked = false; } }); } }));
    })();
</script>
