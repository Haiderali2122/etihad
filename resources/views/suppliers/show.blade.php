@php use App\Models\InventoryItem; @endphp
<x-layouts.app :title="$supplier->name">
    <x-page-head :back="route('suppliers.index')" :title="$supplier->name" :subtitle="collect([$supplier->phone, $supplier->address])->filter()->join(' · ') ?: __('Supplier')">
        @can('purchases.create')
            <x-slot:actions><a class="btn primary" href="{{ route('purchases.create', ['supplier' => $supplier->id]) }}"><x-icon name="download" />{{ __('Add purchase') }}</a></x-slot:actions>
        @endcan
    </x-page-head>
    @if ($errors->any())<div class="flash err" role="alert"><x-icon name="alert" />{{ $errors->first() }}</div>@endif

    <div class="grid g4">
        <x-kpi icon="file" :label="__('Bills')" :foot="trans_choice(':count bill|:count bills', $receipts->where('rejected', false)->count())">Rs {{ number_format($billed) }}</x-kpi>
        <x-kpi icon="check" tone="good" :label="__('Paid')" :foot="__('Payments Rs :p · advances Rs :a', ['p' => number_format($paymentsGiven), 'a' => number_format($advancesGiven)])">Rs {{ number_format($paid) }}</x-kpi>
        <x-kpi icon="wallet" tone="warn" :label="__('Advance with him')" :foot="__('Used up by the next bills')">Rs {{ number_format($advance) }}</x-kpi>
        <x-kpi icon="alert" :tone="$owed > 0 ? 'bad' : 'good'" :label="__('Still to pay')" :foot="__('All bills less everything paid')">Rs {{ number_format($owed) }}</x-kpi>
    </div>

    @can('purchases.create')
        <div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(320px,1fr))">
            {{-- Toward the bills: clears the oldest unpaid bills first. --}}
            <form method="POST" action="{{ route('suppliers.pay', $supplier) }}" class="card">
                @csrf
                <div class="card-h"><div><h3>{{ __('Pay') }}</h3><div class="sub">{{ __("Clears the oldest unpaid bills first. Comes off the manager's cash.") }}</div></div></div>
                @if ($owed > 0)
                    <div class="card-b"><div class="form">
                        <x-field name="amount" type="number" min="1" step="1" :max="$owed" :label="__('Amount (Rs)')" :value="$owed" required />
                        <x-field name="paid_on" type="date" :label="__('Date')" :value="today()->toDateString()" :max="today()->toDateString()" required />
                        <x-field name="note" :label="__('Note')" full />
                    </div></div>
                    <div class="form-actions"><button class="btn good" type="submit"><x-icon name="check" />{{ __('Save payment') }}</button></div>
                @else
                    <div class="card-b"><div class="empty"><b>{{ __('Nothing owed') }}</b>{{ __('Every bill is paid.') }}</div></div>
                @endif
            </form>
            {{-- Money given ahead: the next bills use it up. --}}
            <form method="POST" action="{{ route('suppliers.advance', $supplier) }}" class="card">
                @csrf
                <div class="card-h"><div><h3>{{ __('Give advance') }}</h3><div class="sub">{{ __("Kept with the supplier and used up by the next bills. Comes off the manager's cash.") }}</div></div></div>
                <div class="card-b"><div class="form">
                    <x-field name="amount" type="number" min="1" step="1" :label="__('Amount (Rs)')" required />
                    <x-field name="paid_on" type="date" :label="__('Date')" :value="today()->toDateString()" :max="today()->toDateString()" required />
                    <x-field name="note" :label="__('Note')" full />
                </div></div>
                <div class="form-actions"><button class="btn" type="submit"><x-icon name="wallet" />{{ __('Give advance') }}</button></div>
            </form>
        </div>
    @endcan

    <div class="card">
        <div class="card-h"><div><h3>{{ __('Bills') }}</h3><div class="sub">{{ __('Everything bought from :name, newest first. Each bill went into stock when it was bought.', ['name' => $supplier->name]) }}</div></div></div>
        <div class="tbl-wrap"><table>
            <thead><tr><th>{{ __('Date') }}</th><th>{{ __('Items') }}</th><th class="r">{{ __('Total') }}</th><th class="r">{{ __('Paid') }}</th><th class="r">{{ __('Left') }}</th><th></th></tr></thead>
            <tbody>
            @forelse ($receipts as $r)
                <tr @if ($r['rejected']) style="opacity:.55" @endif>
                    <td style="white-space:nowrap">{{ $r['date']->format('j M Y') }}<div class="meta">{{ $r['key'] }}@if ($r['bill_no']) · {{ __('Bill :no', ['no' => $r['bill_no']]) }}@endif</div></td>
                    <td>@foreach ($r['lines'] as $line)<div><a href="{{ route('records.show', ['purchase', $line->id]) }}" style="color:inherit">{{ $line->item?->localName() }}</a> <span class="meta">{{ InventoryItem::qty($line->quantity) }} {{ $line->item?->unit }} × {{ number_format((float) $line->rate, 2) }} = Rs {{ number_format($line->amount) }}</span></div>@endforeach</td>
                    <td class="r num"><b>Rs {{ number_format($r['total']) }}</b></td>
                    <td class="r num">Rs {{ number_format($r['paid']) }}</td>
                    <td class="r num">@if ($r['rejected'])<span class="muted">{{ __('Sent back') }}</span>@elseif ($r['total'] - $r['paid'] > 0)<b style="color:var(--bad)">Rs {{ number_format($r['total'] - $r['paid']) }}</b>@else<x-badge tone="good">{{ __('Paid') }}</x-badge>@endif</td>
                    <td class="r" style="white-space:nowrap">@include('partials.attachment', ['path' => $r['attachment']])<a class="btn sm" href="{{ route('materials.receipt', $r['lines']->first()) }}"><x-icon name="printer" />{{ __('Receipt') }}</a></td>
                </tr>
            @empty
                <tr><td colspan="6"><div class="empty"><b>{{ __('No bills yet') }}</b></div></td></tr>
            @endforelse
            </tbody>
        </table></div>
    </div>

    <div class="card">
        <div class="card-h"><div><h3>{{ __('Money given') }}</h3><div class="sub">{{ __('Payments and advances, each in Cash-out off the manager\'s cash.') }}</div></div></div>
        <div class="tbl-wrap"><table>
            <thead><tr><th>{{ __('Date') }}</th><th>{{ __('What') }}</th><th class="r">{{ __('Amount') }}</th><th class="r">{{ __('Used on bills') }}</th><th class="r">{{ __('Kept as advance') }}</th><th></th></tr></thead>
            <tbody>
            @foreach ($given as $g)
                <tr data-href="{{ route('records.show', ['supplier-payment', $g->id]) }}">
                    <td>{{ $g->paid_on->format('j M Y') }}</td>
                    <td>{{ $g->isAdvance() ? __('Advance') : __('Payment') }}@if ($g->note)<div class="meta">{{ $g->note }}</div>@endif</td>
                    <td class="r num"><b>Rs {{ number_format($g->amount) }}</b></td>
                    <td class="r num">Rs {{ number_format((int) $g->bill_payments_sum_amount) }}</td>
                    <td class="r num">@if ($g->amount - (int) $g->bill_payments_sum_amount > 0)<span style="color:var(--warn)">Rs {{ number_format($g->amount - (int) $g->bill_payments_sum_amount) }}</span>@else<span class="muted">—</span>@endif</td>
                    <td class="r">@can('purchases.create')<x-delete-button :action="route('records.destroy', ['supplier-payment', $g->id])" :confirm="__('Delete this Rs :n? The bills it paid become unpaid again and it leaves Cash-out.', ['n' => number_format($g->amount)])" :label="''" small aria-label="{{ __('Delete') }}" />@endcan</td>
                </tr>
            @endforeach
            @foreach ($direct as $d)
                {{-- Paid on one bill directly, before supplier pages. --}}
                <tr>
                    <td>{{ $d->paid_on->format('j M Y') }}</td>
                    <td>{{ __('Paid on a bill') }}@if ($d->note)<div class="meta">{{ $d->note }}</div>@endif</td>
                    <td class="r num"><b>Rs {{ number_format($d->amount) }}</b></td>
                    <td class="r num">Rs {{ number_format($d->amount) }}</td>
                    <td class="r num"><span class="muted">—</span></td>
                    <td class="r">@can('purchases.create')<x-delete-button :action="route('bill-payments.destroy', $d)" :confirm="__('Delete this payment of Rs :n? It is taken out of Cash-out too.', ['n' => number_format($d->amount)])" :label="''" small aria-label="{{ __('Delete') }}" />@endcan</td>
                </tr>
            @endforeach
            @if ($given->isEmpty() && $direct->isEmpty())
                <tr><td colspan="6"><div class="empty"><b>{{ __('Nothing given yet') }}</b></div></td></tr>
            @endif
            </tbody>
        </table></div>
    </div>
</x-layouts.app>
