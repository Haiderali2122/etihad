@php
    $order = $line->workOrder;
    $intoGodown = $line->paper_receipt_id !== null;
@endphp
<x-layouts.app :title="__('Edit khata line')">
    <x-page-head :back="route('rim-loadings.index')" :title="__('Edit khata line')" :subtitle="$order ? $order->number.' · '.$order->bookName() : $line->workLabel()" />
    @if ($errors->any())<div class="flash err" role="alert"><x-icon name="alert" />{{ $errors->first() }}</div>@endif
    <form method="POST" action="{{ route('rim-loadings.update', $line) }}" class="card form-card">
        @csrf @method('PUT')
        <div class="card-b"><div class="form">
            {{-- Rims brought into the godown keep that work: their paper is already in stock. --}}
            <x-field name="work_type" :label="__('Work')" :value="$line->workLabel()" list="workTypes" maxlength="80" autocomplete="off" :readonly="$intoGodown" />
            <x-field name="work_order" :label="__('Work order (optional)')" :value="$order ? $order->number.' · '.$order->bookName() : null" list="orderList" maxlength="120" autocomplete="off" />
            <x-field name="details" :label="__('Details')" :value="$line->details" maxlength="1000" full />
            <x-field name="quantity" type="number" step="0.01" min="0.01" :label="__('Quantity')" :value="\App\Models\InventoryItem::qty($line->rims)" required />
            <x-field name="unit" :label="__('Unit')" :value="$line->unit ?: 'rims'" list="unitList" maxlength="20" autocomplete="off" :placeholder="__('Rims or books')" />
            <x-field name="rate" type="number" step="0.01" min="0" :label="__('Rate')" :value="\App\Models\InventoryItem::qty($line->rate_per_rim)" required />
            <div class="field"><label>{{ __('Amount') }}</label><div class="calc" style="padding:10px 14px"><div class="big num" id="amountOut" style="font-size:22px">Rs 0</div></div></div>
            <x-field name="loaded_on" type="date" :label="__('Date')" :value="$line->loaded_on->toDateString()" :max="today()->toDateString()" required />
            <x-field name="note" :label="__('Note')" :value="$line->note" />
        </div></div>
        <datalist id="workTypes">@foreach ($workTypes as $t)<option value="{{ $t }}">@endforeach</datalist>
        <datalist id="orderList">@foreach ($orders as $o)<option value="{{ $o }}">@endforeach</datalist>
        <datalist id="unitList">@foreach ($units as $u)<option value="{{ $u }}">@endforeach</datalist>
        <div class="form-actions"><a class="btn" href="{{ route('rim-loadings.index') }}">{{ __('Cancel') }}</a><button class="btn primary" type="submit"><x-icon name="check" />{{ __('Save') }}</button></div>
    </form>
    @push('scripts')
        <script>
            (() => {
                const q = document.getElementById('f_quantity'), r = document.getElementById('f_rate'), out = document.getElementById('amountOut');
                const calc = () => { out.textContent = 'Rs ' + Math.round((+q.value || 0) * (+r.value || 0)).toLocaleString('en-PK'); };
                [q, r].forEach(el => el.addEventListener('input', calc));
                calc();
            })();
        </script>
    @endpush
</x-layouts.app>
