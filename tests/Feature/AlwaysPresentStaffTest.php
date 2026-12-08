<?php

namespace Tests\Feature;

use App\Enums\AttendanceStatus;
use App\Models\Attendance;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\Setting;
use App\Models\User;
use App\Support\PayrollCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Staff who never punch on the attendance machine (e.g. a foreman) are present on every working day with no mark,
 * even when unmarked days count as absent for everyone else. A day marked absent still counts as absent.
 */
class AlwaysPresentStaffTest extends TestCase
{
    use RefreshDatabase;

    public function test_unmarked_days_are_paid_for_staff_who_do_not_use_the_machine(): void
    {
        $rules = ['unmarked_as' => 'absent'] + Setting::payrollRules();
        $month = Carbon::parse('2026-11-01');
        $foreman = Employee::factory()->create(['monthly_salary' => 30000, 'is_foreman' => true, 'always_present' => true, 'joined_on' => null]);
        $worker = Employee::factory()->create(['monthly_salary' => 30000, 'joined_on' => null]);
        Attendance::create(['employee_id' => $foreman->id, 'date' => '2026-11-10', 'status' => AttendanceStatus::Absent, 'source' => 'manual']);

        $calculator = app(PayrollCalculator::class);
        $foremanLine = $calculator->calculate($foreman, $month, $rules);
        $workerLine = $calculator->calculate($worker, $month, $rules);

        $this->assertSame(1, (int) $foremanLine->absent_days, 'Only the day marked absent.');
        $this->assertSame(1000, (int) $foremanLine->absence_deduction);
        $this->assertSame(30, (int) $workerLine->absent_days);
    }

    public function test_a_sunday_at_the_start_of_the_month_is_paid_when_the_month_before_has_no_attendance(): void
    {
        $rules = ['unmarked_as' => 'absent'] + Setting::payrollRules();
        $worker = Employee::factory()->create(['monthly_salary' => 30000, 'joined_on' => null]);
        // 1 November 2026 is a Sunday; nothing is kept for October. Every working day of November is present.
        for ($day = Carbon::parse('2026-11-01'); $day->month === 11; $day->addDay()) {
            if (! $day->isSunday()) {
                Attendance::create(['employee_id' => $worker->id, 'date' => $day->toDateString(), 'status' => AttendanceStatus::Present, 'source' => 'manual']);
            }
        }

        $line = app(PayrollCalculator::class)->calculate($worker, Carbon::parse('2026-11-01'), $rules);

        $this->assertSame(0, (int) $line->absent_days, 'The 31 October Saturday has no mark but is not in November.');
        $this->assertSame(0, (int) $line->absence_deduction);
    }

    public function test_the_choice_is_saved_on_the_staff_form(): void
    {
        $owner = User::factory()->owner()->create();
        Designation::factory()->create(['name' => 'Foreman']);
        $employee = Employee::factory()->create(['is_foreman' => true, 'designation' => 'Foreman']);

        $this->actingAs($owner)->get(route('employees.edit', $employee))->assertOk()->assertSee('name="always_present"', false);
        $this->actingAs($owner)->put(route('employees.update', $employee), [
            ...$employee->only(['code', 'name', 'designation', 'shift', 'monthly_salary']), 'is_foreman' => '1', 'is_active' => '1', 'always_present' => '1',
        ])->assertSessionHasNoErrors();

        $this->assertTrue($employee->fresh()->always_present);
    }
}
