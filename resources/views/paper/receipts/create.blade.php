@php
    $receipt ??= null;
    $editing = $receipt !== null;
@endphp
<x-layouts.app :title="$editing ? __('Edit slip :no', ['no' => $receipt->slip_no]) : __('Receive truck')">
    <x-page-head :back="$editing ? route('paper-receipts.show', $receipt) : route('paper.index')" :title="$editing ? __('Edit slip :no', ['no' => $receipt->slip_no]) : __('Receive truck')" :subtitle="$editing ? __('Changes made by the manager go back to the owner for approval.') : __('Enter the paper receipt slip as the truck is unloaded. The rims are added to the party\'s balance straight away.')">
        @can('godowns.manage')
            <x-slot:actions><a class="btn" href="{{ route('godowns.index') }}"><x-icon name="box" />{{ __('Manage godowns') }}</a></x-slot:actions>
        @endcan
    </x-page-head>

    <form method="POST" action="{{ $editing ? route('paper-receipts.update', $receipt) : route('paper-receipts.store') }}" enctype="multipart/form-data" class="card form-card">
        @csrf
        @if ($editing) @method('PUT') @endif
        <div class="card-b"><div class="form">
            <x-field name="slip_no" :label="__('Slip no.')" :value="$editing ? $receipt->slip_no : $nextSlip" required />
            <x-field name="received_at" type="datetime-local" :label="__('Date and time')" :value="$editing ? $receipt->received_at->format('Y-m-d\TH:i') : now()->format('Y-m-d\TH:i')" required />
            <x-field name="party_id" :label="__('Party')" :options="$parties->pluck('name', 'id')" :value="$receipt?->party_id" :placeholder="__('Choose party')" required />
            <x-field name="paper_type_id" :label="__('Paper type and size')" :options="$paperTypes->mapWithKeys(fn ($t) => [$t->id => $t->code.' — '.$t->label()])" :value="$receipt?->paper_type_id" :placeholder="__('Choose paper')" required />
            <x-field name="quantity" type="number" min="1" :label="__('Rims / packets')" :value="$receipt?->quantity" required :hint="__('A full load is usually 776 rims.')" />
            <x-field name="truck_no" :label="__('Truck no.')" :value="$receipt?->truck_no" placeholder="LRL-1819" />
            {{-- The truck's rent and the labour for its rims, paid one way for both: by the manager off his cash, or as bills in Younus ka khata. --}}
            @php
                $paidInKhata = $receipt?->rimLoadings()->whereNotNull('paid_on')->exists() ?? false;
                $paidBy = old('costs_paid_by', $receipt?->costs_paid_by);
            @endphp
            <x-field name="truck_rent" type="number" min="0" step="1" :label="__('Rent (truck), Rs')" :value="$receipt?->truck_rent" />
            <div>
                <x-field name="labour_rate" type="number" min="0" step="0.01" :label="__('Labour per rim (Rs)')" :value="$editing ? $receipt->labour_rate : $lastLabourRate" />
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
            <x-field-other name="godown_id" :label="__('Unloaded in')" :options="$godowns->mapWithKeys(fn ($g) => [$g->id => $g->localName()])" :value="$editing ? $receipt->godown_id : ($godowns->count() === 1 ? $godowns->first()->id : null)" :placeholder="__('Choose location')" required />
            <x-field name="received_by" :label="__('Received by')" :value="$editing ? $receipt->received_by : $receivedBy" required />
            <x-field name="note" :label="__('Note')" :value="$receipt?->note" full />
            <x-field name="attachment" type="file" :label="__('Photo of slip or bill')" :hint="$editing && $receipt->attachment ? __('Leave empty to keep the current photo.') : null" full />
        </div></div>
        <div class="form-actions">
            <a class="btn" href="{{ $editing ? route('paper-receipts.show', $receipt) : route('paper.index') }}">{{ __('Cancel') }}</a>
            <button class="btn primary" type="submit"><x-icon name="check" />{{ $editing ? __('Save changes') : __('Save slip') }}</button>
        </div>
    </form>
    <script>
        (() => {
            const rims = document.getElementById('f_quantity'), rate = document.getElementById('f_labour_rate'), rent = document.getElementById('f_truck_rent');
            const out = document.getElementById('labourTotal'), total = document.getElementById('truckTotal'), rs = n => 'Rs ' + Math.round(n).toLocaleString('en-PK');
            const calc = () => {
                const labour = (+rims.value || 0) * (+rate.value || 0);
                out.textContent = rs(labour);
                total.textContent = rs(Math.round(labour) + (+rent.value || 0));
            };
            [rims, rate, rent].forEach(el => el?.addEventListener('input', calc)); calc();
            // One way to pay both: ticking one unticks the other.
            const boxes = document.querySelectorAll('[data-paid-by]');
            boxes.forEach(box => box.addEventListener('change', () => { if (box.checked) { boxes.forEach(o => { if (o !== box) { o.checked = false; } }); } }));
        })();
    </script>
</x-layouts.app>
