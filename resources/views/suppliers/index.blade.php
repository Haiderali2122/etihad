@php use App\Models\InventoryItem; @endphp
<x-layouts.app :title="__('Suppliers')">
    <x-page-head :title="__('Inventory')" :subtitle="__('Everyone stock was bought from: what they billed, what they were paid and what is still owed. Open a supplier to pay them or give an advance.')">
        @can('purchases.create')
            <x-slot:actions><a class="btn primary" href="{{ route('purchases.create') }}"><x-icon name="download" />{{ __('Add purchase') }}</a></x-slot:actions>
        @endcan
    </x-page-head>
    @include('inventory._switch', ['on' => 'suppliers'])

    <div class="grid g4">
        <x-kpi icon="alert" :tone="$totals['owed'] > 0 ? 'bad' : 'good'" :label="__('Still to pay suppliers')">Rs {{ number_format($totals['owed']) }}</x-kpi>
        <x-kpi icon="wallet" tone="warn" :label="__('Advance with suppliers')">Rs {{ number_format($totals['advance']) }}</x-kpi>
        <x-kpi icon="file" :label="__('Billed')">Rs {{ number_format($totals['billed']) }}</x-kpi>
        <x-kpi icon="check" tone="good" :label="__('Paid')">Rs {{ number_format($totals['paid']) }}</x-kpi>
    </div>

    <div class="card">
        <div class="toolbar">
            <div><h3 style="margin:0">{{ __('Suppliers') }}</h3></div>
            <form class="filters" method="GET">
                <input class="select" type="search" name="q" value="{{ $search }}" placeholder="{{ __('Search supplier or phone') }}" aria-label="{{ __('Search') }}" style="min-width:220px">
            </form>
        </div>
        <div class="tbl-wrap"><table>
            <thead><tr><th>{{ __('Supplier') }}</th><th class="r">{{ __('Bills') }}</th><th class="r">{{ __('Billed') }}</th><th class="r">{{ __('Paid') }}</th><th class="r">{{ __('Advance with him') }}</th><th class="r">{{ __('Still to pay') }}</th><th>{{ __('Last bought') }}</th></tr></thead>
            <tbody>
            @forelse ($suppliers as $row)
                <tr class="row-link" data-href="{{ route('suppliers.show', $row['party']) }}">
                    <td><a class="main" href="{{ route('suppliers.show', $row['party']) }}" style="color:inherit;text-decoration:none"><b>{{ $row['party']->name }}</b></a>@if ($row['party']->phone)<div class="meta">{{ $row['party']->phone }}</div>@endif</td>
                    <td class="r num">{{ $row['bills'] }}</td>
                    <td class="r num">Rs {{ number_format($row['billed']) }}</td>
                    <td class="r num">Rs {{ number_format($row['paid']) }}</td>
                    <td class="r num">@if ($row['advance'] > 0)<span style="color:var(--warn)">Rs {{ number_format($row['advance']) }}</span>@else<span class="muted">—</span>@endif</td>
                    <td class="r num"><b @style(['color:var(--bad)' => $row['owed'] > 0])>Rs {{ number_format($row['owed']) }}</b></td>
                    <td>{{ $row['last_on'] ? \Illuminate\Support\Carbon::parse($row['last_on'])->format('j M Y') : '—' }}</td>
                </tr>
            @empty
                <tr><td colspan="7"><div class="empty"><b>{{ __('No suppliers yet') }}</b>{{ __('Suppliers appear here once something is bought from them.') }}</div></td></tr>
            @endforelse
            </tbody>
        </table></div>
    </div>

    {{-- Every bill not fully paid yet, oldest first. Purchases are paid on their supplier's page. --}}
    <div class="card">
        <div class="card-h"><div><h3>{{ __('Unpaid bills') }}</h3><div class="sub">{{ __('Unpaid: Rs :n', ['n' => number_format($unpaidPurchases->sum(fn ($p) => $p->unpaid()) + $unpaidBills->sum(fn ($b) => $b->unpaid()))]) }}</div></div></div>
        <div class="tbl-wrap"><table>
            <thead><tr><th>{{ __('Date') }}</th><th>{{ __('Category') }}</th><th>{{ __('Items') }}</th><th>{{ __('Supplier') }}</th><th class="r">{{ __('Total') }}</th><th class="r">{{ __('Left') }}</th></tr></thead>
            <tbody>
            @foreach ($unpaidPurchases as $p)
                <tr class="row-link" data-href="{{ $p->party ? route('suppliers.show', $p->party) : route('records.show', ['purchase', $p->id]) }}">
                    <td>{{ $p->purchased_on->format('j M Y') }}<div class="meta">{{ $p->bill_no ? __('Bill :no', ['no' => $p->bill_no]) : '' }}</div></td>
                    <td>{{ $p->item?->category?->localName() }}</td>
                    <td>{{ $p->item?->localName() }} <span class="meta">{{ InventoryItem::qty($p->quantity) }} {{ $p->item?->unit }} × {{ number_format((float) $p->rate, 2) }}</span></td>
                    <td>@if ($p->party)<a href="{{ route('suppliers.show', $p->party) }}">{{ $p->party->name }}</a>@else — @endif</td>
                    <td class="r num">Rs {{ number_format($p->amount) }}</td>
                    <td class="r num"><b style="color:var(--bad)">Rs {{ number_format($p->unpaid()) }}</b></td>
                </tr>
            @endforeach
            @foreach ($unpaidBills as $bill)
                {{-- Diesel, Glue and Ink bills are paid on their own tab. --}}
                <tr class="row-link" data-href="{{ route('inventory.index', ['tab' => 'material-'.$bill->inventory_category_id]) }}">
                    <td>{{ $bill->bill_on->format('j M Y') }}<div class="meta">{{ $bill->receiptNumber() }}</div></td>
                    <td><a href="{{ route('inventory.index', ['tab' => 'material-'.$bill->inventory_category_id]) }}">{{ $bill->category?->localName() }}</a></td>
                    <td>@foreach ($bill->items as $line)<div>{{ $line->description }} <span class="meta">{{ InventoryItem::qty($line->quantity) }} × {{ number_format((float) $line->rate, 2) }}</span></div>@endforeach</td>
                    <td>{{ $bill->supplier ?: '—' }}</td>
                    <td class="r num">Rs {{ number_format($bill->total) }}</td>
                    <td class="r num"><b style="color:var(--bad)">Rs {{ number_format($bill->unpaid()) }}</b></td>
                </tr>
            @endforeach
            @if ($unpaidPurchases->isEmpty() && $unpaidBills->isEmpty())
                <tr><td colspan="6"><div class="empty"><b>{{ __('Nothing unpaid') }}</b></div></td></tr>
            @endif
            </tbody>
        </table></div>
    </div>
</x-layouts.app>
