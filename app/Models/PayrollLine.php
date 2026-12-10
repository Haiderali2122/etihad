<?php

namespace App\Models;

use App\Models\Concerns\RecordsChanges;
use App\Support\PressMath;
use Database\Factories\PayrollLineFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One employee's salary for a payroll month.
 */
#[Fillable(['payroll_run_id', 'employee_id', 'monthly_salary', 'days_in_month', 'present_days', 'absent_days', 'leave_days', 'off_days', 'unmarked_days', 'overtime_hours', 'counted_overtime_hours', 'overtime_overridden', 'overtime_amount', 'late_minutes', 'missing_punches', 'late_absent_days', 'absence_deduction', 'bonus', 'advances_deducted', 'loan_deducted', 'loan_overridden', 'other_deduction', 'net_pay', 'note', 'taken_from_foreman'])]
class PayrollLine extends Model
{
    /** @use HasFactory<PayrollLineFactory> */
    use HasFactory;

    use RecordsChanges;

    /** Fields a person types on the salaries sheet or the overtime and short shifts pages. */
    public const HandFields = ['overtime_hours', 'late_absent_days', 'bonus', 'loan_deducted', 'other_deduction', 'taken_from_foreman', 'note'];

    /**
     * Changes to these are kept in the audit log.
     *
     * @return list<string>
     */
    public function auditFields(): array
    {
        return [...self::HandFields, 'overtime_amount', 'absence_deduction', 'net_pay'];
    }

    /**
     * Only changes a person makes are logged: a recalculation rebuilds every line and gets one entry of its own.
     *
     * @param  array<string, array{0: mixed, 1: mixed}>  $changes
     */
    protected function audits(string $event, array $changes): bool
    {
        return $event === 'updated' && AuditLog::currentSource() !== 'recalculate'
            && array_intersect_key($changes, array_flip(self::HandFields)) !== [];
    }

    protected function auditDate(): ?string
    {
        return $this->run?->month?->toDateString();
    }

    protected function casts(): array
    {
        return [
            'present_days' => 'float',
            'absent_days' => 'float',
            'leave_days' => 'float',
            'off_days' => 'float',
            'overtime_hours' => 'float',
            'late_minutes' => 'integer',
            'missing_punches' => 'integer',
            'late_absent_days' => 'float',
            'loan_overridden' => 'boolean',
            'counted_overtime_hours' => 'float',
            'overtime_overridden' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<PayrollRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function dailyRate(): float
    {
        return $this->days_in_month ? $this->monthly_salary / $this->days_in_month : 0;
    }

    /**
     * The days the manager marks absent for coming late, at the day's rate, rounded to the nearest Rs 10.
     */
    /**
     * One hour of overtime at this month's rules: the day's rate over the hours of a day, times the multiplier.
     *
     * @param  array{ot_divisor?: float, ot_multiplier?: float}  $rules
     */
    public function overtimeRate(array $rules): float
    {
        $divisor = (float) ($rules['ot_divisor'] ?? 0);

        return $divisor > 0 ? $this->dailyRate() / $divisor * (float) ($rules['ot_multiplier'] ?? 1) : 0;
    }

    public function lateDeduction(): int
    {
        return PressMath::roundToTen($this->dailyRate() * (float) $this->late_absent_days);
    }

    public function gross(): int
    {
        return $this->monthly_salary - $this->absence_deduction - $this->lateDeduction() + $this->overtime_amount + $this->bonus;
    }

    public function deductions(): int
    {
        return $this->advances_deducted + $this->loan_deducted + $this->other_deduction;
    }

    /**
     * Net pay: gross less deductions, rounded to the nearest Rs 10.
     */
    /**
     * What is handed over on the 10th: the net pay less the kharcha already taken from the foreman.
     */
    public function giveNow(): int
    {
        return (int) $this->net_pay - (int) $this->taken_from_foreman;
    }

    public function computeNet(): int
    {
        return PressMath::roundToTen($this->gross() - $this->deductions());
    }
}
