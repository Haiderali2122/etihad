<?php

namespace Tests\Feature;

use App\Enums\AttendanceStatus;
use App\Models\Attendance;
use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The salaries sheet shows each person's late time for the month; the manager types how many days to mark absent
 * for it, and those days come off the pay at the day's rate. Recalculating keeps the days typed.
 */
class LateAbsentDaysTest extends TestCase
{
    use RefreshDatabase;

    public function test_days_marked_absent_for_late_come_off_the_pay(): void
    {
        $owner = User::factory()->owner()->create();
        $employee = Employee::factory()->create(['name' => 'Bilal', 'monthly_salary' => 30000, 'joined_on' => null, 'shift' => 'day']);
        foreach (['2026-11-17', '2026-11-18'] as $date) {
            Attendance::create(['employee_id' => $employee->id, 'date' => $date, 'status' => AttendanceStatus::Present, 'shift' => 'day',
                'check_in' => '10:00', 'check_out' => '17:00', 'source' => 'manual']);
        }

        // A day with a clock-out but no clock-in is a missed punch.
        Attendance::create(['employee_id' => $employee->id, 'date' => '2026-11-19', 'status' => AttendanceStatus::Present, 'shift' => 'day',
            'check_in' => null, 'check_out' => '17:00', 'source' => 'device']);

        $this->actingAs($owner)->post(route('payroll.store'), ['month' => '2026-11'])->assertSessionHasNoErrors();
        $run = PayrollRun::query()->sole();
        $line = $run->lines()->where('employee_id', $employee->id)->sole();
        $this->assertSame(120, $line->late_minutes);
        $this->assertSame(1, $line->missing_punches);
        $netBefore = (int) $line->net_pay;

        $this->actingAs($owner)->get(route('payroll.show', $run))->assertOk()
            ->assertSee('2h 00m')->assertSee('1 missed punch')->assertSee(route('payroll.short-shift', $run).'#line-'.$line->id, false);

        // The short shifts page lists each late day, opening that day's attendance, and takes the days absent.
        $this->actingAs($owner)->get(route('payroll.short-shift', $run))->assertOk()
            ->assertSee('Bilal')->assertSee('id="line-'.$line->id.'"', false)->assertSee('data-field="late_absent_days"', false)
            ->assertSee(route('attendance.day', ['date' => '2026-11-17']).'#emp-'.$employee->id, false)->assertSee('No clock-in');
        $this->actingAs($owner)->putJson(route('payroll.time.adjust', $run), ['line' => $line->id, 'late_absent_days' => 1.5])
            ->assertOk()->assertJson(['cut' => 1500, 'net' => $netBefore - 1500]);

        $line->refresh();
        $this->assertSame(1.5, $line->late_absent_days);
        $this->assertSame(1500, $line->lateDeduction());
        $this->assertSame($netBefore - 1500, (int) $line->net_pay);

        $this->actingAs($owner)->post(route('payroll.recalculate', $run))->assertSessionHasNoErrors();
        $this->assertSame(1.5, $line->fresh()->late_absent_days, 'Recalculating keeps the days typed.');
        $this->assertSame($netBefore - 1500, (int) $line->fresh()->net_pay);

        $this->actingAs($owner)->get(route('payroll.slips', $run))->assertOk()->assertSee('Absent for late')->assertSee('1,500');
    }
}
