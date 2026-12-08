{{-- The records behind a stat card, read-only. --}}
@php
    $show = function (mixed $value, string $type): string {
        if ($value === null || $value === '') {
            return '—';
        }

        return match ($type) {
            'money' => 'Rs '.number_format((float) $value),
            'num' => number_format((float) $value),
            'qty' => \App\Models\InventoryItem::qty((float) $value),
            'date' => $value instanceof \DateTimeInterface ? $value->format('j M Y') : \Illuminate\Support\Carbon::parse($value)->format('j M Y'),
            default => (string) $value,
        };
    };
@endphp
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
        <div class="tbl-wrap"><table>
            <thead><tr>@foreach ($detail->columns as $column)<th @class(['r' => in_array($column[2] ?? 'text', ['money', 'num', 'qty'], true)])>{{ $column[0] }}</th>@endforeach</tr></thead>
            <tbody>
            @forelse ($rows as $row)
                @php $link = $detail->linkFor($row); @endphp
                <tr @if ($link) data-href="{{ $link }}" style="cursor:pointer" title="{{ __('Open the record') }}" @endif>@foreach ($detail->columns as $column)@php $type = $column[2] ?? 'text'; @endphp<td @class(['r num' => in_array($type, ['money', 'num', 'qty'], true)]) @if ($type === 'date') style="white-space:nowrap" @endif>{{ $show(($column[1])($row), $type) }}</td>@endforeach</tr>
            @empty
                <tr><td colspan="{{ count($detail->columns) }}"><div class="empty"><b>{{ __('No records') }}</b></div></td></tr>
            @endforelse
            </tbody>
        </table></div>
        @if ($rows instanceof \Illuminate\Contracts\Pagination\Paginator)<div class="card-b">{{ $rows->links() }}</div>@endif
    </div>
</x-layouts.app>
