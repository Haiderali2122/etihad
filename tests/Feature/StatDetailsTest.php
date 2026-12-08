<?php

namespace Tests\Feature;

use App\Enums\ApprovalStatus;
use App\Enums\PaperIssueKind;
use App\Models\CashFloat;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\InventoryIssue;
use App\Models\InventoryItem;
use App\Models\Loan;
use App\Models\Machine;
use App\Models\MachineRepair;
use App\Models\PaperIssue;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Models\Purchase;
use App\Models\Role;
use App\Models\SalaryAdvance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Clicking a stat card opens the records its figure is made of, read-only, for people allowed to see them.
 */
class StatDetailsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @var list<string>
     */
    private const DashboardCards = ['paper-balance', 'manager-cash', 'machine-spend', 'pending-approvals', 'raddi-received', 'raddi-to-receive', 'raddi-sold'];

    public function test_every_dashboard_card_links_to_its_records(): void
    {
        $owner = User::factory()->owner()->create();
        $page = $this->actingAs($owner)->get(route('dashboard'))->assertOk();

        foreach (self::DashboardCards as $stat) {
            $page->assertSee(route('details.show', $stat), false);
            $this->actingAs($owner)->get(route('details.show', $stat))->assertOk()->assertSee('Nothing can be changed here.');
        }
    }

    public function test_the_manager_cash_card_lists_what_was_given_and_spent(): void
    {
        $owner = User::factory()->owner()->create();
        $manager = User::factory()->create(['name' => 'Manager Bilal']);
        CashFloat::factory()->create(['user_id' => $manager->id, 'amount' => 50000, 'note' => 'For the week']);
        Expense::factory()->create(['user_id' => $manager->id, 'amount' => 12000, 'reason' => 'Tea and diesel']);

        $this->actingAs($owner)->get(route('details.show', 'manager-cash'))->assertOk()
            ->assertSee('For the week')->assertSee('Tea and diesel')->assertSee('Rs 38,000');
    }

    public function test_records_follow_the_card_permission_and_unknown_cards_are_not_found(): void
    {
        $clerk = User::factory()->create(['role_id' => Role::factory()->create(['permissions' => ['paper.view']])->id]);

        $this->actingAs($clerk)->get(route('details.show', 'paper-balance'))->assertOk();
        $this->actingAs($clerk)->get(route('details.show', 'manager-cash'))->assertForbidden();
        $this->actingAs($clerk)->get(route('dashboard'))->assertOk()
            ->assertSee(route('details.show', 'paper-balance'), false)->assertDontSee(route('details.show', 'manager-cash'), false);
        $this->actingAs($clerk)->get(route('details.show', 'no-such-card'))->assertNotFound();
        $this->actingAs($clerk)->get('/details/find')->assertNotFound();
    }

    public function test_every_card_on_the_other_pages_opens_its_records(): void
    {
        $owner = User::factory()->owner()->create();
        $item = InventoryItem::factory()->create(['name' => 'Black ink']);
        Purchase::factory()->create(['inventory_item_id' => $item->id, 'quantity' => 10, 'amount' => 9000, 'purchased_on' => today()]);
        InventoryIssue::factory()->create(['inventory_item_id' => $item->id, 'quantity' => 3, 'issued_on' => today(), 'issued_to' => 'Press 2 crew']);
        $machine = Machine::factory()->create();
        MachineRepair::factory()->create(['status' => ApprovalStatus::Approved, 'machine_id' => $machine->id, 'description' => 'New roller', 'discount' => 500]);
        $employee = Employee::factory()->create(['name' => 'Kashif Ali']);
        SalaryAdvance::factory()->create(['status' => ApprovalStatus::Approved, 'employee_id' => $employee->id, 'amount' => 4000, 'given_on' => today()]);
        Loan::factory()->create(['status' => ApprovalStatus::Approved, 'employee_id' => $employee->id, 'amount' => 20000, 'monthly_instalment' => 2000]);
        $run = PayrollRun::factory()->create();
        PayrollLine::factory()->create(['payroll_run_id' => $run->id, 'employee_id' => $employee->id]);
        $press = PaperIssue::factory()->create(['kind' => PaperIssueKind::Outsource, 'issued_to' => 'Al Noor Press'])->issued_to;

        $pages = [
            route('paper.index') => 4,
            route('paper-presses.show', ['press' => $press]) => 4,
            route('inventory.index') => 4,
            route('inventory-items.show', $item) => 4,
            route('expenses.index') => 4,
            route('machines.show', $machine) => 3,
            route('employees.index') => 3,
            route('employees.show', $employee) => 3,
            route('salary-advances.index') => 3,
            route('loans.index') => 3,
            route('payroll.show', $run) => 4,
        ];
        foreach ($pages as $page => $cards) {
            $links = $this->detailLinks($this->actingAs($owner)->get($page)->assertOk());
            $this->assertCount($cards, $this->cardLinks($this->actingAs($owner)->get($page)), $page);
            foreach ($links as $link) {
                $this->actingAs($owner)->get($link)->assertOk()->assertSee('Nothing can be changed here.');
            }
        }

        $this->actingAs($owner)->get(route('details.show', ['stat' => 'item-ledger', 'item' => $item, 'show' => 'out']))->assertSee('Press 2 crew')->assertDontSee('9,000');
        $this->actingAs($owner)->get(route('details.show', ['stat' => 'machine', 'machine' => $machine, 'show' => 'discounts']))->assertSee('New roller')->assertSee('Rs 500');
        $this->actingAs($owner)->get(route('details.show', ['stat' => 'employee', 'employee' => $employee, 'show' => 'advances']))->assertSee('Rs 4,000');
        $this->actingAs($owner)->get(route('details.show', 'loans'))->assertSee('Kashif Ali')->assertSee('Rs 20,000');
        $this->actingAs($owner)->get(route('details.show', ['stat' => 'machine', 'machine' => 999999]))->assertNotFound();

        // Each row opens its own record.
        $this->actingAs($owner)->get(route('details.show', ['stat' => 'machine', 'machine' => $machine]))
            ->assertSee('data-href="'.route('records.show', ['machine-repair', MachineRepair::query()->value('id')]).'"', false);
        $this->actingAs($owner)->get(route('details.show', 'loans'))->assertSee('data-href="'.route('records.show', ['loan', Loan::query()->value('id')]).'"', false);
        $this->actingAs($owner)->get(route('details.show', 'staff'))->assertSee('data-href="'.route('employees.show', $employee).'"', false);
    }

    public function test_the_records_can_be_searched_keeping_the_card_filter(): void
    {
        $owner = User::factory()->owner()->create();
        $manager = User::factory()->create();
        CashFloat::factory()->create(['user_id' => $manager->id, 'amount' => 50000, 'note' => 'For the week']);
        Expense::factory()->create(['user_id' => $manager->id, 'amount' => 12000, 'reason' => 'Tea and diesel']);
        Expense::factory()->create(['user_id' => $manager->id, 'amount' => 4500, 'reason' => 'Nut bolts']);

        $this->actingAs($owner)->get(route('details.show', ['stat' => 'manager-cash', 'q' => 'nut']))->assertOk()
            ->assertSee('Nut bolts')->assertDontSee('Tea and diesel')->assertDontSee('For the week')->assertSee('1 record found');
        $this->actingAs($owner)->get(route('details.show', ['stat' => 'manager-cash', 'q' => '12,000']))->assertSee('Tea and diesel')->assertDontSee('Nut bolts');
        $this->actingAs($owner)->get(route('details.show', ['stat' => 'manager-cash', 'only' => 'given', 'q' => 'week']))
            ->assertSee('For the week')->assertSee('name="only" value="given"', false);
        $this->actingAs($owner)->get(route('details.show', ['stat' => 'expenses-spent', 'q' => 'nothing like this']))->assertSee('Nothing matches nothing like this');
        $this->actingAs($owner)->get(route('details.show', ['stat' => 'expenses-spent', 'q' => '4500']))->assertSee('Nut bolts')->assertDontSee('Tea and diesel');
    }

    /**
     * @return list<string>
     */
    private function detailLinks(TestResponse $response): array
    {
        preg_match_all('#href="([^"]*/details/[^"]*)"#', $response->getContent(), $m);

        return array_values(array_unique(array_map(fn (string $u) => html_entity_decode($u), $m[1])));
    }

    /**
     * @return list<string>
     */
    private function cardLinks(TestResponse $response): array
    {
        preg_match_all('#<a href="[^"]*/details/[^"]*"[^>]*kpi-link#', $response->getContent(), $m);

        return $m[0];
    }
}
