{{-- The records behind a stat card, read-only. --}}
@php $show = fn (mixed $value, string $type): string => \App\Support\StatDetail::format($value, $type); @endphp
<x-layouts.app :title="$detail->title">
    <x-page-head :title="$detail->title" :subtitle="($detail->subtitle ? $detail->subtitle.' · ' : '').__('The records this figure is made of. Nothing can be changed here.')">
        <x-slot:actions>
            <a class="btn" href="{{ $detail->back && url()->previous() === url()->current() ? $detail->back : url()->previous() }}"><x-icon name="back" />{{ __('Back') }}</a>
        </x-slot:actions>
    </x-page-head>

    @if ($detail->totals)
        <div class="card"><div class="card-b" style="display:flex;flex-wrap:wrap;gap:28px">
            @foreach ($detail->totals as $label => $figure)
                <div><div class="meta">{{ $label }}</div><b class="num" style="font-size:20px">{{ $figure }}</b></div>
            @endforeach
        </div></div>
    @endif

    <div class="card">
        {{-- Search keeps the card's own filters (month, item, press...) and looks through every record. --}}
        <form method="GET" class="card-b" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
            @foreach (request()->except(['q', 'page']) as $name => $value)
                @if (is_scalar($value))<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endif
            @endforeach
            <input class="select" type="search" name="q" value="{{ $search }}" placeholder="{{ __('Search these records, e.g. a name, date or amount') }}" aria-label="{{ __('Search') }}" style="flex:1;min-width:220px">
            <button class="btn" type="submit"><x-icon name="search" />{{ __('Search') }}</button>
            @if ($search !== '')
                <a class="btn" href="{{ request()->fullUrlWithoutQuery(['q', 'page']) }}">{{ __('Clear') }}</a>
                <span class="meta">{{ trans_choice(':count record found|:count records found', $rows instanceof \Illuminate\Contracts\Pagination\LengthAwarePaginator ? $rows->total() : count($rows)) }}</span>
            @endif
        </form>
        <div class="tbl-wrap"><table>
            <thead><tr>@foreach ($detail->columns as $column)<th @class(['r' => in_array($column[2] ?? 'text', ['money', 'num', 'qty'], true)])>{{ $column[0] }}</th>@endforeach</tr></thead>
            <tbody>
            @forelse ($rows as $row)
                @php $link = $detail->linkFor($row); @endphp
                <tr @if ($link) data-href="{{ $link }}" style="cursor:pointer" title="{{ __('Open the record') }}" @endif>@foreach ($detail->columns as $column)@php $type = $column[2] ?? 'text'; @endphp<td @class(['r num' => in_array($type, ['money', 'num', 'qty'], true)]) @if ($type === 'date') style="white-space:nowrap" @endif>{{ $show(($column[1])($row), $type) }}</td>@endforeach</tr>
            @empty
                <tr><td colspan="{{ count($detail->columns) }}"><div class="empty"><b>{{ $search !== '' ? __('Nothing matches :search', ['search' => $search]) : __('No records') }}</b></div></td></tr>
            @endforelse
            </tbody>
        </table></div>
        @if ($rows instanceof \Illuminate\Contracts\Pagination\Paginator)<div class="card-b">{{ $rows->links() }}</div>@endif
    </div>
</x-layouts.app>
