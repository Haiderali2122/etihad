<?php

namespace Tests\Feature;

use App\Enums\AttendanceStatus;
use App\Models\Attendance;
use App\Models\AttendanceDevice;
use App\Models\DevicePunch;
use App\Models\DeviceUser;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The ZKTeco machine sends punches straight to the site (ADMS). It is only listened to once approved; people on it
 * are matched to employees, and each day's first and last punch become the time in and out.
 */
class AttendanceMachineTest extends TestCase
{
    use RefreshDatabase;

    private const Serial = 'AXXH184460039';

    private function push(string $table, string $body, ?string $stamp = '100'): TestResponse
    {
        return $this->call('POST', '/iclock/cdata?SN='.self::Serial.'&table='.$table.($stamp ? '&Stamp='.$stamp : ''), [], [], [], ['CONTENT_TYPE' => 'text/plain'], $body);
    }

    public function test_a_new_machine_waits_for_approval_and_its_data_is_ignored_until_then(): void
    {
        $this->get('/iclock/cdata?SN='.self::Serial.'&options=all')->assertOk()->assertSee('ATTLOGStamp=None')->assertSee('TimeZone=5');
        $device = AttendanceDevice::query()->sole();
        $this->assertFalse($device->is_approved);
        $this->assertNotNull($device->last_seen_at);

        $this->push('ATTLOG', "1\t2026-11-18 08:58:00\t0\t15\t0\t0\n")->assertOk();
        $this->assertSame(0, DevicePunch::query()->count());
        $this->get('/iclock/getrequest?SN='.self::Serial)->assertOk()->assertSee('OK');

        // Odd serial numbers are not recorded at all.
        $this->get('/iclock/cdata?SN=bad%20serial')->assertOk();
        $this->assertSame(1, AttendanceDevice::query()->count());
    }

