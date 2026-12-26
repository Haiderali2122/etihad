<x-layouts.app :title="__('Audit log')">
    <x-page-head :title="__('Audit log')" :subtitle="__('Every change to attendance, the salaries sheet, staff pay settings and work orders: the old and new value, who made it and when.')" />

    <div class="grid g4" style="margin-bottom:16px">
        <x-kpi icon="clock" tone="warn" :label="__('Overtime added by hand')" :foot="__('In the entries shown, not counting the machine')">{{ \App\Models\Attendance::hm($overtimeAdded) }}</x-kpi>
        <x-kpi icon="edit" :label="__('Changes by people')" :foot="__('In the entries shown')">{{ number_format($handEdits) }}</x-kpi>
        <x-kpi icon="file" :label="__('Entries shown')">{{ number_format($logs->total()) }}</x-kpi>
    </div>

    <div class="card">
        <div class="toolbar">
            <div class="tabs" role="tablist">
                @foreach (['all' => __('All'), 'overtime' => __('Overtime'), 'attendance' => __('Attendance'), 'salary' => __('Salaries sheet'), 'staff' => __('Staff records'), 'orders' => __('Work orders')] as $key => $label)
                    <a href="{{ route('audit.index', array_filter(['type' => $key] + $filters)) }}" @class(['tab', 'on' => $filters['type'] === $key]) style="text-decoration:none">{{ $label }}</a>
                @endforeach
            </div>
            <form class="filters" method="GET" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
                <input type="hidden" name="type" value="{{ $filters['type'] }}">
                <input class="select" type="search" name="q" value="{{ $filters['q'] }}" placeholder="{{ __('Search name or no.') }}" aria-label="{{ __('Search') }}" style="min-width:180px">
                <select class="select" name="by" aria-label="{{ __('Changed by') }}" onchange="this.form.submit()">
                    <option value="people" @selected($filters['by'] === 'people')>{{ __('People only') }}</option>
                    <option value="machine" @selected($filters['by'] === 'machine')>{{ __('Machine only') }}</option>
                    <option value="all" @selected($filters['by'] === 'all')>{{ __('People and machine') }}</option>
                </select>
                <select class="select" name="user" aria-label="{{ __('User') }}" onchange="this.form.submit()">
                    <option value="">{{ __('Every user') }}</option>
                    @foreach ($users as $u)<option value="{{ $u->id }}" @selected($filters['user'] === $u->id)>{{ $u->name }}</option>@endforeach
                </select>
                <input class="select" type="date" name="from" value="{{ $filters['from'] }}" aria-label="{{ __('From') }}" title="{{ __('Attendance day or salary month from') }}">
                <input class="select" type="date" name="to" value="{{ $filters['to'] }}" aria-label="{{ __('To') }}" title="{{ __('Attendance day or salary month to') }}">
                <button class="btn sm" type="submit">{{ __('Filter') }}</button>
            </form>
        </div>
        <div class="tbl-wrap"><table>
            <thead><tr>
                <th>{{ __('When') }}</th><th>{{ __('Who') }}</th><th>{{ __('Employee') }}</th><th>{{ __('Record') }}</th><th>{{ __('What changed') }}</th>
            </tr></thead>
            <tbody>
            @forelse ($logs as $log)
                @php
                    $date = $log->date?->toDateString();
                    $run = $date ? $runs->get($log->date->copy()->startOfMonth()->toDateString()) : null;
                    [$record, $href] = match (true) {
                        $log->isAttendance() => [__('Attendance').' · '.$log->date?->format('j M Y'), $date ? route('attendance.day', ['date' => $date]).'#emp-'.$log->employee_id : null],
                        $log->isPayrollLine() => [__('Salary').' · '.$log->date?->format('M Y'), $run ? route('payroll.overtime', $run).'#line-'.$log->subject_id : null],
                        $log->isEmployee() => [__('Staff record'), $log->employee ? route('employees.show', $log->employee) : null],
                        $log->isWorkOrder() => [__('Work order').' '.$log->orderNumber(), $orders->has($log->subject_id) ? route('work-orders.show', $log->subject_id) : null],
                        default => [__('Salaries sheet').' · '.$log->date?->format('M Y'), $run ? route('payroll.show', $run) : null],
                    };
                @endphp
                <tr>
                    <td style="white-space:nowrap">{{ $log->created_at?->format('j M Y, g:i a') ?? '—' }}</td>
                    <td><b>{{ $log->who() }}</b><div class="meta">{{ $log->sourceLabel() }}</div></td>
                    <td>@if ($log->employee)<a href="{{ route('employees.show', $log->employee) }}">{{ $log->employee->localName() }}</a> <span class="meta">{{ $log->employee->code }}</span>@else<span class="muted">—</span>@endif</td>
                    <td style="white-space:nowrap">@if ($href)<a href="{{ $href }}">{{ $record }}</a>@else{{ $record }}@endif<div class="meta">{{ $log->eventLabel() }}</div></td>
                    <td>
                        @foreach ($log->lines() as $change)
                            @if ($change['list'])
                                <div style="margin-top:4px"><b>{{ $change['label'] }}:</b><ul style="margin:2px 0 0;padding-inline-start:18px">@foreach (explode("\n", $change['old']) as $item)<li>{{ $item }}</li>@endforeach</ul></div>
                            @else
                                <div @style(['color:var(--warn);font-weight:600' => $change['money']])>{{ $change['label'] }}: <span class="muted">{{ $change['old'] }}</span> → <b>{{ $change['new'] }}</b></div>
                            @endif
                        @endforeach
                    </td>
                </tr>
            @empty
                <tr><td colspan="5"><div class="empty"><b>{{ __('No changes yet') }}</b>{{ __('Changes to attendance and salaries will be listed here.') }}</div></td></tr>
            @endforelse
            </tbody>
        </table></div>
        @if ($logs->hasPages())<div class="card-b">{{ $logs->links() }}</div>@endif
    </div>
</x-layouts.app>
