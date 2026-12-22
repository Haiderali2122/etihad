<?php

namespace Tests\Feature;

use App\Enums\RimMove;
use App\Models\CashFloat;
use App\Models\Godown;
use App\Models\PaperReceipt;
use App\Models\PaperType;
use App\Models\Party;
use App\Models\RimLoading;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Receiving a truck takes its rent and the labour for its rims (a rate per rim), paid one way for both: by the
 * manager off his cash, or as bills in Younus ka khata, paid there like any other line.
 */
class TruckRentLabourTest extends TestCase
{
    use RefreshDatabase;

    private function receive(User $by, array $extra = []): PaperReceipt
    {
        $this->actingAs($by)->post(route('paper-receipts.store'), [
            'slip_no' => '6001', 'received_at' => now()->format('Y-m-d\TH:i'),
            'party_id' => Party::factory()->create(['name' => 'Ali Books'])->id, 'paper_type_id' => PaperType::factory()->create()->id,
            'quantity' => 776, 'truck_no' => 'LRL-1819', 'godown_id' => Godown::factory()->create()->id, 'received_by' => 'Faisal',
        ] + $extra)->assertSessionHasNoErrors();

        return PaperReceipt::query()->latest('id')->first();
    }

    public function test_ticked_rent_and_labour_go_into_younus_ka_khata(): void
    {
        $owner = User::factory()->owner()->create();
        $this->actingAs($owner)->get(route('paper-receipts.create'))->assertOk()
            ->assertSee('Rent (truck), Rs')->assertSee('Labour per rim (Rs)')->assertSee('Truck bill (rent + labour)')
            ->assertSee('Paid by manager')->assertSee('Add to Younus ka khata');

        $receipt = $this->receive($owner, ['truck_rent' => 15000, 'labour_rate' => 5, 'costs_paid_by' => 'khata']);

        $this->assertSame(15000, $receipt->truck_rent);
        $rent = $receipt->rentLine();
        $this->assertSame(15000, $rent->amount);
        $this->assertSame(PaperReceipt::TruckRent, $rent->workLabel());
        $labour = $receipt->labourLine();
        $this->assertSame(RimMove::IntoGodown, $labour->kind);
        $this->assertSame(3880, $labour->amount, '776 rims × Rs 5');
        $this->actingAs($owner)->get(route('rim-loadings.index'))->assertOk()->assertSee('Rs 18,880');

        // Changing the slip changes its lines; unticking one takes it out of the khata, the truck stays.
        $this->actingAs($owner)->put(route('paper-receipts.update', $receipt), [
            'slip_no' => '6001', 'received_at' => now()->format('Y-m-d\TH:i'), 'party_id' => $receipt->party_id, 'paper_type_id' => $receipt->paper_type_id,
            'quantity' => 776, 'godown_id' => $receipt->godown_id, 'received_by' => 'Faisal',
            'truck_rent' => 16000, 'labour_rate' => 0, 'costs_paid_by' => 'khata',
        ])->assertSessionHasNoErrors();
        $this->assertSame(16000, $receipt->rentLine()->amount);
        $this->assertNull($receipt->labourLine(), 'no labour rate, no labour line');
        $this->assertModelExists($receipt);

        // Deleting the rent line from the khata leaves the truck in stock.
        $this->actingAs($owner)->delete(route('rim-loadings.destroy', $receipt->rentLine()), ['delete_note' => 'Wrong'])->assertSessionHasNoErrors();
        $this->assertModelExists($receipt);
        $this->assertSame(0, RimLoading::query()->count());
    }

    public function test_unticked_costs_stay_on_the_slip_only(): void
    {
        $owner = User::factory()->owner()->create();
        $receipt = $this->receive($owner, ['truck_rent' => 15000, 'labour_rate' => 5]);

        $this->assertSame(15000, $receipt->truck_rent);
        $this->assertSame(0, RimLoading::query()->count());
    }

    public function test_paid_by_manager_comes_off_his_cash_not_the_khata(): void
    {
        $owner = User::factory()->owner()->create();
        $manager = User::factory()->create();
        CashFloat::factory()->create(['user_id' => $manager->id, 'amount' => 100000]);
        $receipt = $this->receive($owner, ['truck_rent' => 15000, 'labour_rate' => 5, 'costs_paid_by' => 'manager']);

        $this->assertSame(0, RimLoading::query()->count());
        $expense = $receipt->cashOutExpense()->sole();
        $this->assertSame(18880, $expense->amount, '15,000 rent + 776 rims × Rs 5');
        $this->assertSame($manager->id, $expense->user_id);
        $this->actingAs($owner)->get(route('paper-receipts.show', $receipt))->assertOk()->assertSee('Rs 18,880')->assertSee('Paid by manager');

        // Switched to the khata: the cash-out goes and the lines are added.
        $this->actingAs($owner)->put(route('paper-receipts.update', $receipt), [
            'slip_no' => '6001', 'received_at' => now()->format('Y-m-d\TH:i'), 'party_id' => $receipt->party_id, 'paper_type_id' => $receipt->paper_type_id,
            'quantity' => 776, 'godown_id' => $receipt->godown_id, 'received_by' => 'Faisal',
            'truck_rent' => 15000, 'labour_rate' => 5, 'costs_paid_by' => 'khata',
        ])->assertSessionHasNoErrors();
        $this->assertNull($receipt->cashOutExpense()->first());
        $this->assertSame(2, RimLoading::query()->count());

        // Neither ticked: the costs stay on the slip only.
        $this->actingAs($owner)->put(route('paper-receipts.update', $receipt), [
            'slip_no' => '6001', 'received_at' => now()->format('Y-m-d\TH:i'), 'party_id' => $receipt->party_id, 'paper_type_id' => $receipt->paper_type_id,
            'quantity' => 776, 'godown_id' => $receipt->godown_id, 'received_by' => 'Faisal',
            'truck_rent' => 15000, 'labour_rate' => 5, 'costs_paid_by' => '',
        ])->assertSessionHasNoErrors();
        $this->assertSame(0, RimLoading::query()->count());
        $this->assertNull($receipt->cashOutExpense()->first());
    }

    public function test_a_truck_with_a_paid_rent_cannot_be_deleted(): void
    {
        $owner = User::factory()->owner()->create();
        $receipt = $this->receive($owner, ['truck_rent' => 15000, 'costs_paid_by' => 'khata']);
        $receipt->rentLine()->forceFill(['paid_on' => today()])->save();

        $this->assertNotNull($receipt->fresh()->deletionBlocker());
    }
}
