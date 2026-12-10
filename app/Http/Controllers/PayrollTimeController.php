<?php

namespace App\Http\Controllers;

use App\Models\Attendance;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Support\ForemanTeams;
use App\Support\PressMath;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * The month's overtime and short shifts (late in, early out, missed punches), person by person and day by day,
 * behind the two amounts on the salaries sheet. Overtime hours are corrected here, and the days marked absent for
 * short time are decided here; each day opens that day's attendance.
 */
class PayrollTimeController extends Controller
{
    public function overtime(PayrollRun $payrollRun): View
    {
        return view('payroll.time', $this->month($payrollRun, 'overtime', fn (Attendance $a) => (int) $a->overtime_minutes > 0));
    }

    public function shortShift(PayrollRun $payrollRun): View
    {
        return view('payroll.time', $this->month($payrollRun, 'short', fn (Attendance $a) => $a->lateMinutes() > 0 || $a->earlyMinutes() > 0 || $a->missingIn() || $a->missingOut()));
    }

    /**
     * Saves one figure typed on either page (overtime hours or days absent for short time) and returns the amounts.
     */
    public function adjust(Request $request, PayrollRun $payrollRun): JsonResponse
    {
        abort_unless($payrollRun->isDraft(), 409, __('This payroll is finalized. Reopen it to make changes.'));
        $data = $request->validate([
            'line' => ['required', 'integer'],
            'overtime_hours' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:744'],
            'late_absent_days' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:31'],
        ]);
        $line = $payrollRun->lines()->findOrFail($data['line']);

        if (array_key_exists('overtime_hours', $data)) {
            $counted = (float) ($line->counted_overtime_hours ?? $line->overtime_hours);
            $hours = $data['overtime_hours'] === null ? $counted : round((float) $data['overtime_hours'], 2);
            $line->overtime_hours = $hours;
            $line->overtime_overridden = abs($hours - $counted) >= 0.01;
            $line->overtime_amount = PressMath::roundToTen($line->overtimeRate($payrollRun->rules ?? []) * $hours);
        }
        if (array_key_exists('late_absent_days', $data)) {
            $line->late_absent_days = (float) ($data['late_absent_days'] ?? 0);
        }
        $line->net_pay = $line->computeNet();
        $line->save();

        return response()->json([
            'message' => __('Saved'),
            'overtime' => (int) $line->overtime_amount,
            'cut' => $line->lateDeduction(),
            'net' => (int) $line->net_pay,
        ]);
    }

    /**
     * Each person on the sheet (not office staff) with their days that matter for this page.
     *
     * @param  \Closure(Attendance): bool  $counts
     * @return array<string, mixed>
     */
    private function month(PayrollRun $run, string $page, \Closure $counts): array
    {
        // Office staff are listed too (so a search finds them) but their attendance is not counted.
        $lines = $run->lines()->with('employee.foreman')->get()->filter(fn (PayrollLine $l) => $l->employee !== null);
        $order = ForemanTeams::ordered($lines->pluck('employee'))->pluck('id')->flip();
        $lines = $lines->sortBy(fn (PayrollLine $l) => $order[$l->employee_id] ?? PHP_INT_MAX)->values();

        $from = $run->month->copy()->startOfMonth();
        /** @var Collection<int, Collection<int, Attendance>> $days */
        $days = Attendance::query()->whereIn('employee_id', $lines->reject(fn (PayrollLine $l) => $l->employee->office_staff)->pluck('employee_id'))
            ->whereBetween('date', [$from->toDateString(), $from->copy()->endOfMonth()->toDateString()])
            ->orderBy('date')->get()->filter($counts)->groupBy('employee_id');

        return [
            'run' => $run,
            'page' => $page,
            'lines' => $lines,
            'days' => $days,
            'rules' => $run->rules ?? [],
            'editable' => $run->isDraft() && auth()->user()?->can('payroll.prepare'),
            'canOpenDays' => (bool) auth()->user()?->can('attendance.manage'),
        ];
    }
}
