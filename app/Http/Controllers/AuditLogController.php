<?php

namespace App\Http\Controllers;

use App\Models\Attendance;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The audit log: every change to attendance, the salaries sheet (overtime, late days, bonus, deductions) and work orders, with
 * the old and new value and who made it. Read-only, for the owner only, and not linked from the sidebar: it is opened
 * by typing its address (/audit-log).
 */
class AuditLogController extends Controller
{
    public function index(Request $request): View
    {
        // The owner only (and only while their account is active, which the permission check covers).
        abort_unless($request->user()?->isOwner() && $request->user()->can('audit.view'), 403);

        $filters = [
            'type' => in_array($request->query('type'), ['attendance', 'salary', 'overtime', 'staff', 'orders'], true) ? $request->query('type') : 'all',
            'by' => in_array($request->query('by'), ['all', 'machine'], true) ? $request->query('by') : 'people',
            'user' => $request->integer('user') ?: null,
            'q' => trim((string) $request->query('q', '')),
            'from' => $request->date('from')?->toDateString(),
            'to' => $request->date('to')?->toDateString(),
        ];

        $query = AuditLog::query()
            ->when($filters['type'] === 'attendance', fn (Builder $q) => $q->where('subject_type', (new Attendance)->getMorphClass()))
            ->when($filters['type'] === 'salary', fn (Builder $q) => $q->whereIn('subject_type', [(new PayrollLine)->getMorphClass(), (new PayrollRun)->getMorphClass()]))
            ->when($filters['type'] === 'staff', fn (Builder $q) => $q->where('subject_type', (new Employee)->getMorphClass()))
            ->when($filters['type'] === 'orders', fn (Builder $q) => $q->where('subject_type', (new WorkOrder)->getMorphClass()))
            ->when($filters['type'] === 'overtime', fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->whereNotNull('diff->overtime_minutes')->orWhereNotNull('diff->overtime_hours')->orWhereNotNull('diff->overtime_amount')))
            ->when($filters['by'] === 'people', fn (Builder $q) => $q->where('source', '!=', 'machine'))
            ->when($filters['by'] === 'machine', fn (Builder $q) => $q->where('source', 'machine'))
            ->when($filters['user'], fn (Builder $q, int $id) => $q->where('user_id', $id))
            ->when($filters['q'] !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->whereHas('employee', fn (Builder $e) => $e
                    ->where('name', 'like', '%'.$filters['q'].'%')->orWhere('name_ur', 'like', '%'.$filters['q'].'%')->orWhere('code', 'like', '%'.$filters['q'].'%'))
                // A work order by its number, also one since deleted (its number stays in the entry).
                ->orWhere(fn (Builder $o) => $o->where('subject_type', (new WorkOrder)->getMorphClass())->where(fn (Builder $n) => $n
                    ->whereIn('subject_id', WorkOrder::query()->where('number', 'like', '%'.$filters['q'].'%')->select('id'))
                    ->orWhere('diff', 'like', '%'.$filters['q'].'%')))))
            ->when($filters['from'], fn (Builder $q, string $d) => $q->whereDate('date', '>=', $d))
            ->when($filters['to'], fn (Builder $q, string $d) => $q->whereDate('date', '<=', $d));

        // Overtime added by people (not by the machine) in what is shown: the number to watch.
        $byHand = (clone $query)->whereIn('source', ['hand', 'shift_move', 'import'])->get(['subject_type', 'diff']);
        $overtimeAdded = $byHand->sum(fn (AuditLog $log) => max(0, $log->overtimeMinutesAdded()));

        return view('audit.index', [
            'logs' => (clone $query)->with(['employee', 'user'])->latest('created_at')->latest('id')->paginate(50)->withQueryString(),
            'filters' => $filters,
            'users' => User::query()->whereIn('id', AuditLog::query()->whereNotNull('user_id')->distinct()->pluck('user_id'))->orderBy('name')->get(['id', 'name']),
            'runs' => PayrollRun::query()->get(['id', 'month'])->keyBy(fn (PayrollRun $run) => $run->month->toDateString()),
            'orders' => WorkOrder::query()->pluck('id', 'id'),
            'overtimeAdded' => $overtimeAdded,
            'handEdits' => $byHand->count(),
        ]);
    }
}
