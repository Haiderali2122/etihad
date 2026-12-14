{{-- The month's overtime or short shifts, person by person and day by day; each day opens that day's attendance. --}}
@php
    use App\Models\Attendance;
    use App\Models\InventoryItem;

    $isOvertime = $page === 'overtime';
    $hm = fn (int $minutes): string => Attendance::hm($minutes);
    $dayHours = (float) ($rules['standard_hours'] ?? 12) ?: 12;
    // Late time the day's overtime did not make up for, and overtime paid after that, in whole hours.
    $late = fn ($rows) => (int) $rows->sum(fn (Attendance $a) => $a->lateAfterOvertime());
    $early = fn ($rows) => (int) $rows->sum(fn (Attendance $a) => $a->earlyMinutes());
    $missed = fn ($rows) => $rows->filter(fn (Attendance $a) => $a->missingIn() || $a->missingOut())->count();
    $title = $isOvertime ? __('Overtime — :month', ['month' => $run->label()]) : __('Short shifts — :month', ['month' => $run->label()]);
@endphp
<x-layouts.app :title="$title">
    <x-page-head :title="$title" :subtitle="$isOvertime
        ? __('Every person\'s overtime day by day. Correct the hours to pay if the attendance is wrong; click a day to open that day\'s attendance.')
        : __('Every person\'s late arrivals, early leaving and missed punches day by day. Decide the days absent for them here; click a day to open that day\'s attendance.')">
        <x-slot:actions>
            <a class="btn" href="{{ route('payroll.show', $run) }}"><x-icon name="back" />{{ __('Salaries sheet') }}</a>
            @if ($isOvertime)
                <a class="btn" href="{{ route('payroll.short-shift', $run) }}"><x-icon name="clock" />{{ __('Short shifts') }}</a>
            @else
                <a class="btn" href="{{ route('payroll.overtime', $run) }}"><x-icon name="plus" />{{ __('Overtime') }}</a>
            @endif
        </x-slot:actions>
    </x-page-head>

    <div class="grid g4" style="margin-bottom:16px">
        @if ($isOvertime)
            <x-kpi icon="clock" tone="good" :label="__('Overtime to pay')">Rs <span id="sumAmount">{{ number_format($lines->sum('overtime_amount')) }}</span></x-kpi>
            <x-kpi icon="plus" :label="__('Hours to pay')">{{ InventoryItem::qty($lines->sum('overtime_hours')) }}<small>h</small></x-kpi>
            <x-kpi icon="users" :label="__('People with overtime')">{{ $lines->filter(fn ($l) => $l->overtime_hours > 0)->count() }}</x-kpi>
            <x-kpi icon="alert" tone="warn" :label="__('Hours corrected by hand')">{{ $lines->where('overtime_overridden', true)->count() }}</x-kpi>
        @else
            @php $all = $days->flatten(1); @endphp
            <x-kpi icon="clock" tone="warn" :label="__('Late in')">{{ $hm($late($all)) }}</x-kpi>
            <x-kpi icon="send" tone="warn" :label="__('Left early')">{{ $hm($early($all)) }}</x-kpi>
            <x-kpi icon="alert" :label="__('Missed punches')">{{ $missed($all) }}</x-kpi>
            <x-kpi icon="down" tone="bad" :label="__('Cut for short time')">Rs <span id="sumAmount">{{ number_format($lines->sum(fn ($l) => $l->lateDeduction())) }}</span></x-kpi>
        @endif
    </div>

    <div class="card"><div class="card-b" style="display:flex;gap:10px;flex-wrap:wrap;align-items:center">
        <input class="select" type="search" id="empSearch" placeholder="{{ __('Search name or no.') }}" aria-label="{{ __('Search') }}" style="flex:1;min-width:220px;height:42px">
        <label style="display:flex;gap:6px;align-items:center"><input type="checkbox" id="onlyWith" checked> {{ $isOvertime ? __('Only people with overtime') : __('Only people with short time') }}</label>
        <span class="meta" id="empCount"></span>
        <span class="meta" id="saveStatus" aria-live="polite"></span>
    </div></div>

    @foreach ($lines as $line)
        @php
            $e = $line->employee;
            $rows = $days->get($line->employee_id, collect());
            $has = $isOvertime ? ($rows->isNotEmpty() || $line->overtime_hours > 0) : ($rows->isNotEmpty() || $line->late_absent_days > 0);
            $shortMinutes = $late($rows) + $early($rows);
        @endphp
        @if ($e->office_staff)
            {{-- Office staff: paid in full, their attendance is not counted. --}}
            <div class="card" id="line-{{ $line->id }}" data-emp data-has="0" data-search="{{ Str::lower($e->name.' '.$e->name_ur.' '.$e->code) }}" style="margin-bottom:10px">
                <div class="card-b" style="display:flex;gap:14px;flex-wrap:wrap;align-items:center">
                    <b style="min-width:180px">{{ $e->localName() }} <span class="meta">{{ $e->code }}</span></b>
                    <span class="meta">{{ __('Office staff — attendance not counted, paid in full') }}</span>
                </div>
            </div>
            @continue
        @endif
        <details class="card" id="line-{{ $line->id }}" data-emp data-has="{{ $has ? 1 : 0 }}" data-search="{{ Str::lower($e->name.' '.$e->name_ur.' '.$e->code) }}" style="margin-bottom:10px">
            <summary class="card-b" style="display:flex;gap:14px;flex-wrap:wrap;align-items:center;cursor:pointer">
                <b style="min-width:180px">{{ $e->localName() }} <span class="meta">{{ $e->code }}</span></b>
                @if ($isOvertime)
                    <span class="meta">{{ trans_choice(':count day|:count days', $rows->count()) }}</span>
                    <span class="num">{{ InventoryItem::qty($line->overtime_hours) }} h</span>
                    @if ($line->overtime_overridden)<span class="meta" style="color:var(--warn)">{{ __('Attendance: :h h', ['h' => InventoryItem::qty($line->counted_overtime_hours)]) }}</span>@endif
                    <b class="num" style="margin-inline-start:auto;color:var(--good)">+Rs <span data-amount>{{ number_format($line->overtime_amount) }}</span></b>
                @else
                    <span class="meta">{{ __('Late :l · early :e', ['l' => $hm($late($rows)), 'e' => $hm($early($rows))]) }}@if ($missed($rows)) · <span style="color:var(--warn)">{{ trans_choice(':count missed punch|:count missed punches', $missed($rows)) }}</span>@endif</span>
                    <span class="num">{{ __(':n days absent', ['n' => InventoryItem::qty($line->late_absent_days)]) }}</span>
                    <b class="num" style="margin-inline-start:auto;color:var(--bad)">−Rs <span data-amount>{{ number_format($line->lateDeduction()) }}</span></b>
                @endif
            </summary>
            <div class="card-b" style="border-top:1px solid var(--line);display:flex;gap:18px;flex-wrap:wrap;align-items:center">
                @if ($isOvertime)
                    <div><div class="meta">{{ __('From attendance') }}</div><b class="num">{{ InventoryItem::qty($line->counted_overtime_hours ?? $line->overtime_hours) }} h</b></div>
                    <div><div class="meta">{{ __('Hours to pay') }}</div>
                        @if ($editable)<input class="select" type="number" min="0" max="744" step="1" data-field="overtime_hours" data-line="{{ $line->id }}" value="{{ $line->overtime_overridden ? (float) $line->overtime_hours : '' }}" placeholder="{{ InventoryItem::qty($line->counted_overtime_hours ?? $line->overtime_hours) }}" style="width:110px" aria-label="{{ __('Overtime hours: :name', ['name' => $e->name]) }}" title="{{ __('Type the right hours to change the overtime; leave empty to use the attendance') }}">
                        @else<b class="num">{{ InventoryItem::qty($line->overtime_hours) }} h</b>@endif</div>
                    <div><div class="meta">{{ __('Rate per hour') }}</div><b class="num">Rs {{ number_format($line->overtimeRate($rules), 2) }}</b><div class="meta">{{ __('day rate Rs :d ÷ :h × :m', ['d' => number_format($line->dailyRate()), 'h' => $rules['ot_divisor'] ?? '—', 'm' => $rules['ot_multiplier'] ?? 1]) }}</div></div>
                    <div><div class="meta">{{ __('Overtime pay') }}</div><b class="num" style="color:var(--good)">+Rs <span data-amount>{{ number_format($line->overtime_amount) }}</span></b></div>
                @else
                    <div><div class="meta">{{ __('Short time') }}</div><b class="num">{{ $hm($shortMinutes) }}</b><div class="meta">{{ __('about :n days of :h hours', ['n' => InventoryItem::qty(round($shortMinutes / 60 / $dayHours, 2)), 'h' => InventoryItem::qty($dayHours)]) }}</div></div>
                    <div><div class="meta">{{ __('Days absent for it') }}</div>
                        @if ($editable)<input class="select" type="number" min="0" max="31" step="0.5" data-field="late_absent_days" data-line="{{ $line->id }}" value="{{ $line->late_absent_days ?: '' }}" placeholder="0" style="width:90px" aria-label="{{ __('Days absent for late: :name', ['name' => $e->name]) }}">
                        @else<b class="num">{{ InventoryItem::qty($line->late_absent_days) }}</b>@endif</div>
                    <div><div class="meta">{{ __('Day rate') }}</div><b class="num">Rs {{ number_format($line->dailyRate()) }}</b></div>
                    <div><div class="meta">{{ __('Cut from salary') }}</div><b class="num" style="color:var(--bad)">−Rs <span data-amount>{{ number_format($line->lateDeduction()) }}</span></b></div>
                @endif
            </div>
            <div class="tbl-wrap"><table>
                <thead><tr>
                    <th>{{ __('Date') }}</th><th>{{ __('In') }}</th><th>{{ __('Out') }}</th><th class="r">{{ __('Worked') }}</th>
                    @if ($isOvertime)<th class="r">{{ __('Overtime') }}</th>@else<th class="r">{{ __('Late') }}</th><th class="r">{{ __('Early') }}</th><th>{{ __('Missed punch') }}</th>@endif
                    <th>{{ __('Note') }}</th>
                </tr></thead>
                <tbody>
                @forelse ($rows as $a)
                    @php $href = $canOpenDays ? route('attendance.day', ['date' => $a->date->toDateString()]).'#emp-'.$a->employee_id : null; @endphp
                    <tr @if ($href) data-href="{{ $href }}" style="cursor:pointer" title="{{ __('Open this day\'s attendance') }}" @endif>
                        <td style="white-space:nowrap">@if ($href)<a href="{{ $href }}">{{ $a->date->translatedFormat('D j M') }}</a>@else{{ $a->date->translatedFormat('D j M') }}@endif</td>
                        <td>{{ $a->check_in ? substr($a->check_in, 0, 5) : '—' }}</td>
                        <td>{{ $a->check_out ? substr($a->check_out, 0, 5) : '—' }}</td>
                        <td class="r num">{{ $hm($a->workedMinutes()) }}</td>
                        @if ($isOvertime)
                            <td class="r num"><b style="color:var(--good)">{{ $hm($a->paidOvertimeMinutes()) }}</b>@if ($a->paidOvertimeMinutes() !== (int) $a->overtime_minutes)<div class="meta">{{ __('Stayed :s', ['s' => $hm((int) $a->overtime_minutes)]) }}@if ($a->lateMinutes() > 0) · {{ __('late :l made up', ['l' => $hm(min($a->lateMinutes(), (int) $a->overtime_minutes))]) }}@endif</div>@endif</td>
                        @else
                            <td class="r num" @style(['color:var(--bad)' => $a->lateAfterOvertime() > 0])>{{ $hm($a->lateAfterOvertime()) }}@if ($a->lateMinutes() > $a->lateAfterOvertime())<div class="meta" style="color:var(--good)">{{ __('Came :l late, made up by staying on', ['l' => $hm($a->lateMinutes())]) }}</div>@endif</td>
                            <td class="r num" @style(['color:var(--bad)' => $a->earlyMinutes() > 0])>{{ $hm($a->earlyMinutes()) }}</td>
                            <td>@if ($a->missingIn())<span style="color:var(--warn)">{{ __('No clock-in') }}</span>@elseif ($a->missingOut())<span style="color:var(--warn)">{{ __('No clock-out') }}</span>@else—@endif</td>
                        @endif
                        <td class="meta">{{ $a->note }}</td>
                    </tr>
                @empty
                    <tr><td colspan="{{ $isOvertime ? 6 : 8 }}"><div class="empty"><b>{{ __('No records') }}</b></div></td></tr>
                @endforelse
                </tbody>
            </table></div>
        </details>
    @endforeach

    @push('scripts')
        <script>
            (() => {
                const cards = [...document.querySelectorAll('[data-emp]')];
                const search = document.getElementById('empSearch'), only = document.getElementById('onlyWith'), count = document.getElementById('empCount');
                // Search by name or number; by default only people with something this month are listed.
                const filter = () => {
                    const words = search.value.toLowerCase().trim().split(/\s+/).filter(Boolean);
                    let shown = 0;
                    cards.forEach(c => {
                        const show = (!only.checked || c.dataset.has === '1' || words.length) && words.every(w => c.dataset.search.includes(w));
                        c.hidden = !show; shown += show ? 1 : 0;
                    });
                    count.textContent = shown + ' / ' + cards.length;
                    if (words.length && shown === 1) { const only1 = cards.find(c => !c.hidden); if ('open' in only1) { only1.open = true; } }
                };
                search.addEventListener('input', filter); only.addEventListener('change', filter);
                // Opened from an amount on the salaries sheet: that person's card, open.
                const target = location.hash && document.querySelector(location.hash);
                if (target && target.matches('[data-emp]')) { target.hidden = false; if ('open' in target) { target.open = true; } setTimeout(() => target.scrollIntoView({ block: 'start' }), 50); }
                filter();
                if (target) { target.hidden = false; }

                // Typed figures save themselves and the amounts follow.
                const status = document.getElementById('saveStatus'), timers = {};
                const save = async input => {
                    status.style.color = ''; status.textContent = @js(__('Saving…'));
                    try {
                        const res = await fetch(@js(route('payroll.time.adjust', $run)), {
                            method: 'PUT',
                            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content },
                            body: JSON.stringify({ line: +input.dataset.line, [input.dataset.field]: input.value === '' ? null : +input.value }),
                        });
                        const json = await res.json().catch(() => ({}));
                        if (!res.ok) { throw new Error(json.message || @js(__('Not saved'))); }
                        const amount = input.dataset.field === 'overtime_hours' ? json.overtime : json.cut;
                        input.closest('[data-emp]').querySelectorAll('[data-amount]').forEach(el => { el.textContent = amount.toLocaleString('en-PK'); });
                        status.style.color = 'var(--good, #2f855a)'; status.textContent = '✓ ' + @js(__('Saved'));
                    } catch (e) { status.style.color = 'var(--bad)'; status.textContent = e.message || @js(__('Not saved — check the internet')); }
                };
                document.querySelectorAll('[data-field]').forEach(input => {
                    input.addEventListener('input', () => { clearTimeout(timers[input.dataset.line]); timers[input.dataset.line] = setTimeout(() => save(input), 1200); });
                    input.addEventListener('change', () => { clearTimeout(timers[input.dataset.line]); save(input); });
                });
            })();
        </script>
    @endpush
</x-layouts.app>
