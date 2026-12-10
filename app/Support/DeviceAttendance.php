<?php

namespace App\Support;

use App\Enums\AttendanceStatus;
use App\Models\Attendance;
use App\Models\AttendanceDevice;
use App\Models\AuditLog;
use App\Models\Designation;
use App\Models\DevicePunch;
use App\Models\DeviceUser;
use App\Models\Employee;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Turns what the ZKTeco machine sends (ADMS push) into attendance. People on the machine are matched to employees
 * by machine number (AC-No.) or by name; each shift day's punches pair up in order as ins and outs. Days
 * someone changed by hand are left alone.
 */
class DeviceAttendance
{
    /** A shift day's punches start an hour before its shift does: day 8 AM to 8 AM, night 8 PM to 8 PM. */
    private const WindowLead = [Attendance::DayShift => 60, Attendance::NightShift => 60];

    /**
     * ATTLOG lines: "PIN<TAB>YYYY-MM-DD HH:MM:SS<TAB>state<TAB>verify…". Returns how many lines were read.
     */
    public function recordPunches(AttendanceDevice $device, string $body): int
    {
        $count = 0;
        $days = [];

        foreach ($this->lines($body) as $line) {
            $parts = explode("\t", $line);
            $pin = trim($parts[0] ?? '');
            try {
                $at = Carbon::parse(trim($parts[1] ?? ''));
            } catch (\Throwable) {
                continue;
            }
            // Punches from when the machine's clock was wrong (year 2000, or in the future) are skipped.
            if ($pin === '' || ! isset($parts[1]) || $at->year < 2020 || $at->gt(now()->addDay())) {
                continue;
            }

            $count++;
            DevicePunch::query()->insertOrIgnore([
                'attendance_device_id' => $device->id, 'pin' => $pin, 'punched_at' => $at->format('Y-m-d H:i:s'),
                'state' => is_numeric($parts[2] ?? null) ? (int) $parts[2] : null,
                'verify' => is_numeric($parts[3] ?? null) ? (int) $parts[3] : null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $days[$pin][$at->copy()->subDay()->toDateString()] = true;
            $days[$pin][$at->toDateString()] = true;
            $days[$pin][$at->copy()->addDay()->toDateString()] = true;
        }

        foreach ($days as $pin => $dates) {
            if ($employee = $this->employeeFor($device, (string) $pin)) {
                ksort($dates);
                foreach (array_keys($dates) as $date) {
                    $this->syncDay($employee, $date);
                }
            }
        }

        return $count;
    }

    /**
     * The people registered on the machine. OPERLOG sends "USER PIN=1<TAB>Name=…" lines; USERINFO sends the same
     * without the "USER " prefix. Other lines (fingerprints, faces, admin actions) are skipped.
     */
    public function recordUsers(AttendanceDevice $device, string $body): int
    {
        $count = 0;
        foreach ($this->lines($body) as $line) {
            if (str_starts_with($line, 'USER ')) {
                $line = substr($line, 5);
            } elseif (! str_starts_with($line, 'PIN=')) {
                continue;
            }

            $fields = [];
            foreach (explode("\t", $line) as $pair) {
                [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
                $fields[trim($key)] = trim($value);
            }
            $pin = $fields['PIN'] ?? '';
            if ($pin === '') {
                continue;
            }

            $user = DeviceUser::query()->firstOrNew(['attendance_device_id' => $device->id, 'pin' => $pin]);
            $oldName = $user->name;
            $user->name = ($fields['Name'] ?? '') !== '' ? mb_substr($fields['Name'], 0, 120) : $user->name;
            $user->save();
            if ($oldName && $user->name !== $oldName && $user->employee && $user->employee->name === static::staffName($oldName)) {
                $user->employee->update(['name' => static::staffName($user->name)]);
            }
            // Everyone on the machine is on the staff list: a person not matched to anyone is added.
            if (! $this->employeeFor($device, $pin) && filled($user->name)) {
                $this->link($user, $this->newEmployee($user));
            }
            $count++;
        }

        return $count;
    }

    /**
     * The employee behind a machine user ID: the one linked on the Attendance machine page, else the employee
     * with that machine number, else one with the same name (who then gets the machine number saved).
     */
    public function employeeFor(AttendanceDevice $device, string $pin): ?Employee
    {
        $user = DeviceUser::query()->firstOrCreate(['attendance_device_id' => $device->id, 'pin' => $pin]);
        if ($user->employee_id && $user->employee) {
            return $user->employee;
        }

        $employee = Employee::query()->where('device_code', $pin)->first();
        if (! $employee && filled($user->name)) {
            $name = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $user->name)));
            $employee = Employee::query()->whereNull('device_code')->get()
                ->first(fn (Employee $e) => mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $e->name))) === $name);
        }
        if ($employee) {
            $this->link($user, $employee);
        }

        return $employee;
    }

    /**
     * A staff member for someone on the machine: their name and machine number, designation Worker and salary 0
     * until the rest is filled in on their page.
     */
    public function newEmployee(DeviceUser $user): Employee
    {
        $code = $user->pin;
        for ($n = 2; Employee::query()->where('code', $code)->exists(); $n++) {
            $code = 'M'.$user->pin.($n > 2 ? '-'.$n : '');
        }
        $designation = Designation::query()->whereRaw('LOWER(name) = ?', ['worker'])->value('name')
            ?? Designation::query()->create(['name' => 'Worker', 'is_active' => true])->name;

        return Employee::query()->create([
            'code' => $code,
            'device_code' => $user->pin,
            'name' => static::staffName((string) $user->name),
            'designation' => $designation,
            // A new worker joins the team of the foreman who leads most of the staff.
            'foreman_id' => Employee::query()->active()->where('is_foreman', true)->withCount('team')->orderByDesc('team_count')->value('id'),
            'monthly_salary' => 0,
            'is_active' => true,
            'notes' => __('Added from the attendance machine on :date; fill in salary and other details.', ['date' => today()->format('j M Y')]),
        ]);
    }

    /**
     * A machine name as a staff name: "ZEESHAN SHANI" -> "Zeeshan Shani".
     */
    public static function staffName(string $machineName): string
    {
        return mb_convert_case(mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $machineName))), MB_CASE_TITLE);
    }

    /**
     * Ties a person on the machine to an employee, and fills in every day they already punched.
     */
    public function link(DeviceUser $user, ?Employee $employee): void
    {
        if (! $employee && $user->employee_id) {
            Employee::query()->whereKey($user->employee_id)->where('device_code', $user->pin)->update(['device_code' => null]);
        }
        if ($employee) {
            Employee::query()->where('device_code', $user->pin)->whereKeyNot($employee->id)->update(['device_code' => null]);
            $employee->forceFill(['device_code' => $user->pin])->save();
        }
        $user->forceFill(['employee_id' => $employee?->id])->save();

        if ($employee) {
            DevicePunch::query()->where('pin', $user->pin)->selectRaw('DATE(punched_at) as day')->distinct()->pluck('day')
                ->each(fn ($day) => $this->syncDay($employee, (string) $day));
        }
    }

    /**
     * One employee's shift day from their punches, paired in order: in, out, in, out. Each pair is a sitting (e.g.
     * the night shift, then a day's work after it); the first In and last Out go on the sheet and overtime counts
     * every sitting. A day changed by hand on the day sheet is kept as it is. $kind is the shift to read the day
     * on; by default the person's shift.
     */
    public function syncDay(Employee $employee, string $date, ?string $kind = null): void
    {
        AuditLog::unlessSet('machine', fn () => $this->rebuildDay($employee, $date, $kind));
    }

    private function rebuildDay(Employee $employee, string $date, ?string $kind): void
    {
        if (blank($employee->device_code)) {
            return;
        }
        $day = Attendance::forDay($employee->id, $date);
        // A day already worked out keeps the shift it was worked on; a new day takes the person's shift now.
        $kind ??= $day->exists && $day->shift ? $day->shiftKind() : ($employee->shift === Attendance::NightShift ? Attendance::NightShift : Attendance::DayShift);
        $sessions = $this->sessions((string) $employee->device_code, Carbon::parse($date), $kind);

        if ($sessions === []) {
            // e.g. the next morning's punch turned out to close an overnight stay, not open a new day.
            if ($day->exists && $day->source === 'device') {
                $day->delete();
            }

            return;
        }

        $in = $sessions[0][0];
        $out = end($sessions)[1];

        // A day saved by hand keeps what was entered; punches only fill an In or Out left empty (e.g. the
        // clock-out arriving after the sheet was saved), and overtime follows a newly filled Out.
        if ($day->exists && $day->source === 'manual') {
            if (! $day->isPresent()) {
                return;
            }
            $punches = $this->dayPunches((string) $employee->device_code, Carbon::parse($date), $kind);
            $first = $punches->first();
            $last = $punches->count() > 1 ? $punches->last() : null;
            $fillOut = blank($day->check_out) && $last !== null;
            $day->fill(array_filter([
                'check_in' => blank($day->check_in) ? $first->format('H:i') : null,
                'check_out' => $fillOut ? $last->format('H:i') : null,
                'overtime_minutes' => $fillOut && ! $day->overtime_minutes
                    ? Attendance::overtimeFor($date, $day->check_in ?: $first->format('H:i'), $last->format('H:i'), $day->shiftKind()) : null,
            ], fn ($v) => $v !== null));
            if ($day->isDirty()) {
                $day->save();
            }

            return;
        }

        $asTimes = array_map(fn (array $s) => static::asTimes($s[0], $s[1]), $sessions);
        $day->fill([
            'status' => AttendanceStatus::Present,
            'shift' => $kind,
            'check_in' => $in?->format('H:i'),
            'check_out' => $out?->format('H:i'),
            'sessions' => $asTimes,
            'overtime_minutes' => Attendance::overtimeForSessions($date, $asTimes, $kind, $this->comesNextDay((string) $employee->device_code, Carbon::parse($date), $kind)),
            'source' => 'device',
        ])->save();
    }

    /**
     * The sittings of one shift day, each [in, out], with null for a punch that is missing.
     *
     * A shift day's punches run from 8 AM to 8 AM for the day shift and 8 PM to 8 PM for the night shift, so
     * working past midnight stays on the day it began. A second press within two minutes is the same punch. A
     * clock-in up to 2 hours before the shift (7:45 AM) opens that day when the day before already has its
     * clock-out. A punch the next morning is that day's clock-in, never a 24-hour clock-out: the day before is left
     * with no clock-out for the manager to enter. With one punch short, a first punch after the middle of the shift
     * is a clock-out with no clock-in; otherwise the last punch is a clock-in with no clock-out. One extra punch
     * among several is left out from between the first and the last.
     *
     * @return list<array{0: ?Carbon, 1: ?Carbon}>
     */
    public function sessions(string $pin, Carbon $day, string $kind): array
    {
        $punches = $this->dayPunches($pin, $day, $kind)->all();
        [$start, $end] = Attendance::shift($kind);

        $first = [];
        $last = [];
        if (count($punches) === 1) {
            $middle = $day->copy()->startOfDay()->addMinutes(intdiv($start + $end, 2));
            if ($punches[0]->gte($middle)) {
                $first = [[null, array_shift($punches)]];
            } else {
                $last = [[array_pop($punches), null]];
            }
        } elseif (count($punches) % 2 === 1) {
            // One extra punch among several (e.g. pressed again at lunch): the first In and last Out stay, and the
            // punch left out is the one between them that leaves the most time worked.
            $worked = function (array $list): int {
                $total = 0;
                foreach (array_chunk($list, 2) as [$in, $out]) {
                    $total += (int) $in->diffInSeconds($out);
                }

                return $total;
            };
            $best = null;
            for ($skip = 1; $skip < count($punches) - 1; $skip++) {
                $list = array_values(array_diff_key($punches, [$skip => true]));
                if ($best === null || $worked($list) > $worked($best)) {
                    $best = $list;
                }
            }
            $punches = $best;
        }

        return array_merge($first, array_map(fn (array $pair) => [$pair[0], $pair[1]], array_chunk($punches, 2)), $last);
    }

    /**
     * One sitting as times: [in, out], with a third number when the Out is a whole day or more later than the
     * clock shows (in at 9:04 AM Sunday, out at 9:05 AM Monday).
     *
     * @return array{0: ?string, 1: ?string, 2?: int}
     */
    public static function asTimes(?Carbon $in, ?Carbon $out): array
    {
        $times = [$in?->format('H:i'), $out?->format('H:i')];
        if ($in && $out) {
            $days = (int) $in->copy()->startOfDay()->diffInDays($out->copy()->startOfDay());
            $extra = $days - ($out->format('H:i') <= $in->format('H:i') ? 1 : 0);
            if ($extra > 0) {
                $times[] = $extra;
            }
        }

        return $times;
    }

    /**
     * Whether the person came in for the next shift (by 3 hours after it starts): only then do the hours slept
     * before it count.
     */
    public function comesNextDay(string $pin, Carbon $day, string $kind): bool
    {
        [$start] = Attendance::shift($kind);
        $next = $day->copy()->addDay();
        $first = $this->dayPunches($pin, $next, $kind)->first();

        return $first !== null && $first->lte($next->copy()->startOfDay()->addMinutes($start + 180));
    }

    /**
     * @return Collection<int, Carbon>
     */
    private function dayPunches(string $pin, Carbon $day, string $kind): Collection
    {
        [$start, , $lateGrace] = Attendance::shift($kind);
        $window = fn (Carbon $d) => $this->windowPunches($pin, $d, $kind);
        $odd = fn (Collection $punches) => $punches->count() % 2 === 1;
        $startOf = fn (Carbon $d) => $d->copy()->startOfDay()->addMinutes($start);
        // After a 24-hour duty (every 15 days on the Sunday the shifts swap, the day staff work the day and the
        // night and go home the next morning), the next morning's punch is the clock-out: the day before is one
        // punch short, the punch is by the shift start, and nothing follows it for 10 hours. Otherwise it is that
        // day's clock-in and the day before is left with no clock-out.
        $closesDayBefore = function (Carbon $d) use ($window, $odd, $startOf, $lateGrace, $pin): bool {
            $first = $window($d)->first();
            if (! $first || ! $odd($window($d->copy()->subDay())) || $first->gt($startOf($d)->addMinutes($lateGrace))) {
                return false;
            }
            $after = DevicePunch::query()->where('pin', $pin)->where('punched_at', '>', $first->copy()->addMinutes(2)->format('Y-m-d H:i:s'))
                ->orderBy('punched_at')->value('punched_at');

            return $after === null || $first->diffInMinutes(Carbon::parse($after)) >= 600;
        };
        // An early clock-in, up to 2 hours before the next shift, opens the next day when both days are one
        // punch short (in at 7:45 AM for 9 AM, or 7:30 PM for 9 PM). A 5 AM punch is an overnight clock-out.
        $opensNextDay = fn (Carbon $d) => $odd($window($d)) && $odd($window($d->copy()->addDay()))
            && $window($d)->last()->gte($startOf($d->copy()->addDay())->subMinutes(120));

        $yesterday = $day->copy()->subDay();
        // The day the shift changes (the swap Sunday) is not joined to the days before it: a punch is only handed
        // across to the day before when that day was worked on the same shift.
        $employeeId = Employee::query()->where('device_code', $pin)->value('id');
        $shiftBefore = $employeeId ? Attendance::query()->where('employee_id', $employeeId)->whereDate('date', '<', $day->toDateString())
            ->orderByDesc('date')->value('shift') : null;
        $sameShiftBefore = $shiftBefore === null || $shiftBefore === $kind;
        $own = $window($day)->values();
        if ($sameShiftBefore && $closesDayBefore($day)) {
            $own = $own->slice(1)->values();
        }
        if ($opensNextDay($day) && $own->isNotEmpty()) {
            $own = $own->slice(0, -1)->values();
        }
        if ($sameShiftBefore && $opensNextDay($yesterday)) {
            $own->prepend($window($yesterday)->last());
        }
        // A punch the day before already ended on (e.g. a night shift's morning clock-out the day the shifts
        // swap) is not used again.
        $usedUntil = $employeeId ? $this->lastOut(Attendance::forDay($employeeId, $yesterday->toDateString()), $yesterday) : null;
        $own = $own->filter(fn (Carbon $at) => $usedUntil === null || $at->gt($usedUntil->copy()->addMinutes(2)))->values();
        // Only a day that was worked takes the next morning's punch as its clock-out.
        if ($own->isNotEmpty() && $closesDayBefore($day->copy()->addDay())) {
            $own->push($window($day->copy()->addDay())->first());
        }

        return $own->sort()->values();
    }

    /**
     * When a worked-out day's last clock-out happened, walking its times in order from the morning of the day.
     */
    private function lastOut(Attendance $attendance, Carbon $date): ?Carbon
    {
        if (! $attendance->exists || $attendance->source !== 'device' || empty($attendance->sessions)) {
            return null;
        }
        $cursor = $date->copy()->startOfDay();
        $last = null;
        foreach ($attendance->sessions as $session) {
            foreach ([0, 1] as $i) {
                if (blank($session[$i] ?? null)) {
                    continue;
                }
                [$h, $m] = array_map('intval', explode(':', (string) $session[$i]));
                $at = $cursor->copy()->setTime($h, $m);
                if ($at->lt($cursor)) {
                    $at->addDay();
                }
                if ($i === 1) {
                    $at->addDays((int) ($session[2] ?? 0));
                    $last = $at->copy();
                }
                $cursor = $at;
            }
        }

        return $last;
    }

    /**
     * @return Collection<int, Carbon>
     */
    private function windowPunches(string $pin, Carbon $day, string $kind): Collection
    {
        [$start] = Attendance::shift($kind);
        $from = $day->copy()->startOfDay()->addMinutes($start - self::WindowLead[$kind]);

        return DevicePunch::query()->where('pin', $pin)
            ->whereBetween('punched_at', [$from->format('Y-m-d H:i:s'), $from->copy()->addDay()->subSecond()->format('Y-m-d H:i:s')])
            ->orderBy('punched_at')->pluck('punched_at')
            ->reduce(fn (Collection $kept, Carbon $at) => $kept->isNotEmpty() && $kept->last()->diffInSeconds($at) < 120 ? $kept : $kept->push($at), collect());
    }

    /**
     * @return list<string>
     */
    private function lines(string $body): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $body) ?: []), fn ($l) => $l !== ''));
    }
}
