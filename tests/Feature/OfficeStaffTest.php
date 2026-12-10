<?php

namespace Tests\Feature;

use App\Enums\AttendanceStatus;
use App\Models\Attendance;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\Setting;
use App\Models\User;
use App\Support\PayrollCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Office staff get no overtime and no early leaving, however late they stay or early they go. The salaries sheet
 * shows the days paid with Sundays included, not just the days present.
 */
class OfficeStaffTest extends TestCase
{
    use RefreshDatabase;

    public function test_office_staff_get_no_overtime_and_no_early_leaving(): void
    {
        $owner = User::factory()->owner()->create();
        $office = Employee::factory()->create(['name' => 'Zeeshan', 'monthly_salary' => 30000, 'office_staff' => true, 'joined_on' => null]);
        $worker = Employee::factory()->create(['name' => 'Bilal', 'monthly_salary' => 30000, 'joined_on' => null]);
        foreach ([$office, $worker] as $employee) {
            Attendance::create(['employee_id' => $employee->id, 'date' => '2026-11-17', 'status' => AttendanceStatus::Present, 'shift' => 'day',
                'check_in' => '09:00', 'check_out' => '22:00', 'overtime_minutes' => 240, 'source' => 'manual']);
            Attendance::create(['employee_id' => $employee->id, 'date' => '2026-11-18', 'status' => AttendanceStatus::Present, 'shift' => 'day',
                'check_in' => '09:00', 'check_out' => '15:00', 'source' => 'manual']);
        }

        $this->assertSame(0, Attendance::query()->where('employee_id', $office->id)->sum('overtime_minutes'));
        $this->assertSame(240, (int) Attendance::query()->where('employee_id', $worker->id)->sum('overtime_minutes'));

        $rules = Setting::payrollRules();
        $this->assertSame(0.0, (float) app(PayrollCalculator::class)->calculate($office, Carbon::parse('2026-11-01'), $rules)->overtime_hours);
        $this->assertSame(4.0, (float) app(PayrollCalculator::class)->calculate($worker, Carbon::parse('2026-11-01'), $rules)->overtime_hours);

        $this->actingAs($owner)->get(route('attendance.day', ['date' => '2026-11-18']))->assertOk()
            ->assertDontSee('name="rows['.$office->id.'][overtime_hours]"', false)
            ->assertSee('name="rows['.$worker->id.'][overtime_hours]"', false)
            ->assertSee('data-office="1"', false);
    }

    public function test_office_staff_are_paid_in_full_whatever_their_attendance(): void
    {
        $office = Employee::factory()->create(['name' => 'Asif Dafter', 'monthly_salary' => 30000, 'office_staff' => true, 'joined_on' => null]);
        Attendance::create(['employee_id' => $office->id, 'date' => '2026-11-17', 'status' => AttendanceStatus::Absent, 'shift' => 'day', 'source' => 'manual']);
        Attendance::create(['employee_id' => $office->id, 'date' => '2026-11-18', 'status' => AttendanceStatus::Present, 'shift' => 'day',
            'check_in' => '11:30', 'check_out' => null, 'source' => 'device']);

        $line = app(PayrollCalculator::class)->calculate($office, Carbon::parse('2026-11-01'), array_merge(Setting::payrollRules(), ['unmarked_as' => 'absent']));

        $this->assertSame(0, (int) $line->absence_deduction, 'No day is cut, marked absent or unmarked.');
        $this->assertSame(0.0, (float) $line->absent_days);
        $this->assertSame(0, $line->late_minutes);
        $this->assertSame(0, $line->missing_punches);
        $this->assertSame(30000, (int) $line->net_pay);
    }

    public function test_office_staff_show_as_not_counted_on_the_sheet_and_are_found_on_the_time_pages(): void
    {
        $owner = User::factory()->owner()->create();
        $office = Employee::factory()->create(['name' => 'Zeeshan Shani', 'monthly_salary' => 30000, 'office_staff' => true, 'joined_on' => null]);
        Attendance::create(['employee_id' => $office->id, 'date' => '2026-11-18', 'status' => AttendanceStatus::Present, 'shift' => 'day',
            'check_in' => '11:30', 'check_out' => null, 'source' => 'device']);

        $this->actingAs($owner)->post(route('payroll.store'), ['month' => '2026-11'])->assertSessionHasNoErrors();
        $run = PayrollRun::query()->sole();
        // A line saved before the office-staff rule still holds missed punches: the sheet must not show them.
        $run->lines()->update(['missing_punches' => 5]);

        $this->actingAs($owner)->get(route('payroll.show', $run))->assertOk()
            ->assertDontSee('Open the short shifts')
            ->assertDontSee('5 missed punches');

        foreach (['payroll.short-shift', 'payroll.overtime'] as $page) {
            $this->actingAs($owner)->get(route($page, $run))->assertOk()
                ->assertSee('Zeeshan Shani')
                ->assertSee('Office staff — attendance not counted, paid in full');
        }
    }

    public function test_the_salaries_sheet_counts_sundays_in_the_days_paid(): void
    {
        $owner = User::factory()->owner()->create();
        $employee = Employee::factory()->create(['monthly_salary' => 30000, 'joined_on' => null]);
        // November 2026: 25 working days and 5 Sundays; present on all working days but one.
        for ($day = Carbon::parse('2026-11-01'); $day->month === 11; $day->addDay()) {
            if (! $day->isSunday() && $day->day !== 10) {
                Attendance::create(['employee_id' => $employee->id, 'date' => $day->toDateString(), 'status' => AttendanceStatus::Present, 'source' => 'manual']);
            }
        }
        Attendance::create(['employee_id' => $employee->id, 'date' => '2026-11-10', 'status' => AttendanceStatus::Absent, 'source' => 'manual']);

        $this->actingAs($owner)->post(route('payroll.store'), ['month' => '2026-11'])->assertSessionHasNoErrors();
        $run = PayrollRun::query()->sole();

        $this->actingAs($owner)->get(route('payroll.show', $run))->assertOk()
            ->assertSeeInOrder(['<b>29</b>', 'incl. Sundays', '24 present', '29,000'], false);
    }

    public function test_the_choice_is_saved_on_the_staff_form(): void
    {
        $owner = User::factory()->owner()->create();
        Designation::factory()->create(['name' => 'Office']);
        $employee = Employee::factory()->create(['designation' => 'Office']);

        $this->actingAs($owner)->get(route('employees.edit', $employee))->assertOk()->assertSee('name="office_staff"', false);
        $this->actingAs($owner)->put(route('employees.update', $employee), [
            ...$employee->only(['code', 'name', 'designation', 'shift', 'monthly_salary']), 'is_active' => '1', 'office_staff' => '1',
        ])->assertSessionHasNoErrors();

        $this->assertTrue($employee->fresh()->office_staff);
    }
}
