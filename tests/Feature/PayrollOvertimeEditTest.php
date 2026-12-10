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
 * The manager can correct a person's overtime hours on the salaries sheet: the amount and pay follow, the typed
 * hours survive working the month out again, and emptying the box goes back to the hours from attendance.
 */
class PayrollOvertimeEditTest extends TestCase
{
    use RefreshDatabase;

    public function test_overtime_hours_typed_on_the_sheet_set_the_overtime_pay(): void
    {
        $owner = User::factory()->owner()->create();
        $employee = Employee::factory()->create(['name' => 'Kashif', 'monthly_salary' => 30000, 'joined_on' => null, 'shift' => 'day']);
        Attendance::create(['employee_id' => $employee->id, 'date' => '2026-11-17', 'status' => AttendanceStatus::Present, 'shift' => 'day',
            'check_in' => '09:00', 'check_out' => '17:00', 'overtime_minutes' => 600, 'source' => 'manual']);

        $this->actingAs($owner)->post(route('payroll.store'), ['month' => '2026-11'])->assertSessionHasNoErrors();
        $run = PayrollRun::query()->sole();
        $line = $run->lines()->where('employee_id', $employee->id)->sole();
        $this->assertSame(10.0, (float) $line->overtime_hours);
        $perHour = $line->overtime_amount / 10;
        $netBefore = (int) $line->net_pay;

        $this->actingAs($owner)->get(route('payroll.show', $run))->assertOk()->assertSee(route('payroll.overtime', $run).'#line-'.$line->id, false)
            ->assertSeeInOrder(['Already taken', 'Late', 'Overtime'])->assertSee('class="cell-link" href="'.route('payroll.overtime', $run).'#line-'.$line->id.'"', false);
        // The sidebar opens both pages for the latest month.
        $this->actingAs($owner)->get(route('dashboard'))->assertSee('href="'.route('payroll.overtime', $run).'"', false)->assertSee('href="'.route('payroll.short-shift', $run).'"', false);
        $this->actingAs($owner)->get(route('payroll.overtime', $run))->assertOk()->assertSee('Kashif')->assertSee('data-field="overtime_hours"', false)
            ->assertSee(route('attendance.day', ['date' => '2026-11-17']).'#emp-'.$employee->id, false);

        $this->actingAs($owner)->putJson(route('payroll.time.adjust', $run), ['line' => $line->id, 'overtime_hours' => 25])->assertOk();
        $line->refresh();
        $this->assertTrue($line->overtime_overridden);
        $this->assertSame(25.0, (float) $line->overtime_hours);
        $this->assertEqualsWithDelta($perHour * 25, $line->overtime_amount, 10);
        $this->assertSame($netBefore + ($line->overtime_amount - (int) round($perHour * 10)), (int) $line->net_pay);
        $this->actingAs($owner)->get(route('payroll.show', $run))->assertSee('Attendance: 10 h');
        $this->actingAs($owner)->get(route('attendance.day', ['date' => '2026-11-17']))->assertSee('id="emp-'.$employee->id.'"', false);

        $this->actingAs($owner)->post(route('payroll.recalculate', $run))->assertSessionHasNoErrors();
        $this->assertSame(25.0, (float) $line->fresh()->overtime_hours, 'Working the month out again keeps the typed hours.');

        $this->actingAs($owner)->putJson(route('payroll.time.adjust', $run), ['line' => $line->id, 'overtime_hours' => null])->assertOk();
        $line->refresh();
        $this->assertFalse($line->overtime_overridden, 'Emptied, the attendance hours count again.');
        $this->assertSame(10.0, (float) $line->overtime_hours);
        $this->assertSame($netBefore, (int) $line->net_pay);
    }
}
