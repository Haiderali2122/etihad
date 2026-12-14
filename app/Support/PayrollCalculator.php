<?php

namespace App\Support;

use App\Enums\AttendanceStatus;
use App\Enums\PayrollStatus;
use App\Models\Attendance;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\Loan;
use App\Models\LoanRepayment;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Models\SalaryAdvance;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Works out each employee's pay for a month, following the rules given at scoping:
 *
 * - Daily rate = monthly salary ÷ days in the month.
 * - Pay is for days present only: daily rate × days present (e.g. 45,000 ÷ 31 × 26). Leave, off days and
 *   absences are unpaid; days with no attendance mark count as present unless the setting says absent.
 * - Sunday is a paid holiday unless the Saturday before or the Monday after is absent; then it is absent too.
 *   Time worked on a Sunday is all overtime.
 * - Overtime hourly rate = daily rate ÷ divisor × multiplier (default ÷ 6, × 1).
 * - Approved advances not yet deducted, and this month's instalments on approved loans, come off.
 *   Advances and loans still waiting for the owner are left out until approved.
 * - Net pay is rounded to the nearest Rs 10.
 */
class PayrollCalculator
{
    /**
     * Create the month's draft, or rebuild its lines from current attendance, advances and loans.
     * Hand edits (bonus, other deduction, note, and a loan instalment typed in by hand) are kept unless $resetEdits is true;
     * a loan instalment nobody changed is worked out again, so loans given after the draft was prepared are picked up.
     */
    public function prepare(Carbon $month, User $by, bool $resetEdits = false): PayrollRun
    {
        $month = $month->copy()->startOfMonth();
        $rules = Setting::payrollRules();

        return AuditLog::during('recalculate', fn (): PayrollRun => DB::transaction(function () use ($month, $by, $rules, $resetEdits): PayrollRun {
            $run = PayrollRun::query()->whereDate('month', $month->toDateString())->first()
                ?? PayrollRun::create([
                    'month' => $month->toDateString(),
                    'status' => PayrollStatus::Draft,
                    'pay_date' => $month->copy()->addMonth()->day(min($rules['pay_day'], 28))->toDateString(),
                    'created_by' => $by->id,
                ]);

            abort_unless($run->isDraft(), 409, __('This payroll is finalized. Reopen it to make changes.'));

            $run->update(['rules' => $rules]);
            $before = ['net_pay' => (int) $run->lines()->sum('net_pay'), 'overtime_amount' => (int) $run->lines()->sum('overtime_amount'), 'lines' => $run->lines()->count()];
            if ($resetEdits) {
                $run->lines()->delete();
            }
            $existing = $run->lines()->get()->keyBy('employee_id');
            $keep = [];

            foreach ($this->employeesFor($month) as $employee) {
                $line = $this->calculate($employee, $month, $rules, $existing->get($employee->id));
                $line->payroll_run_id = $run->id;
                $line->save();
                $keep[] = $line->id;
            }

            $run->lines()->whereNotIn('id', $keep)->delete();

            // One entry for the whole recalculation, with the sheet's totals before and after.
            $after = ['net_pay' => (int) $run->lines()->sum('net_pay'), 'overtime_amount' => (int) $run->lines()->sum('overtime_amount'), 'lines' => $run->lines()->count()];
            $changes = collect($after)->filter(fn (int $value, string $key) => $value !== $before[$key])->map(fn (int $value, string $key) => [$before[$key], $value])->all();
            if ($changes !== [] || $resetEdits) {
                AuditLog::write($run, 'recalculated', $changes + ($resetEdits ? ['note' => [null, __('Typed edits cleared')]] : []), null, $run->month->toDateString());
            }

            return $run->fresh('lines');
        }));
    }

