<?php

namespace App\Models;

use App\Enums\AttendanceStatus;
use App\Models\Concerns\RecordsChanges;
use Database\Factories\AttendanceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One employee's attendance for one day, entered by hand or imported from the biometric device.
 */
#[Fillable(['employee_id', 'date', 'status', 'shift', 'check_in', 'check_out', 'sessions', 'overtime_minutes', 'source', 'note'])]
class Attendance extends Model
{
    /** @use HasFactory<AttendanceFactory> */
    use HasFactory;

    use RecordsChanges;

    /**
     * Every change to these is kept in the audit log.
     *
     * @return list<string>
     */
    public function auditFields(): array
    {
        return ['status', 'shift', 'check_in', 'check_out', 'sessions', 'overtime_minutes', 'source', 'note'];
    }

    protected function auditDate(): ?string
    {
        return $this->date?->toDateString() ?? (string) ($this->getRawOriginal('date') ?: null);
    }

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'status' => AttendanceStatus::class,
            'overtime_minutes' => 'integer',
            'sessions' => 'array',
        ];
    }

    /**
     * Office staff get no overtime, however late they stay.
     */
    protected static function booted(): void
    {
        static::saving(function (Attendance $attendance): void {
            if ($attendance->overtime_minutes && Employee::query()->whereKey($attendance->employee_id)->value('office_staff')) {
                $attendance->overtime_minutes = 0;
            }
        });
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public const DayShift = 'day';

    public const NightShift = 'night';

    /** Overtime allowance for staying until the next shift starts (sleep hours). */
    public const StayOverAllowance = 240;

    /**
     * A shift and its graces, in minutes from the shift day's midnight: [start, end, late grace, early grace,
     * overtime grace]. The night shift's end is the next morning (e.g. 21:00 to 29:00 = 5 AM).
     *
     * @return array{0: int, 1: int, 2: int, 3: int, 4: int}
     */
    public static function shift(string $kind = self::DayShift): array
    {
        return once(function () use ($kind): array {
            $rules = Setting::payrollRules();
            $night = $kind === self::NightShift;
            $start = static::minutesOf($night ? $rules['night_start'] : $rules['shift_start']) ?? ($night ? 1260 : 540);
            $end = static::minutesOf($night ? $rules['night_end'] : $rules['shift_end']) ?? ($night ? 300 : 1020);
            if ($end <= $start) {
                $end += 1440;
            }

            return [$start, $end, max(0, (int) $rules['late_grace']), max(0, (int) $rules['early_grace']), max(0, (int) $rules['overtime_grace'])];
        });
    }

    public static function minutesOf(?string $time): ?int
    {
        if (! $time || ! preg_match('/^(\d{1,2}):(\d{2})/', $time, $m)) {
            return null;
        }

        return (int) $m[1] * 60 + (int) $m[2];
    }

    /**
     * In and out on the shift's clock: a night-shift time after midnight is the next day (+24h), and an Out not
     * after the In is the next day too (in at 9 AM, out at 9 AM = out the next morning).
     *
     * @return array{0: ?int, 1: ?int}
     */
    public static function window(?string $in, ?string $out, string $kind = self::DayShift): array
    {
        [$start] = static::shift($kind);
        $i = static::minutesOf($in);
        if ($i !== null && $i < $start - 720) {
            $i += 1440;
        }
        $o = static::minutesOf($out);
        if ($o !== null) {
            $ref = $i ?? $start;
            while ($o <= $ref) {
                $o += 1440;
            }
        }

        return [$i, $o];
    }

    /**
     * Within the grace it does not count; past it, the whole time counts (late 9:25 = 25 minutes, not 5).
     */
    public static function beyondGrace(int $minutes, int $grace): int
    {
        return $minutes > $grace ? $minutes : 0;
    }

    /**
     * Overtime for a day with one In and Out.
     */
    public static function overtimeFor(string $date, ?string $in, ?string $out, string $kind = self::DayShift, bool $comesNextDay = true): int
    {
        return static::overtimeForSessions($date, [[$in, $out]], $kind, $comesNextDay);
    }

    /**
     * Overtime for a shift day worked in one or more sittings, e.g. the night shift, then a day's work after it.
     * Sunday is the paid holiday, so all of Sunday's work is overtime. Other days: all time after the shift ends
     * (past the grace). The 4 hours before the next shift count as sleep: always when staying until it starts
     * (in at 9 AM, out at 9 AM = 16 hours + 4), and when leaving within those 4 hours only if the person comes in
     * for that next shift (in at 9 AM, out at 5 AM, back at 9 AM = 12 hours + 4). No sleep is added on Sunday, when
     * the shifts swap and there is time to rest, nor when the overtime is already 24 hours.
     *
     * @param  list<array{0: ?string, 1: ?string, 2?: int}>  $sessions  each [in, out] as H:i, null for a missing
     *                                                                  punch, and whole days the Out is later
     */
    public static function overtimeForSessions(string $date, array $sessions, string $kind = self::DayShift, bool $comesNextDay = true): int
    {
        [$start, $end, , , $grace] = static::shift($kind);
        $worked = 0;
        $after = 0;
        $lastOut = null;
        foreach ($sessions as $session) {
            [$in, $out] = $session;
            if ($out === null) {
                continue;
            }
            [$i, $o] = static::window($in, $out, $kind);
            $o += 1440 * (int) ($session[2] ?? 0);
            // Each sitting comes after the one before it on the shift's clock.
            while ($lastOut !== null && ($i ?? $o) < $lastOut) {
                $i = $i === null ? null : $i + 1440;
                $o += 1440;
            }
            $worked += $i !== null ? $o - $i : 0;
            $after += max(0, $o - max($i ?? $end, $end));
            $lastOut = $o;
        }
        if ($lastOut === null) {
            return 0;
        }
        if (Carbon::parse($date)->isSunday()) {
            return $worked;
        }

        $overtime = static::beyondGrace($after, $grace);
        if (static::wholeHours($overtime) >= 1440) {
            return $overtime;
        }

        $nextStart = $start + 1440;
        $sleep = $lastOut >= $nextStart - $grace || ($comesNextDay && $lastOut >= $nextStart - static::StayOverAllowance - $grace)
            ? static::StayOverAllowance : 0;

        return $overtime + $sleep;
    }

    /**
     * Overtime on a working day shift for a given Out (used where only the Out is known).
     */
    public static function overtimeAfterShift(?string $checkOut): int
    {
        return static::overtimeFor('2001-01-01', null, $checkOut);
    }

    public function isPresent(): bool
    {
        return $this->status === AttendanceStatus::Present;
    }

    public function shiftKind(): string
    {
        return $this->shift === self::NightShift ? self::NightShift : self::DayShift;
    }

    /**
     * Late minutes: up to 20 minutes past the shift start is on time; after that the whole time counts. Not on
     * Sunday, the holiday.
     */
    public function lateMinutes(): int
    {
        if (! $this->isPresent() || $this->date?->isSunday()) {
            return 0;
        }
        [$i] = static::window($this->check_in, null, $this->shiftKind());
        [$start, , $grace] = static::shift($this->shiftKind());

        return $i !== null ? static::beyondGrace(max(0, $i - $start), $grace) : 0;
    }

    /**
     * Overtime paid for the day: staying on first makes up for coming late, then what is left counts in whole
     * hours, and 40 minutes or more over an hour makes another hour (1h 39m is 1 hour, 1h 40m is 2).
     */
    public function paidOvertimeMinutes(): int
    {
        return static::wholeHours(max(0, (int) $this->overtime_minutes - $this->lateMinutes()));
    }

    /**
     * Late time still counted after the day's overtime has made up for it.
     */
    public function lateAfterOvertime(): int
    {
        return max(0, $this->lateMinutes() - (int) $this->overtime_minutes);
    }

    /**
     * Minutes rounded to whole hours: 40 minutes or more past an hour counts as the next hour.
     */
    public static function wholeHours(int $minutes): int
    {
        return (intdiv($minutes, 60) + ($minutes % 60 >= 40 ? 1 : 0)) * 60;
    }

    /**
     * Early minutes: leaving within 15 minutes of the shift end is not early; before that the whole time counts.
     */
    public function earlyMinutes(): int
    {
        if (! $this->isPresent() || $this->date?->isSunday()) {
            return 0;
        }
        $o = $this->onClock()[0];
        [, $end, , $grace] = static::shift($this->shiftKind());

        return $o !== null ? static::beyondGrace(max(0, $end - $o), $grace) : 0;
    }

    /**
     * Minutes between In and Out on the shift's clock.
     */
    public function workedMinutes(): int
    {
        return $this->onClock()[1];
    }

    /**
     * The last Out on the shift's clock and the minutes worked, from the machine's sittings when there are any.
     *
     * @return array{0: ?int, 1: int}
     */
    private function onClock(): array
    {
        if (filled($this->sessions)) {
            $total = 0;
            $lastOut = null;
            foreach ($this->sessions as $session) {
                [$i, $o] = static::window($session[0], $session[1], $this->shiftKind());
                if ($o === null) {
                    continue;
                }
                $o += 1440 * (int) ($session[2] ?? 0);
                while ($lastOut !== null && ($i ?? $o) < $lastOut) {
                    $i = $i === null ? null : $i + 1440;
                    $o += 1440;
                }
                $total += $i !== null ? $o - $i : 0;
                $lastOut = $o;
            }

            return [$lastOut, $total];
        }
        [$i, $o] = static::window($this->check_in, $this->check_out, $this->shiftKind());

        return [$o, $i !== null && $o !== null ? max(0, $o - $i) : 0];
    }

    /**
     * Present with a clock-out but no clock-in on the machine.
     */
    public function missingIn(): bool
    {
        return $this->isPresent() && blank($this->check_in) && filled($this->check_out);
    }

    /**
     * Present with a clock-in but no clock-out, once the day is over.
     */
    public function missingOut(): bool
    {
        return $this->isPresent() && filled($this->check_in) && blank($this->check_out) && $this->date?->lt(today());
    }

    /**
     * "1h 05m", "45m", or "—" for none.
     */
    public static function hm(int $minutes): string
    {
        if ($minutes <= 0) {
            return '—';
        }

        return $minutes >= 60 ? intdiv($minutes, 60).'h '.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT).'m' : $minutes.'m';
    }

    /**
     * The colour the day shows in: absent, late, overtime or present.
     */
    public function tone(): ?string
    {
        return match (true) {
            $this->status === AttendanceStatus::Absent => 'absent',
            ! $this->isPresent() => null,
            $this->lateAfterOvertime() > 0 => 'late',
            $this->paidOvertimeMinutes() > 0 => 'overtime',
            default => 'present',
        };
    }

    /**
     * The employee's record for a day, or a new unsaved one. Dates are stored with a time part, so match on the day.
     */
    public static function forDay(int $employeeId, string $date): self
    {
        return static::query()->where('employee_id', $employeeId)->whereDate('date', $date)->first()
            ?? new static(['employee_id' => $employeeId, 'date' => $date]);
    }
}