    public function test_an_approved_machine_sends_people_and_punches_that_fill_attendance(): void
    {
        $owner = User::factory()->owner()->create();
        $zeeshan = Employee::factory()->create(['name' => 'Zeeshan Shani', 'device_code' => null]);
        $bilal = Employee::factory()->create(['name' => 'Bilal Ahmed', 'device_code' => null]);
        $this->get('/iclock/cdata?SN='.self::Serial);
        $device = AttendanceDevice::query()->sole();

        $this->actingAs($owner)->patch(route('attendance.machine.approve', $device), ['approved' => 1])->assertSessionHasNoErrors();
        $this->assertTrue($device->refresh()->is_approved);

        // Once approved the machine is asked for everyone on it, once.
        $this->get('/iclock/getrequest?SN='.self::Serial.'&INFO=Ver%208.0.4.2,52,0,486')->assertSee('C:1:CHECK');
        $this->get('/iclock/getrequest?SN='.self::Serial)->assertSee('C:2:DATA QUERY ATTLOG StartTime=2000-01-01 00:00:00');
        $this->get('/iclock/getrequest?SN='.self::Serial)->assertSee('C:3:DATA QUERY USERINFO');
        $this->get('/iclock/getrequest?SN='.self::Serial)->assertDontSee('C:');
        $this->call('POST', '/iclock/devicecmd?SN='.self::Serial, [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'ID=3&Return=0&CMD=DATA')->assertOk();
        $this->assertStringContainsString('Return=0', (string) $device->refresh()->last_reply);
        $this->assertStringStartsWith('Ver 8.0.4.2', (string) $device->info);

        $this->push('OPERLOG', "USER PIN=1\tName=ZEESHAN SHANI\tPri=0\tPasswd=\tCard=\tGrp=1\nFP PIN=1\tFID=0\tSize=100\tValid=1\tTMP=abc\nUSER PIN=7\tName=WORKER SEVEN\tPri=0\n", '200')
            ->assertOk()->assertSee('OK: 2');
        // Matched by name, so the machine number is saved on the employee.
        $this->assertSame('1', $zeeshan->refresh()->device_code);

        // "Fetch all again" asks for everything once more.
        $this->actingAs($owner)->post(route('attendance.machine.fetch', $device))->assertSessionHasNoErrors();
        $this->assertCount(3, $device->refresh()->pending_commands);
        $this->assertSame('200', $device->refresh()->operlog_stamp);

        $this->push('ATTLOG', "1\t2026-11-17 08:58:10\t0\t15\t0\t0\n1\t2026-11-17 13:01:00\t1\t15\n1\t2026-11-17 19:30:00\t1\t15\n7\t2026-11-17 09:10:00\t0\t15\n", '300')
            ->assertOk()->assertSee('OK: 4');
        // The punch from when the clock said year 2000 is skipped; the same punches sent again are not counted twice.
        $this->push('ATTLOG', "1\t2026-11-17 19:30:00\t1\t15\n", '301')->assertOk();
        // A punch from when the machine's clock said year 2000 is skipped.
        $this->push('ATTLOG', "1\t2000-02-01 01:05:00\t0\t15\n", '303')->assertOk()->assertSee('OK: 0');
        $this->assertSame(4, DevicePunch::query()->count());

        $day = Attendance::query()->where('employee_id', $zeeshan->id)->sole();
        $this->assertSame(AttendanceStatus::Present, $day->status);
        $this->assertStringStartsWith('08:58', (string) $day->check_in);
        $this->assertStringStartsWith('19:30', (string) $day->check_out);
        $this->assertSame('device', $day->source);
        // The day view shows the punches paired as in and out (the stray 1:01 PM press is left out) and the time worked.
        $this->actingAs($owner)->get(route('attendance.day', ['date' => '2026-11-17']))->assertOk()
            ->assertSeeInOrder(['8:58 AM', '→', '7:30 PM'])->assertSee('10h 32m')->assertSee('All punches');

        // Worker 7 is not an employee yet: linking him fills in the day he already punched.
        // Someone on the machine who is not on the staff list is added: name, machine number, salary 0 for now.
        $added = Employee::query()->where('device_code', '7')->sole();
        $this->assertSame('Worker Seven', $added->name);
        $this->assertSame(0, (int) $added->monthly_salary);
        $this->actingAs($owner)->get(route('employees.index'))->assertOk()->assertSee('Worker Seven')->assertSee('Salary not set');
        $this->actingAs($owner)->get(route('attendance.machine'))->assertOk()->assertSee('WORKER SEVEN')->assertSee('Connected');
        $seven = DeviceUser::query()->where('pin', '7')->sole();
        $this->actingAs($owner)->patch(route('attendance.machine.link', $seven), ['employee_id' => $bilal->id])->assertSessionHasNoErrors();
        $this->assertSame('7', $bilal->refresh()->device_code);
        $this->assertSame(1, Attendance::query()->where('employee_id', $bilal->id)->count());

        // A day corrected by hand is not overwritten by later punches.
        $day->update(['source' => 'manual', 'check_out' => '18:00']);
        $this->push('ATTLOG', "1\t2026-11-17 20:15:00\t1\t15\n", '302');
        $this->assertStringStartsWith('18:00', (string) $day->refresh()->check_out);

        // A day saved by hand before the clock-out came gets only the missing Out (and its overtime) filled in.
        $day->update(['check_out' => null, 'overtime_minutes' => 0]);
        $this->push('ATTLOG', '1	2026-11-17 18:30:00	1	15
', '304');
        $day->refresh();
        $this->assertStringStartsWith('08:58', (string) $day->check_in);
        $this->assertStringStartsWith('20:15', (string) $day->check_out);
        $this->assertSame(195, $day->overtime_minutes);
        $this->assertSame('manual', $day->source);
    }

    public function test_the_employee_form_opens_with_the_machine_name_and_number(): void
    {
        $owner = User::factory()->owner()->create();
        $this->actingAs($owner)->get(route('employees.create', ['name' => 'WORKER SEVEN', 'device_code' => '7']))->assertOk()
            ->assertSee('value="WORKER SEVEN"', false)->assertSee('value="7"', false);
    }

    public function test_staff_are_listed_by_number(): void
    {
        $owner = User::factory()->owner()->create();
        foreach (['10' => 'Aslam', '2' => 'Zubair', '1' => 'Majid', 'M3' => 'Bashir'] as $code => $name) {
            Employee::factory()->create(['code' => $code, 'name' => $name]);
        }

        $this->actingAs($owner)->get(route('employees.index'))->assertOk()->assertSeeInOrder(['Majid', 'Zubair', 'Aslam', 'Bashir']);
    }

    public function test_late_early_and_overtime_follow_the_9_to_5_shift_and_add_up_for_the_month(): void
    {
        $owner = User::factory()->owner()->create();
        $bilal = Employee::factory()->create(['name' => 'Bilal']);
        // In at 10:00 and out at 6 PM: 1 hour late and 1 hour overtime.
        $this->actingAs($owner)->put(route('attendance.save-day'), ['date' => '2026-11-17', 'rows' => [$bilal->id => ['status' => 'present', 'check_in' => '10:00', 'check_out' => '18:00', 'stayed_minutes' => 60, 'overtime_hours' => 0]]])->assertSessionHasNoErrors();
        // In at 9:08 and out at 4:30 PM: on time (within the 20 minutes' grace), 30 minutes early.
        $this->actingAs($owner)->put(route('attendance.save-day'), ['date' => '2026-11-18', 'rows' => [$bilal->id => ['status' => 'present', 'check_in' => '09:08', 'check_out' => '16:30']]])->assertSessionHasNoErrors();

        $day = Attendance::query()->whereDate('date', '2026-11-17')->sole();
        $this->assertSame(60, $day->lateMinutes());
        $this->assertSame(0, $day->earlyMinutes());
        $this->assertSame(60, $day->overtime_minutes);
        // Staying the hour on makes up for coming the hour late: nothing late, no overtime paid.
        $this->assertSame(0, $day->lateAfterOvertime());
        $this->assertSame(0, $day->paidOvertimeMinutes());
        $this->assertSame('present', $day->tone());
        $this->assertSame(60, Attendance::overtimeAfterShift('18:00'));
        $second = Attendance::query()->whereDate('date', '2026-11-18')->sole();
        $this->assertSame(0, $second->lateMinutes());
        $this->assertSame(30, $second->earlyMinutes());
        $this->assertSame('present', $second->tone());
        // Up to 9:20 is on time; after that the whole time from 9:00 counts.
        foreach (['09:10' => 0, '09:20' => 0, '09:21' => 21, '09:25' => 25] as $in => $late) {
            $second->update(['check_in' => $in]);
            $this->assertSame($late, $second->refresh()->lateMinutes(), 'in at '.$in);
        }
        // Leaving from 4:45 is not early; up to 5:15 is not overtime; past them the whole time counts.
        foreach (['16:50' => 0, '16:45' => 0, '16:44' => 16] as $out => $early) {
            $second->update(['check_out' => $out]);
            $this->assertSame($early, $second->refresh()->earlyMinutes(), 'out at '.$out);
        }
        $second->update(['check_out' => '16:30']);
        $this->assertSame(0, Attendance::overtimeAfterShift('17:15'));
        $this->assertSame(40, Attendance::overtimeAfterShift('17:40'));
        $second->update(['check_in' => '09:08']);

        $this->actingAs($owner)->get(route('attendance.day', ['date' => '2026-11-18']))->assertOk()->assertSee('30m')->assertSee('late after 20 min');
        // The month adds up each day: the hour late was made up by the hour stayed, so no late and no overtime; early leaving shows on the day only.
        $this->actingAs($owner)->get(route('attendance.index', ['month' => '2026-11']))->assertOk()
            ->assertDontSee('1h 00m')->assertDontSee('>Early<', false)->assertDontSee('att-early', false);
        // Attendance opens on today; the month grid is one click away.
        $this->actingAs($owner)->get(route('attendance.index'))->assertOk()->assertSee(today()->translatedFormat('l j F Y'))->assertSee('Month')->assertSee(route('attendance.machine'));
    }

    public function test_the_office_reader_program_sends_punches_with_the_machine_key(): void
    {
        $owner = User::factory()->owner()->create();
        $device = AttendanceDevice::query()->create(['serial_number' => self::Serial, 'is_approved' => true]);
        $this->assertSame(40, strlen((string) $device->sync_key));
        $payload = ['serial' => self::Serial, 'users' => 'USER PIN=5	Name=ALI RAZA', 'punches' => '5	2026-11-19 09:20:00	0	15
5	2026-11-19 17:45:00	1	15'];

        // A wrong key is refused; the right one fills in the day.
        $this->postJson('/attendance-sync', $payload + ['key' => 'wrong'])->assertForbidden();
        $this->assertSame(0, DevicePunch::query()->count());
        $this->postJson('/attendance-sync', $payload + ['key' => $device->sync_key])->assertOk()->assertJson(['ok' => true, 'new_punches' => 2]);
        $this->postJson('/attendance-sync', $payload + ['key' => $device->sync_key])->assertOk()->assertJson(['new_punches' => 0]);

        $day = Attendance::query()->sole();
        $this->assertSame(0, $day->lateMinutes()); // 9:20 is within the 20 minutes' grace
        $this->assertSame(45, $day->overtime_minutes);
        $this->assertSame('Ali Raza', $day->employee->name);
        $this->assertNotNull($device->refresh()->last_synced_at);

        // The page offers the program and the settings file with the key.
        $this->actingAs($owner)->get(route('attendance.machine'))->assertOk()->assertSee('Reader program')->assertSee(route('attendance.machine.reader-program', $device));
        $this->actingAs($owner)->get(route('attendance.machine.reader-program', $device))->assertOk()
            ->assertDownload('EtihadAttendance_'.self::Serial.'_'.$device->sync_key.'_192.168.10.200.exe');
        $this->actingAs($owner)->get(route('attendance.machine.reader-settings', $device))->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename="etihad-attendance.ini"')->assertSee('key = '.$device->sync_key)->assertSee('serial = '.self::Serial);
    }

    public function test_saving_the_sheet_only_marks_rows_changed_by_hand_and_today_has_no_mark_all_buttons(): void
    {
        $owner = User::factory()->owner()->create();
        $ali = Employee::factory()->create(['name' => 'Ali']);
        $sara = Employee::factory()->create(['name' => 'Sara']);
        $fromMachine = fn (Employee $e) => Attendance::query()->create(['employee_id' => $e->id, 'date' => today()->toDateString(), 'status' => 'present', 'check_in' => '09:05', 'source' => 'device']);
        $fromMachine($ali);
        $fromMachine($sara);

        $this->actingAs($owner)->get(route('attendance.day'))->assertOk()->assertDontSee('Mark unmarked as present')->assertDontSee('Mark all off');
        $this->actingAs($owner)->get(route('attendance.day', ['date' => today()->subDay()->toDateString()]))->assertSee('Mark unmarked as present');

        // Saving with Ali untouched and a note added for Sara: only Sara counts as entered by hand.
        $this->actingAs($owner)->put(route('attendance.save-day'), ['date' => today()->toDateString(), 'rows' => [
            $ali->id => ['status' => 'present', 'check_in' => '09:05'],
            $sara->id => ['status' => 'present', 'check_in' => '09:05', 'note' => 'Left for the bank'],
        ]])->assertSessionHasNoErrors();
        $this->assertSame('device', Attendance::query()->where('employee_id', $ali->id)->sole()->source);
        $this->assertSame('manual', Attendance::query()->where('employee_id', $sara->id)->sole()->source);
    }

    public function test_absent_counts_people_without_a_punch_and_the_cards_filter_the_rows(): void
    {
        $owner = User::factory()->owner()->create();
        $came = Employee::factory()->create(['name' => 'Came']);
        Employee::factory()->create(['name' => 'Stayed home']);
        Attendance::query()->create(['employee_id' => $came->id, 'date' => today()->toDateString(), 'status' => 'present', 'check_in' => '09:30', 'source' => 'device']);

        $this->actingAs($owner)->get(route('attendance.day'))->assertOk()
            ->assertSee('0 marked absent · 1 no punch')->assertSee('data-filter="absent"', false)->assertSee('data-filter="late"', false)
            ->assertSee('data-status="none"', false)->assertSee('data-late="1"', false);
    }

    public function test_a_name_changed_on_the_machine_follows_and_new_staff_join_the_main_foreman(): void
    {
        $riyasat = Employee::factory()->foreman()->create(['name' => 'Riyasat Ali', 'code' => '786']);
        Employee::factory()->count(2)->create(['foreman_id' => $riyasat->id]);
        $this->get('/iclock/cdata?SN='.self::Serial);
        AttendanceDevice::query()->sole()->update(['is_approved' => true]);

        $this->push('OPERLOG', 'USER PIN=53	Name=NN-53
', '1');
        $worker = Employee::query()->where('device_code', '53')->sole();
        $this->assertSame('Nn-53', $worker->name);
        $this->assertSame($riyasat->id, $worker->foreman_id);

        $this->push('OPERLOG', 'USER PIN=53	Name=SKHAWAT ALI
', '2');
        $this->assertSame('Skhawat Ali', $worker->refresh()->name);

        // A name someone changed on the website is not overwritten by the machine.
        $worker->update(['name' => 'Sakhawat Ali (press)']);
        $this->push('OPERLOG', 'USER PIN=53	Name=SKHAWAT A
', '3');
        $this->assertSame('Sakhawat Ali (press)', $worker->refresh()->name);
    }

    public function test_attendance_lists_staff_by_number(): void
    {
        $owner = User::factory()->owner()->create();
        foreach (['10' => 'Aslam', '2' => 'Zubair', '1' => 'Majid', '786' => 'Riyasat'] as $code => $name) {
            Employee::factory()->create(['code' => $code, 'name' => $name]);
        }

        $this->actingAs($owner)->get(route('attendance.day'))->assertOk()->assertSeeInOrder(['Majid', 'Zubair', 'Aslam', 'Riyasat']);
        $this->actingAs($owner)->get(route('attendance.index', ['month' => now()->format('Y-m')]))->assertOk()->assertSeeInOrder(['Majid', 'Zubair', 'Aslam', 'Riyasat']);
    }

    public function test_night_shift_and_staying_until_the_next_morning(): void
    {
        $owner = User::factory()->owner()->create();
        $this->get('/iclock/cdata?SN='.self::Serial);
        AttendanceDevice::query()->sole()->update(['is_approved' => true]);
        $night = Employee::factory()->create(['name' => 'Night Man', 'device_code' => '70', 'shift' => 'night']);
        $stayer = Employee::factory()->create(['name' => 'Stayer', 'device_code' => '71']);

        // Night shift: in 9:30 PM Wednesday, out 5:40 AM Thursday = one night on Wednesday, 40 minutes overtime.
        $this->push('ATTLOG', "70\t2026-11-18 21:30:00\t0\t15\n70\t2026-11-19 05:40:00\t1\t15\n", '10');
        $n = Attendance::query()->where('employee_id', $night->id)->sole();
        $this->assertSame('2026-11-18', $n->date->toDateString());
        $this->assertSame('night', $n->shift);
        $this->assertSame(30, $n->lateMinutes());
        $this->assertSame(40, $n->overtime_minutes);

        // A 24-hour duty: in at 9:04 AM, out at 9:05 AM the next morning and home (nothing for 10 hours after):
        // 5 PM to 9:05 AM is 16h 05m overtime, plus 4 hours' sleep for staying until the next shift.
        $this->push('ATTLOG', "71\t2026-11-17 09:04:00\t0\t15\n71\t2026-11-18 09:05:00\t1\t15\n", '11');
        $duty = Attendance::forDay($stayer->id, '2026-11-17');
        $this->assertSame([['09:04', '09:05', 1]], $duty->sessions);
        $this->assertSame(24 * 60 + 1, $duty->workedMinutes());
        $this->assertSame(965 + 240, $duty->overtime_minutes);
        $this->assertSame(0, $duty->earlyMinutes());
        $this->assertFalse(Attendance::forDay($stayer->id, '2026-11-18')->exists);

        // The swap Sunday: the whole 24 hours is overtime, with no sleep hours, so 24 hours are paid and not 28.
        $this->push('ATTLOG', "71\t2026-11-22 09:00:00\t0\t15\n71\t2026-11-23 09:05:00\t1\t15\n", '12');
        $this->assertSame(24 * 60 + 5, Attendance::forDay($stayer->id, '2026-11-22')->overtime_minutes);
        $this->assertSame(24 * 60, Attendance::forDay($stayer->id, '2026-11-22')->paidOvertimeMinutes());
        // A Sunday until 5 AM adds none either, and nor does a weekday whose overtime is already 24 hours.
        $this->assertSame(20 * 60, Attendance::overtimeForSessions('2026-11-22', [['09:00', '05:00']]));
        $this->assertSame(24 * 60, Attendance::overtimeForSessions('2026-11-17', [['09:00', '17:00', 1]]));

        // A forgotten clock-out: the next morning's punch is followed by the day's clock-out, so it is that day's
        // clock-in and the first day has no clock-out for the manager to enter.
        $this->push('ATTLOG', "71\t2026-11-25 09:04:00\t0\t15\n71\t2026-11-26 09:05:00\t1\t15\n71\t2026-11-26 17:00:00\t1\t15\n", '13');
        $first = Attendance::forDay($stayer->id, '2026-11-25');
        $this->assertSame([['09:04', null]], $first->sessions);
        $this->assertTrue($first->missingOut());
        $this->assertSame([['09:05', '17:00']], Attendance::forDay($stayer->id, '2026-11-26')->sessions);
        $this->actingAs($owner)->get(route('attendance.day', ['date' => '2026-11-25']))->assertOk()
            ->assertSeeInOrder(['Stayer', 'No clock-out — enter it by hand']);

        // Out at 5 AM: the 4 hours' sleep count only when he comes in for the next morning's shift.
        $sleeper = Employee::factory()->create(['name' => 'Sleeper', 'device_code' => '73']);
        $this->push('ATTLOG', "73\t2026-11-09 09:00:00\t0\t15\n73\t2026-11-10 05:00:00\t1\t15\n73\t2026-11-10 09:00:00\t0\t15\n73\t2026-11-10 17:00:00\t1\t15\n"
            ."73\t2026-11-11 09:00:00\t0\t15\n73\t2026-11-12 05:00:00\t1\t15\n", '14');
        $this->assertSame(720 + 240, Attendance::forDay($sleeper->id, '2026-11-09')->overtime_minutes, 'Came back at 9 AM: 12 + 4 hours.');
        $this->assertSame(720, Attendance::forDay($sleeper->id, '2026-11-11')->overtime_minutes, 'Did not come back: 12 hours.');

        // The swap: the day man works Sunday round the clock and comes back Monday at 9 PM on the night shift;
        // the night man ends Saturday night on Sunday morning, is off, and comes back Monday at 9 AM on the day shift.
        $dayMan = Employee::factory()->create(['name' => 'Day man', 'device_code' => '74']);
        $nightMan = Employee::factory()->create(['name' => 'Night man', 'device_code' => '75', 'shift' => 'night']);
        $this->push('ATTLOG', '74	2026-11-28 09:00:00	0	15
74	2026-11-28 21:00:00	1	15
74	2026-11-29 09:02:00	0	15
74	2026-11-30 09:05:00	1	15
'
            .'75	2026-11-28 21:00:00	0	15
75	2026-11-29 09:00:00	1	15
', '15');
        $this->assertSame([['09:02', '09:05', 1]], Attendance::forDay($dayMan->id, '2026-11-29')->sessions);
        $this->actingAs($owner)->post(route('attendance.move-shift'), ['employee_ids' => [$dayMan->id], 'shift' => 'night', 'date' => '2026-11-30']);
        $this->actingAs($owner)->post(route('attendance.move-shift'), ['employee_ids' => [$nightMan->id], 'shift' => 'day', 'date' => '2026-11-30']);
        $this->push('ATTLOG', '74	2026-11-30 21:02:00	0	15
74	2026-12-01 09:09:00	1	15
'
            .'75	2026-11-30 09:01:00	0	15
75	2026-11-30 21:03:00	1	15
', '16');
        $this->assertSame([['09:02', '09:05', 1]], Attendance::forDay($dayMan->id, '2026-11-29')->sessions, 'Sunday stays one 24-hour duty.');
        $this->assertSame([['21:02', '09:09']], Attendance::forDay($dayMan->id, '2026-11-30')->sessions, 'Monday night starts with his 9 PM punch.');
        $this->assertSame([['21:00', '09:00']], Attendance::forDay($nightMan->id, '2026-11-28')->sessions);
        $this->assertFalse(Attendance::forDay($nightMan->id, '2026-11-29')->exists, 'Sunday off.');
        $this->assertSame([['09:01', '21:03']], Attendance::forDay($nightMan->id, '2026-11-30')->sessions, 'Monday day starts with his 9 AM punch.');

        // Working on Sunday: all of it is overtime, and nobody is late on a Sunday.
        $this->assertSame(450, Attendance::overtimeFor('2026-11-15', '09:30', '17:00'));

        // Ticked people move to the night shift together.
        $others = Employee::factory()->count(2)->create();
        $this->actingAs($owner)->post(route('attendance.move-shift'), ['employee_ids' => $others->pluck('id')->all(), 'shift' => 'night'])->assertSessionHasNoErrors();
        $this->assertSame(2, Employee::query()->whereIn('id', $others->pluck('id'))->where('shift', 'night')->count());
        $this->actingAs($owner)->get(route('attendance.day', ['date' => '2026-11-18']))->assertOk()->assertSee('Move to night shift')->assertSee('data-shift="night"', false);
    }

    public function test_every_in_and_out_counts_when_someone_works_a_night_and_then_a_day(): void
    {
        $owner = User::factory()->owner()->create();
        $this->get('/iclock/cdata?SN='.self::Serial);
        AttendanceDevice::query()->sole()->update(['is_approved' => true]);
        $asad = Employee::factory()->create(['name' => 'Asad Two', 'device_code' => '80', 'shift' => 'night']);
        $noIn = Employee::factory()->create(['name' => 'Only Out', 'device_code' => '81']);
        $noOut = Employee::factory()->create(['name' => 'Only In', 'device_code' => '82']);

        // Night Wednesday 9:13 PM to 9:08 AM, back at 9:13 AM for the day until 5:04 PM, then Thursday's night.
        $this->push('ATTLOG', '80	2026-12-02 21:13:00	0	15
80	2026-12-03 09:08:00	1	15
80	2026-12-03 09:13:00	0	15
'
            .'80	2026-12-03 17:04:00	1	15
80	2026-12-03 21:07:00	0	15
80	2026-12-04 09:02:00	1	15
', '20')->assertOk();

        $wed = Attendance::forDay($asad->id, '2026-12-02');
        $this->assertSame([['21:13', '09:08'], ['09:13', '17:04']], $wed->sessions);
        $this->assertStringStartsWith('21:13', (string) $wed->check_in);
        $this->assertStringStartsWith('17:04', (string) $wed->check_out);
        $this->assertSame(715 + 471, $wed->workedMinutes(), '11h 55m at night and 7h 51m in the day.');
        // After 5 AM: 4h 08m, then the whole day 7h 51m, and 4 hours' sleep before the next night = 24 hours on duty.
        $this->assertSame(248 + 471 + 240, $wed->overtime_minutes);

        $thu = Attendance::forDay($asad->id, '2026-12-03');
        $this->assertSame([['21:07', '09:02']], $thu->sessions);
        $this->assertSame(0, $thu->lateMinutes());
        $this->assertSame(242, $thu->overtime_minutes);

        // Day shift working until 5 AM, three days running: each night stays on the day he came, with 4 hours' sleep.
        $amjad = Employee::factory()->create(['name' => 'Amjad', 'device_code' => '83']);
        $this->push('ATTLOG', '83	2026-12-01 09:05:00	0	15
83	2026-12-02 04:58:00	1	15
83	2026-12-02 08:59:00	0	15
'
            .'83	2026-12-03 05:01:00	1	15
83	2026-12-03 09:12:00	0	15
83	2026-12-03 21:01:00	1	15
', '22')->assertOk();
        $this->assertSame([['09:05', '04:58']], Attendance::forDay($amjad->id, '2026-12-01')->sessions);
        $this->assertSame(718 + 240, Attendance::forDay($amjad->id, '2026-12-01')->overtime_minutes, '5 PM to 4:58 AM, and 5 to 9 AM for sleep.');
        $this->assertSame([['08:59', '05:01']], Attendance::forDay($amjad->id, '2026-12-02')->sessions);
        $this->assertSame(721 + 240, Attendance::forDay($amjad->id, '2026-12-02')->overtime_minutes);
        $this->assertSame([['09:12', '21:01']], Attendance::forDay($amjad->id, '2026-12-03')->sessions);
        $this->assertSame(241, Attendance::forDay($amjad->id, '2026-12-03')->overtime_minutes);

        // In early at 7:45 AM, before the day's 8 AM start: still that day's clock-in.
        $early = Employee::factory()->create(['name' => 'Early Bird', 'device_code' => '84']);
        $this->push('ATTLOG', '84	2026-11-09 09:00:00	0	15
84	2026-11-09 17:00:00	1	15
84	2026-11-10 07:45:00	0	15
84	2026-11-10 17:00:00	1	15
', '23')->assertOk();
        $this->assertSame([['09:00', '17:00']], Attendance::forDay($early->id, '2026-11-09')->sessions);
        $this->assertSame([['07:45', '17:00']], Attendance::forDay($early->id, '2026-11-10')->sessions);

        // Only a clock-out, or only a clock-in: shown on the day sheet to put right.
        $this->push('ATTLOG', '81	2026-11-23 17:00:00	1	15
82	2026-11-23 09:00:00	0	15
', '21')->assertOk();
        $out = Attendance::forDay($noIn->id, '2026-11-23');
        $this->assertNull($out->check_in);
        $this->assertStringStartsWith('17:00', (string) $out->check_out);
        $this->assertTrue($out->missingIn());
        $this->assertTrue(Attendance::forDay($noOut->id, '2026-11-23')->missingOut());

        $this->actingAs($owner)->get(route('attendance.day', ['date' => '2026-12-02']))->assertOk()
            ->assertSeeInOrder(['Asad Two', '9:13 PM', '9:08 AM', '9:13 AM', '5:04 PM'])->assertSee('19h 46m');
        $this->actingAs($owner)->get(route('attendance.day', ['date' => '2026-11-23']))->assertOk()
            ->assertSee('Missing punch')->assertSeeInOrder(['Only In', 'No clock-out'])->assertSeeInOrder(['Only Out', 'No clock-in']);
    }

    public function test_day_shift_staff_working_past_midnight_keep_their_clock_out_on_the_day_they_came(): void
    {
        $this->get('/iclock/cdata?SN='.self::Serial);
        AttendanceDevice::query()->sole()->update(['is_approved' => true]);
        $late = Employee::factory()->create(['name' => 'Late Worker', 'device_code' => '72']);

        // In 9:01 AM Monday, out 1:13 AM; in 9:02 AM Tuesday, out 1:04 AM; in 8:55 AM Wednesday, out 5 PM.
        $this->push('ATTLOG', '72	2026-11-23 09:01:00	0	15
72	2026-11-24 01:13:00	1	15
72	2026-11-24 09:02:00	0	15
'
            .'72	2026-11-25 01:04:00	1	15
72	2026-11-25 08:55:00	0	15
72	2026-11-25 17:00:00	1	15
', '12');

        $days = Attendance::query()->where('employee_id', $late->id)->orderBy('date')->get();
        $this->assertSame(['2026-11-23', '2026-11-24', '2026-11-25'], $days->map(fn ($d) => $d->date->toDateString())->all());
        $this->assertSame([['09:01', '01:13'], ['09:02', '01:04'], ['08:55', '17:00']], $days->map(fn ($d) => [substr($d->check_in, 0, 5), substr($d->check_out, 0, 5)])->all());
        // Out at 1:13 AM = 8h13m after 5 PM.
        $this->assertSame(493, $days[0]->overtime_minutes);
        $this->assertSame(0, $days[2]->overtime_minutes);

        // A day-shift person working a night now and then: in 9 PM, out 5 AM, kept on the day they came in.
        $this->push('ATTLOG', '72	2026-11-27 21:00:00	0	15
72	2026-11-28 04:50:00	1	15
', '13');
        $night = Attendance::query()->where('employee_id', $late->id)->whereDate('date', '2026-11-27')->sole();
        $this->assertSame(['21:00', '04:50'], [substr($night->check_in, 0, 5), substr($night->check_out, 0, 5)]);
        $this->assertFalse(Attendance::query()->where('employee_id', $late->id)->whereDate('date', '2026-11-28')->exists());
    }

    public function test_moving_one_person_to_the_night_shift_redoes_the_day_on_the_sheet(): void
    {
        $this->travelTo(Carbon::parse('2026-11-20 12:00:00'));
        $owner = User::factory()->owner()->create();
        $this->get('/iclock/cdata?SN='.self::Serial);
        AttendanceDevice::query()->sole()->update(['is_approved' => true]);
        $ghulam = Employee::factory()->create(['name' => 'Ghulam Shabir', 'device_code' => '80']);
        $other = Employee::factory()->create(['name' => 'Stays Day', 'device_code' => '81']);

        // On the day shift, a night's punches (9 PM in, 5 AM out) split into two days.
        $this->push('ATTLOG', '80	2026-11-18 21:00:00	0	15
80	2026-11-19 05:00:00	1	15
81	2026-11-18 09:00:00	0	15
', '20');
        $this->assertSame(['day'], Attendance::query()->where('employee_id', $ghulam->id)->pluck('shift')->unique()->values()->all());

        // Ticked alone and moved on the sheet for the 18th: from that day on he is on the night shift, one night.
        $this->actingAs($owner)->from(route('attendance.day', ['date' => '2026-11-18']))
            ->post(route('attendance.move-shift'), ['employee_ids' => [$ghulam->id], 'shift' => 'night', 'date' => '2026-11-18'])
            ->assertRedirect(route('attendance.day', ['date' => '2026-11-18']))->assertSessionHasNoErrors();

        $night = Attendance::query()->where('employee_id', $ghulam->id)->sole();
        $this->assertSame('2026-11-18', $night->date->toDateString());
        $this->assertSame('night', $night->shift);
        $this->assertSame('21:00', substr((string) $night->check_in, 0, 5));
        $this->assertSame('05:00', substr((string) $night->check_out, 0, 5));
        $this->assertSame('night', $ghulam->fresh()->shift);
        $this->assertSame('day', Attendance::query()->where('employee_id', $other->id)->sole()->shift);
        $this->actingAs($owner)->get(route('attendance.day', ['date' => '2026-11-18']))->assertOk()
            ->assertSeeInOrder(['data-shift="night"', 'Ghulam Shabir'], false);
    }
}