    /**
     * @param  array{ot_divisor: float, ot_multiplier: float, standard_hours: float, unmarked_as: string}  $rules
     */
    public function calculate(Employee $employee, Carbon $month, array $rules, ?PayrollLine $line = null): PayrollLine
    {
        $start = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth();
        $daysInMonth = $start->daysInMonth;

        // Only the days this person was on the books count; days before joining or after leaving are unpaid.
        $from = $employee->joined_on && $employee->joined_on->gt($start) ? $employee->joined_on->copy() : $start->copy();
        $to = $employee->left_on && $employee->left_on->lt($end) ? $employee->left_on->copy() : $end->copy();
        $employedDays = $from->lte($to) ? (int) $from->diffInDays($to) + 1 : 0;

        // The day before and after the month too: a Sunday on the 1st or last depends on the Saturday / Monday.
        $all = Attendance::query()->where('employee_id', $employee->id)
            ->whereBetween('date', [$from->copy()->subDay()->startOfDay(), $to->copy()->addDay()->endOfDay()])->get()
            ->keyBy(fn (Attendance $a) => $a->date->toDateString());
        // Office staff are paid in full: their attendance (absences, late time, missed punches, overtime) is not counted.
        if ($employee->office_staff) {
            $all = collect();
        }
        $records = $all->filter(fn (Attendance $a) => $a->date->between($from->copy()->startOfDay(), $to->copy()->endOfDay()));
        $count = fn (AttendanceStatus $status) => $records->where('status', $status)->count();
        // Someone who never punches on the machine (e.g. a foreman) is present on any working day not marked otherwise.
        $unmarkedAs = $employee->always_present || $employee->office_staff ? 'present' : $rules['unmarked_as'];

        // Absent: marked absent, or no mark when unmarked days count as absent (only days already past).
        $isAbsent = function (Carbon $day) use ($all, $unmarkedAs, $employee, $start, $end): bool {
            $record = $all->get($day->toDateString());
            if ($record) {
                return $record->status === AttendanceStatus::Absent;
            }
            $onBooks = (! $employee->joined_on || $day->gte($employee->joined_on)) && (! $employee->left_on || $day->lte($employee->left_on));
            // The Saturday or Monday next to a Sunday at the month's edge is in another month: with no mark there
            // (e.g. before attendance was kept on the site), it does not make the Sunday absent.
            $inMonth = $day->between($start->copy()->startOfDay(), $end->copy()->endOfDay());

            return $onBooks && $inMonth && $day->lt(today()) && ! $day->isSunday() && $unmarkedAs === 'absent';
        };

        // Sunday is a paid holiday, unless the Saturday before or the Monday after is absent: then the Sunday is
        // absent too (absent on Saturday = 2 days, on Saturday and Monday = 3). Work done on a Sunday is overtime.
        $paidDays = 0;
        $absent = 0;
        $unmarked = 0;
        for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
            $record = $records->get($day->toDateString());
            if ($day->isSunday()) {
                if ($isAbsent($day->copy()->subDay()) || $isAbsent($day->copy()->addDay())) {
                    $absent++;
                } else {
                    $paidDays++;
                }

                continue;
            }
            if (! $record) {
                $unmarked++;
                $unmarkedAs === 'absent' ? $absent++ : $paidDays++;
            } elseif ($record->status === AttendanceStatus::Present) {
                $paidDays++;
            } elseif ($record->status === AttendanceStatus::Absent) {
                $absent++;
            }
        }

        $dailyRate = $employee->monthly_salary / $daysInMonth;
        // Whole hours only: late arrival is made up from the day's overtime first (see Attendance::paidOvertimeMinutes).
        $overtimeHours = $employee->office_staff ? 0 : intdiv((int) $records->sum(fn (Attendance $a) => $a->paidOvertimeMinutes()), 60);
        $hourlyOvertime = $rules['ot_divisor'] > 0 ? $dailyRate / $rules['ot_divisor'] * $rules['ot_multiplier'] : 0;

        $line ??= new PayrollLine(['bonus' => 0, 'other_deduction' => 0]);
        $line->fill([
            'employee_id' => $employee->id,
            'monthly_salary' => $employee->monthly_salary,
            'days_in_month' => $daysInMonth,
            'present_days' => $count(AttendanceStatus::Present),
            'absent_days' => $absent,
            'leave_days' => $count(AttendanceStatus::Leave),
            'off_days' => $count(AttendanceStatus::Off),
            'unmarked_days' => $unmarked,
            // The hours the attendance adds up to; hours typed on the sheet are kept instead.
            'counted_overtime_hours' => $overtimeHours,
            'overtime_hours' => $line->overtime_overridden ? (float) $line->overtime_hours : $overtimeHours,
            // Late time the day's overtime did not make up for.
            'late_minutes' => (int) $records->sum(fn (Attendance $a) => $a->lateAfterOvertime()),
            // Days with no clock-in or no clock-out: the manager decides whether to mark days absent for them.
            'missing_punches' => $records->filter(fn (Attendance $a) => $a->missingIn() || $a->missingOut())->count(),
            // Everything not paid as a present day: absences, leave, off days and days before joining or after leaving.
            'absence_deduction' => PressMath::roundToTen($employee->monthly_salary - $dailyRate * $paidDays),
            'advances_deducted' => $this->unsettledAdvances($employee, $end),
        ]);

