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
            {{-- The truck's rent and the labour for its rims; each ticked one becomes a bill in Younus ka khata. --}}
            @php
                $rentLine = $receipt?->rentLine();
                $labourLine = $receipt?->labourLine();
            @endphp
            <div>
                <x-field name="truck_rent" type="number" min="0" step="1" :label="__('Rent (truck), Rs')" :value="$receipt?->truck_rent" />
                <label style="display:flex;gap:8px;align-items:center;cursor:pointer;margin-top:6px"><input type="hidden" name="rent_to_khata" value="0"><input type="checkbox" name="rent_to_khata" value="1" @checked(old('rent_to_khata', $rentLine !== null)) @disabled($rentLine?->isPaid())> {{ __('Add to Younus ka khata') }}@if ($rentLine?->isPaid()) <span class="muted">({{ __('paid') }})</span>@endif</label>
            </div>
            <div>
                <x-field name="labour_rate" type="number" min="0" step="0.01" :label="__('Labour per rim (Rs)')" :value="$editing ? $receipt->labour_rate : $lastLabourRate" />
                <div class="muted" style="margin-top:4px">{{ __('Labour') }}: <b id="labourTotal">Rs 0</b></div>
                <label style="display:flex;gap:8px;align-items:center;cursor:pointer;margin-top:6px"><input type="hidden" name="labour_to_khata" value="0"><input type="checkbox" name="labour_to_khata" value="1" @checked(old('labour_to_khata', $labourLine !== null)) @disabled($labourLine?->isPaid())> {{ __('Add to Younus ka khata') }}@if ($labourLine?->isPaid()) <span class="muted">({{ __('paid') }})</span>@endif</label>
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
            const rims = document.getElementById('f_quantity'), rate = document.getElementById('f_labour_rate'), out = document.getElementById('labourTotal');
            const calc = () => { out.textContent = 'Rs ' + Math.round((+rims.value || 0) * (+rate.value || 0)).toLocaleString('en-PK'); };
            [rims, rate].forEach(el => el?.addEventListener('input', calc)); calc();
        })();
    </script>
</x-layouts.app>
