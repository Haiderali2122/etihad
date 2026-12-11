<?php

namespace Tests\Feature;

use App\Enums\AttendanceStatus;
use App\Models\Attendance;
use App\Models\AuditLog;
use App\Models\Designation;
use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The audit log keeps every change to attendance and to the salaries sheet, with who made it, so the owner can spot
 * overtime added by hand. Only the owner can open it, by typing /audit-log.
 */
class AuditLogTest extends TestCase
{
    use RefreshDatabase;

    private function manager(): User
    {
        return User::factory()->create(['name' => 'Manager Sahib', 'role_id' => Role::factory()->create([
            'permissions' => ['staff.view', 'attendance.manage', 'payroll.prepare', 'audit.view', 'deletions.view'],
        ])->id]);
    }

    public function test_overtime_typed_on_the_day_sheet_is_logged_with_who_typed_it(): void
    {
        $owner = User::factory()->owner()->create();
        $manager = $this->manager();
        $employee = Employee::factory()->create(['name' => 'Kashif', 'joined_on' => null, 'shift' => 'day']);
        Attendance::create(['employee_id' => $employee->id, 'date' => '2026-11-17', 'status' => AttendanceStatus::Present, 'shift' => 'day',
            'check_in' => '09:00', 'check_out' => '17:00', 'overtime_minutes' => 0, 'source' => 'device']);

        $this->actingAs($manager)->put(route('attendance.save-day'), ['date' => '2026-11-17', 'rows' => [
            $employee->id => ['status' => 'present', 'check_in' => '09:00', 'check_out' => '17:00', 'overtime_hours' => 4],
        ]])->assertRedirect();

        $log = AuditLog::query()->where('event', 'updated')->sole();
        $this->assertSame('hand', $log->source);
        $this->assertSame($manager->id, $log->user_id);
        $this->assertSame($employee->id, $log->employee_id);
        $this->assertSame('2026-11-17', $log->date->toDateString());
        $this->assertSame([0, 240], $log->diff['overtime_minutes']);
        $this->assertSame(240, $log->overtimeMinutesAdded());

        $this->actingAs($owner)->get(route('audit.index'))->assertOk()
            ->assertSee('Manager Sahib')->assertSee('Kashif')
            ->assertSee(route('attendance.day', ['date' => '2026-11-17']).'#emp-'.$employee->id, false)
            ->assertSeeInOrder(['Overtime', '4h 00m', 'Typed by hand']);

        // Clearing the day is logged too.
        $this->actingAs($manager)->put(route('attendance.save-day'), ['date' => '2026-11-17', 'rows' => [$employee->id => ['status' => '']]]);
        $this->assertSame([240, null], AuditLog::query()->where('event', 'deleted')->sole()->diff['overtime_minutes']);
    }

    public function test_overtime_typed_on_the_salaries_pages_is_logged_but_a_recalculation_gets_one_entry(): void
    {
        $owner = User::factory()->owner()->create();
        $manager = $this->manager();
        $employee = Employee::factory()->create(['name' => 'Kashif', 'monthly_salary' => 30000, 'joined_on' => null, 'shift' => 'day']);
        Attendance::create(['employee_id' => $employee->id, 'date' => '2026-11-17', 'status' => AttendanceStatus::Present, 'shift' => 'day',
            'check_in' => '09:00', 'check_out' => '17:00', 'overtime_minutes' => 600, 'source' => 'manual']);
        AuditLog::query()->delete();

        $this->actingAs($manager)->post(route('payroll.store'), ['month' => '2026-11'])->assertSessionHasNoErrors();
        $run = PayrollRun::query()->sole();
        $line = $run->lines()->sole();
        $this->assertSame(0, AuditLog::query()->where('subject_type', $line->getMorphClass())->count(), 'Preparing the sheet logs no line.');
        $this->assertSame('recalculate', AuditLog::query()->sole()->source);

        $this->actingAs($manager)->putJson(route('payroll.time.adjust', $run), ['line' => $line->id, 'overtime_hours' => 25])->assertOk();

        $log = AuditLog::query()->where('subject_type', $line->getMorphClass())->sole();
        $this->assertSame('hand', $log->source);
        $this->assertSame($manager->id, $log->user_id);
        $this->assertSame('2026-11-01', $log->date->toDateString());
        $this->assertEquals([10, 25], array_map('floatval', $log->diff['overtime_hours']));
        $this->assertSame(15 * 60, $log->overtimeMinutesAdded());

        $this->actingAs($owner)->get(route('audit.index', ['type' => 'overtime']))->assertOk()
            ->assertSee(route('payroll.overtime', $run).'#line-'.$line->id, false)->assertSee('15h 00m');
    }

    public function test_machine_changes_are_hidden_unless_asked_for(): void
    {
        $owner = User::factory()->owner()->create();
        $employee = Employee::factory()->create(['name' => 'Machine Man', 'joined_on' => null]);
        AuditLog::during('machine', fn () => Attendance::create(['employee_id' => $employee->id, 'date' => '2026-11-17',
            'status' => AttendanceStatus::Present, 'check_in' => '09:00', 'source' => 'device']));

        $this->assertSame('machine', AuditLog::query()->sole()->source);
        $this->actingAs($owner)->get(route('audit.index'))->assertOk()->assertDontSee('Machine Man');
        $this->actingAs($owner)->get(route('audit.index', ['by' => 'machine']))->assertOk()->assertSee('Machine Man')->assertSee('Attendance machine');
    }

    public function test_making_someone_office_staff_or_changing_their_salary_is_logged(): void
    {
        $owner = User::factory()->owner()->create();
        $manager = User::factory()->create(['name' => 'Manager Sahib', 'role_id' => Role::factory()->create(['permissions' => ['staff.view', 'staff.manage']])->id]);
        Designation::factory()->create(['name' => 'Helper']);
        $employee = Employee::factory()->create(['name' => 'Kashif', 'designation' => 'Helper', 'monthly_salary' => 30000, 'office_staff' => false]);

        $this->actingAs($manager)->put(route('employees.update', $employee), [
            ...$employee->only(['code', 'name', 'designation', 'shift']), 'monthly_salary' => 35000, 'is_active' => '1', 'office_staff' => '1',
        ])->assertSessionHasNoErrors();

        $log = AuditLog::query()->sole();
        $this->assertSame($manager->id, $log->user_id);
        $this->assertSame($employee->id, $log->employee_id);
        $this->assertEquals([0, 1], array_map('intval', $log->diff['office_staff']));
        $this->assertEquals([30000, 35000], array_map('intval', $log->diff['monthly_salary']));

        $this->actingAs($owner)->get(route('audit.index', ['type' => 'staff']))->assertOk()
            ->assertSee('Manager Sahib')->assertSee('Staff record')->assertSee(route('employees.show', $employee), false)
            ->assertSeeInOrder(['Monthly salary', 'Rs 30,000', 'Rs 35,000'])
            ->assertSeeInOrder(['Office staff (attendance not counted, full salary)', 'No', 'Yes']);
    }

    public function test_only_the_owner_can_open_it_and_it_is_not_in_the_menu(): void
    {
        $owner = User::factory()->owner()->create();

        $this->actingAs($this->manager())->get(route('audit.index'))->assertForbidden();
        $this->actingAs($owner)->get(route('dashboard'))->assertOk()->assertDontSee(route('audit.index'));
        auth()->logout();
        $this->get(route('audit.index'))->assertRedirect();
    }
}