        $line->overtime_amount = PressMath::roundToTen($hourlyOvertime * (float) $line->overtime_hours);

        if (! $line->loan_overridden) {
            $line->loan_deducted = $this->loanInstalments($employee, $end);
        }

        $line->net_pay = $line->computeNet();

        return $line;
    }

    /**
     * Approved advances given by the end of this month that no finalized payroll has deducted yet.
     */
    public function unsettledAdvances(Employee $employee, Carbon $monthEnd): int
    {
        return (int) $employee->advances()->approved()->whereNull('payroll_run_id')
            ->where('given_on', '<=', $monthEnd->copy()->endOfDay())->sum('amount');
    }

    /**
     * The usual instalment for every approved loan due by this month, capped at what is still owed.
     */
    public function loanInstalments(Employee $employee, Carbon $monthEnd): int
    {
        return (int) $employee->loans()->approved()->withSum('repayments', 'amount')
            ->where('first_instalment_month', '<=', $monthEnd->copy()->endOfDay())
            ->get()
            ->sum(fn (Loan $loan) => min($loan->monthly_instalment, $loan->balance()));
    }

    /**
     * Lock the month: mark its advances as deducted and record each loan instalment against the oldest loans first.
     * Advances and the loan instalment are re-read from what is still outstanding, so a draft prepared before an
     * earlier month was finalized never deducts the same money twice. Bonus and other deductions are kept as edited.
     */
    public function finalize(PayrollRun $run, User $by): void
    {
        AuditLog::during('finalize', fn () => DB::transaction(function () use ($run, $by): void {
            $monthEnd = $run->month->copy()->endOfMonth()->endOfDay();

            foreach ($run->lines()->with('employee')->get() as $line) {
                $line->advances_deducted = $this->unsettledAdvances($line->employee, $monthEnd);
                $line->loan_deducted = min($line->loan_deducted, $line->employee->loanBalance());
                $line->net_pay = $line->computeNet();
                $line->save();

                SalaryAdvance::query()->where('employee_id', $line->employee_id)->approved()
                    ->whereNull('payroll_run_id')->where('given_on', '<=', $monthEnd)
                    ->update(['payroll_run_id' => $run->id]);

                $left = $line->loan_deducted;
                $loans = $line->employee->loans()->approved()->withSum('repayments', 'amount')->orderBy('issued_on')->orderBy('id')->get();
                foreach ($loans as $loan) {
                    $take = min($left, $loan->balance());
                    if ($take > 0) {
                        LoanRepayment::create([
                            'loan_id' => $loan->id, 'paid_on' => $run->pay_date ?? now(), 'amount' => $take,
                            'payroll_run_id' => $run->id, 'note' => __('Salary :month', ['month' => $run->label()]), 'created_by' => $by->id,
                        ]);
                        $left -= $take;
                    }
                }
            }

            $run->forceFill(['status' => PayrollStatus::Finalized, 'finalized_by' => $by->id, 'finalized_at' => now()])->save();
        }));
    }

    /**
     * Undo a finalize: release its advances and remove the loan instalments it recorded.
     */
    public function reopen(PayrollRun $run): void
    {
        DB::transaction(function () use ($run): void {
            SalaryAdvance::query()->where('payroll_run_id', $run->id)->update(['payroll_run_id' => null]);
            LoanRepayment::query()->where('payroll_run_id', $run->id)->delete();
            $run->forceFill(['status' => PayrollStatus::Draft, 'finalized_by' => null, 'finalized_at' => null])->save();
        });
    }

    /**
     * Everyone on the books for at least one day of the month.
     *
     * @return Collection<int, Employee>
     */
    private function employeesFor(Carbon $month)
    {
        $start = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth()->endOfDay();

        return Employee::query()
            ->where(fn ($q) => $q->whereNull('joined_on')->orWhere('joined_on', '<=', $end))
            ->where(fn ($q) => $q->whereNull('left_on')->orWhere('left_on', '>=', $start))
            ->where(fn ($q) => $q->where('is_active', true)->orWhereNotNull('left_on'))
            ->byNumber()
            ->get();
    }
}
