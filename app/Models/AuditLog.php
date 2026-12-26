<?php

namespace App\Models;

use App\Enums\AttendanceStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry in the audit log: a change to an attendance day or a salaries-sheet line, with the old and new
 * values, who made it and how (typed by hand, read from the machine, a recalculation).
 */
#[Fillable(['subject_type', 'subject_id', 'event', 'source', 'employee_id', 'date', 'diff', 'user_id', 'user_name', 'ip'])]
class AuditLog extends Model
{
    public const UPDATED_AT = null;

    /** Ways a change can come about. "hand" is a person typing; the rest are the app doing it. */
    public const Sources = ['hand', 'machine', 'shift_move', 'import', 'recalculate', 'finalize', 'system'];

    /** Fields that move money: shown highlighted in the log. */
    public const MoneyFields = ['overtime_minutes', 'overtime_hours', 'overtime_amount', 'late_absent_days', 'bonus', 'other_deduction', 'loan_deducted', 'net_pay', 'status', 'monthly_salary', 'office_staff', 'always_present', 'is_active', 'joined_on', 'left_on'];

    /** What is changing records right now, set around machine syncs and recalculations. */
    protected static ?string $currentSource = null;

    protected function casts(): array
    {
        return [
            'diff' => 'array',
            'date' => 'date',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Run $callback with every change it makes logged as coming from $source.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function during(string $source, callable $callback): mixed
    {
        $previous = static::$currentSource;
        static::$currentSource = $source;

        try {
            return $callback();
        } finally {
            static::$currentSource = $previous;
        }
    }

    /**
     * Like during(), but a source already set around this (e.g. a shift move that re-reads the machine) wins.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function unlessSet(string $source, callable $callback): mixed
    {
        return static::$currentSource === null ? static::during($source, $callback) : $callback();
    }

    /**
     * Where the change being made now comes from: the surrounding context, else a person if someone is signed in.
     */
    public static function currentSource(): string
    {
        return static::$currentSource ?? (auth()->check() ? 'hand' : 'system');
    }

    /**
     * Write one entry for $subject.
     *
     * @param  array<string, array{0: mixed, 1: mixed}>  $changes
     */
    public static function write(Model $subject, string $event, array $changes, ?int $employeeId, ?string $date): void
    {
        $user = auth()->user();

        static::create([
            'subject_type' => $subject->getMorphClass(),
            'subject_id' => $subject->getKey(),
            'event' => $event,
            'source' => static::currentSource(),
            'employee_id' => $employeeId,
            'date' => $date,
            'diff' => $changes,
            'user_id' => $user?->getKey(),
            'user_name' => $user?->name,
            'ip' => app()->runningInConsole() ? null : request()->ip(),
        ]);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function isAttendance(): bool
    {
        return $this->subject_type === (new Attendance)->getMorphClass();
    }

    public function isEmployee(): bool
    {
        return $this->subject_type === (new Employee)->getMorphClass();
    }

    public function isWorkOrder(): bool
    {
        return $this->subject_type === (new WorkOrder)->getMorphClass();
    }

    /**
     * The work order's number, kept in the entry so it shows even after the order is deleted.
     */
    public function orderNumber(): string
    {
        $diff = $this->diff ?? [];

        return (string) ($diff['number'][1] ?? $diff['number'][0] ?? WorkOrder::query()->whereKey($this->subject_id)->value('number') ?? '#'.$this->subject_id);
    }

    public function isPayrollLine(): bool
    {
        return $this->subject_type === (new PayrollLine)->getMorphClass();
    }

    /**
     * Who made the change, in words.
     */
    public function who(): string
    {
        return match (true) {
            $this->source === 'machine' => __('Attendance machine'),
            $this->user_name !== null => $this->user_name,
            default => __('The system'),
        };
    }

    /**
     * How the change came about, in words.
     */
    public function sourceLabel(): string
    {
        return match ($this->source) {
            'hand' => __('Typed by hand'),
            'machine' => __('From the machine'),
            'shift_move' => __('Shift moved'),
            'import' => __('Imported'),
            'recalculate' => __('Salaries recalculated'),
            'finalize' => __('Salaries finalized'),
            default => __('The system'),
        };
    }

    public function eventLabel(): string
    {
        return match ($this->event) {
            'created' => __('Added'),
            'deleted' => __('Removed'),
            'recalculated' => __('Recalculated'),
            default => __('Changed'),
        };
    }

    /**
     * The changes, ready to show.
     *
     * @return list<array{label: string, old: string, new: string, money: bool, list: bool}>
     */
    public function lines(): array
    {
        $out = [];
        foreach ($this->diff ?? [] as $field => [$old, $new]) {
            $out[] = [
                'label' => static::fieldLabel($field),
                'old' => static::show($field, $old),
                'new' => static::show($field, $new),
                'money' => in_array($field, static::MoneyFields, true),
                'list' => $field === 'turned_back',
            ];
        }

        return $out;
    }

    /**
     * Overtime added by this change, in minutes (negative when taken away); 0 when overtime did not change.
     */
    public function overtimeMinutesAdded(): int
    {
        $changes = $this->diff ?? [];
        if (isset($changes['overtime_minutes'])) {
            return (int) $changes['overtime_minutes'][1] - (int) $changes['overtime_minutes'][0];
        }
        if (isset($changes['overtime_hours']) && $this->isPayrollLine()) {
            return (int) round(((float) $changes['overtime_hours'][1] - (float) $changes['overtime_hours'][0]) * 60);
        }

        return 0;
    }

    public static function fieldLabel(string $field): string
    {
        return match ($field) {
            'status' => __('Status'),
            'shift' => __('Shift'),
            'check_in' => __('Time in'),
            'check_out' => __('Time out'),
            'sessions' => __('Machine punches'),
            'overtime_minutes' => __('Overtime'),
            'source' => __('Entered by'),
            'note' => __('Note'),
            'overtime_hours' => __('Overtime hours'),
            'overtime_amount' => __('Overtime pay'),
            'late_absent_days' => __('Days absent for late'),
            'absence_deduction' => __('Absence cut'),
            'bonus' => __('Bonus'),
            'loan_deducted' => __('Loan instalment'),
            'other_deduction' => __('Other deduction'),
            'taken_from_foreman' => __('Already taken'),
            'net_pay' => __('Net pay'),
            'monthly_salary' => __('Monthly salary'),
            'office_staff' => __('Office staff (attendance not counted, full salary)'),
            'always_present' => __('Does not use the attendance machine'),
            'is_active' => __('Active'),
            'joined_on' => __('Joined on'),
            'left_on' => __('Left on'),
            'number' => __('Order no.'),
            'ordered_on' => __('Order date'),
            'book' => __('Book'),
            'copies' => __('Copies'),
            'forms' => __('Forms'),
            'wastage_percent' => __('Wastage'),
            'rims_needed' => __('Rims'),
            'paper' => __('Paper'),
            'party' => __('Party'),
            'mode' => __('Printing'),
            'printed_at' => __('Printed at'),
            'printing_rate' => __('Printing rate'),
            'buyer' => __('Buyer'),
            'due_on' => __('Due on'),
            'stage' => __('Stage'),
            'turned_back' => __('Turned back by the delete'),
            default => __(ucfirst(str_replace('_', ' ', $field))),
        };
    }

    /**
     * One stored value, in words.
     */
    public static function show(string $field, mixed $value): string
    {
        if ($value === null || $value === '' || $value === []) {
            return '—';
        }

        return match ($field) {
            'office_staff', 'always_present', 'is_active' => $value ? __('Yes') : __('No'),
            'monthly_salary' => 'Rs '.number_format((int) $value),
            'joined_on', 'left_on' => substr((string) $value, 0, 10),
            'status' => AttendanceStatus::tryFrom((string) $value)?->label() ?? (string) $value,
            'shift' => $value === Attendance::NightShift ? __('Night') : __('Day'),
            'check_in', 'check_out' => substr((string) $value, 0, 5),
            'overtime_minutes' => Attendance::hm((int) $value),
            'overtime_hours', 'late_absent_days' => InventoryItem::qty((float) $value),
            'overtime_amount', 'absence_deduction', 'bonus', 'loan_deducted', 'other_deduction', 'taken_from_foreman', 'net_pay' => 'Rs '.number_format((int) $value),
            'source' => $value === 'manual' ? __('Typed by hand') : ($value === 'device' ? __('From the machine') : (string) $value),
            'sessions' => static::sessionsText($value),
            default => is_scalar($value) ? (string) $value : json_encode($value),
        };
    }

    private static function sessionsText(mixed $value): string
    {
        $sessions = is_string($value) ? json_decode($value, true) : $value;
        if (! is_array($sessions)) {
            return (string) $value;
        }

        return collect($sessions)->map(fn ($s) => is_array($s) ? (($s[0] ?? null) ?: '?').'–'.(($s[1] ?? null) ?: '?') : (string) $s)->implode(', ') ?: '—';
    }
}
