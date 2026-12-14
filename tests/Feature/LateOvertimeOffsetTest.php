<?php

namespace Tests\Feature;

use App\Enums\AttendanceStatus;
use App\Models\Attendance;
use App\Models\Employee;
use App\Models\Setting;
use App\Models\User;
use App\Support\PayrollCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Coming late is made up by staying on after the shift (and the other way round), and overtime is paid in whole
 * hours: 40 minutes or more past an hour makes another hour.
 */
class LateOvertimeOffsetTest extends TestCase
{
    use RefreshDatabase;

    private function day(Employee $employee, string $date, string $in, int $overtime): Attendance
    {
        return Attendance::create(['employee_id' => $employee->id, 'date' => $date, 'status' => AttendanceStatus::Present, 'shift' => 'day',
            'check_in' => $in, 'check_out' => '18:00', 'overtime_minutes' => $overtime, 'source' => 'manual']);
    }

    public function test_overtime_is_whole_hours_and_40_minutes_or_more_makes_an_hour(): void
    {
        $this->assertSame(0, Attendance::wholeHours(39));
        $this->assertSame(60, Attendance::wholeHours(40));
        $this->assertSame(60, Attendance::wholeHours(99));
        $this->assertSame(120, Attendance::wholeHours(100));
        $this->assertSame(120, Attendance::wholeHours(105));
    }

    public function test_late_arrival_and_staying_on_cancel_out(): void
    {
        $employee = Employee::factory()->create(['monthly_salary' => 30000, 'joined_on' => null, 'shift' => 'day']);

        // 40 minutes late, stayed 57 minutes: the late time is made up and 17 minutes is no overtime.
        $even = $this->day($employee, '2026-11-17', '09:40', 57);
        $this->assertSame(40, $even->lateMinutes());
        $this->assertSame(0, $even->lateAfterOvertime());
        $this->assertSame(0, $even->paidOvertimeMinutes());

        // 40 minutes late, stayed 1h 30m: 50 minutes left over, which is an hour.
        $this->assertSame(60, $this->day($employee, '2026-11-18', '09:40', 90)->paidOvertimeMinutes());

        // Two hours late, stayed 1 hour: an hour of late time is still counted, no overtime.
        $short = $this->day($employee, '2026-11-19', '11:00', 60);
        $this->assertSame(60, $short->lateAfterOvertime());
        $this->assertSame(0, $short->paidOvertimeMinutes());

        // On time, stayed 2h 50m: 3 hours.
        $this->assertSame(180, $this->day($employee, '2026-11-20', '09:00', 170)->paidOvertimeMinutes());

        $line = app(PayrollCalculator::class)->calculate($employee, Carbon::parse('2026-11-01'), Setting::payrollRules());
        $this->assertSame(4.0, (float) $line->overtime_hours, '0 + 1 + 0 + 3 whole hours');
        $this->assertSame(60, $line->late_minutes, 'Only the late time overtime did not make up for');
    }

    public function test_the_attendance_pages_show_each_day_with_late_made_up_and_overtime_in_whole_hours(): void
    {
        $owner = User::factory()->owner()->create();
        $employee = Employee::factory()->create(['name' => 'Bilal', 'monthly_salary' => 30000, 'joined_on' => null, 'shift' => 'day']);
        // 40 minutes late, stayed 1h 30m: 50 minutes left, paid as 1 hour; nothing late.
        $this->day($employee, '2026-12-03', '09:40', 90);

        $this->actingAs($owner)->get(route('attendance.day', ['date' => '2026-12-03']))->assertOk()
            ->assertSee('name="rows['.$employee->id.'][overtime_hours]" value="1"', false)->assertSee('Stayed 1h 30m')
            ->assertSee('Came 40m late, made up')->assertSee('data-late="0" data-ot="1"', false);

        $this->actingAs($owner)->get(route('attendance.index', ['month' => '2026-12']))->assertOk()
            ->assertSee('3: Present · 09:40–18:00 · OT 1h 00m', false)->assertDontSee('late 40m');
    }

    public function test_the_overtime_box_saves_paid_hours_keeping_the_time_stayed_while_it_matches(): void
    {
        $owner = User::factory()->owner()->create();
        $employee = Employee::factory()->create(['monthly_salary' => 30000, 'joined_on' => null, 'shift' => 'day']);
        $day = $this->day($employee, '2026-12-03', '09:40', 90);
        $save = fn (array $row) => $this->actingAs($owner)->put(route('attendance.save-day'), ['date' => '2026-12-03',
            'rows' => [$employee->id => ['status' => 'present', 'check_in' => '09:40', 'check_out' => '18:00', 'stayed_minutes' => 90] + $row]]);

        // Saved as shown (1 hour): the 1h 30m stayed is kept.
        $save(['overtime_hours' => 1])->assertSessionHasNoErrors();
        $this->assertSame(90, $day->fresh()->overtime_minutes);

        // 3 hours typed over it: 3 hours are paid and the 40 minutes late is made up.
        $save(['overtime_hours' => 3])->assertSessionHasNoErrors();
        $this->assertSame(180, $day->fresh()->paidOvertimeMinutes());
        $this->assertSame(0, $day->fresh()->lateAfterOvertime());

        // Whole hours only.
        $save(['overtime_hours' => 1.5])->assertSessionHasErrors("rows.{$employee->id}.overtime_hours");
    }
}
