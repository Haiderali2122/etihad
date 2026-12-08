<?php

namespace Tests\Feature;

use App\Enums\BuyerEntryKind;
use App\Enums\PartyKind;
use App\Enums\WorkOrderStage;
use App\Models\BuyerEntry;
use App\Models\Contractor;
use App\Models\ContractorJob;
use App\Models\ContractorPayment;
use App\Models\Dispatch;
use App\Models\Party;
use App\Models\PlateJob;
use App\Models\RimLoading;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\YounusPayment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The production cards (orders, dispatch, buyers, contractors, plates, Younus) open the records behind their figures.
 */
class StatDetailsProductionTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->owner()->create();
    }

    /**
     * Each card on the page links to a details page that opens and shows the expected text.
     *
     * @param  array<int, array{0: array<string, mixed>|string, 1: string}>  $cards
     */
    private function assertCardsOpen(string $page, array $cards): void
    {
        $html = $this->actingAs($this->owner)->get($page)->assertOk();
        foreach ($cards as [$params, $expect]) {
            $url = route('details.show', $params);
            $html->assertSee($url);
            $this->actingAs($this->owner)->get($url)->assertOk()->assertSee('Nothing can be changed here.')->assertSee($expect, false);
        }
    }

    public function test_work_order_cards_list_their_orders_and_records(): void
    {
        $order = WorkOrder::factory()->create(['number' => 'WO-7001', 'stage' => WorkOrderStage::Folding, 'due_on' => today()->subDays(3)]);
        // Saving starts an order, so it is put back to waiting quietly.
        WorkOrder::factory()->create(['number' => 'WO-7002'])->forceFill(['stage' => WorkOrderStage::Waiting])->saveQuietly();
        $contractor = Contractor::factory()->create(['name' => 'Folder Karim']);
        ContractorJob::factory()->create(['contractor_id' => $contractor->id, 'work_order_id' => $order->id, 'amount' => 4200]);
        RimLoading::factory()->create(['work_order_id' => $order->id, 'amount' => 750]);
        Dispatch::factory()->create(['work_order_id' => $order->id, 'copies' => 2500, 'labour_amount' => 900]);

        $this->assertCardsOpen(route('work-orders.index'), [
            ['orders-in-production', 'WO-7001'],
            ['orders-waiting', 'WO-7002'],
            ['orders-overdue', 'WO-7001'],
        ]);
        $this->assertCardsOpen(route('work-orders.show', $order), [
            [['stat' => 'order-paper', 'order' => $order->id], '206'],
            [['stat' => 'order-younus', 'order' => $order->id], 'Rs 750'],
            [['stat' => 'order-contractors', 'order' => $order->id], 'Folder Karim'],
            [['stat' => 'order-dispatched', 'order' => $order->id], '2,500'],
        ]);
        $this->assertCardsOpen(route('dispatches.index'), [['dispatched-month', 'Rs 900']]);

        $this->actingAs($this->owner)->get(route('details.show', ['stat' => 'order-paper', 'order' => 999999]))->assertNotFound();
    }

    public function test_buyer_and_contractor_cards_list_their_entries(): void
    {
        $buyer = Party::factory()->kind(PartyKind::Buyer)->create();
        Dispatch::factory()->create(['buyer_id' => $buyer->id, 'copies' => 3100]);
        BuyerEntry::factory()->create(['party_id' => $buyer->id, 'amount' => 50000]);
        BuyerEntry::factory()->create(['party_id' => $buyer->id, 'kind' => BuyerEntryKind::Adjustment, 'amount' => 20000]);

        $this->assertCardsOpen(route('buyers.show', $buyer), [
            [['stat' => 'buyer-dispatches', 'buyer' => $buyer->id], '3,100'],
            [['stat' => 'buyer-advances', 'buyer' => $buyer->id], 'Rs 50,000'],
            [['stat' => 'buyer-advances', 'buyer' => $buyer->id, 'show' => 'left'], 'Rs 30,000'],
        ]);

        $owed = Contractor::factory()->create(['name' => 'Binder Aslam']);
        ContractorJob::factory()->create(['contractor_id' => $owed->id, 'amount' => 9000]);
        ContractorPayment::factory()->create(['contractor_id' => $owed->id, 'amount' => 4000]);
        $ahead = Contractor::factory()->create(['name' => 'Folder Nadeem']);
        ContractorPayment::factory()->create(['contractor_id' => $ahead->id, 'amount' => 3000]);

        $this->assertCardsOpen(route('contractors.index'), [
            ['contractors-owed', 'Binder Aslam'],
            ['contractors-advanced', 'Folder Nadeem'],
            ['contractor-jobs-open', 'Binder Aslam'],
        ]);
        $this->assertCardsOpen(route('contractors.show', $owed), [
            [['stat' => 'contractor-earned', 'contractor' => $owed->id], 'Rs 9,000'],
            [['stat' => 'contractor-paid', 'contractor' => $owed->id], 'Rs 4,000'],
            [['stat' => 'contractor-balance', 'contractor' => $owed->id], 'Rs 5,000'],
        ]);
    }

    public function test_plate_and_younus_cards_list_their_bills(): void
    {
        $processor = Party::factory()->kind(PartyKind::PlateProcessor)->create(['name' => 'Plates Asif']);
        PlateJob::factory()->create(['party_id' => $processor->id, 'plates' => 12, 'amount' => 1500]);

        $this->assertCardsOpen(route('plate-jobs.index'), [
            [['stat' => 'plate-bills', 'processor' => null], 'Plates Asif'],
            [['stat' => 'plate-bills', 'processor' => null, 'show' => 'paid'], 'Rs 0'],
            [['stat' => 'plate-advance', 'processor' => null], 'Rs 0'],
            [['stat' => 'plate-bills', 'processor' => null, 'show' => 'due'], 'Rs 1,500'],
        ]);
        $this->assertCardsOpen(route('processors.show', $processor), [
            [['stat' => 'processor-plates', 'processor' => $processor->id], '12'],
            [['stat' => 'processor-plates', 'processor' => $processor->id, 'show' => 'held'], '12'],
            [['stat' => 'plate-bills', 'processor' => $processor->id, 'show' => 'paid'], 'Plates Asif'],
            [['stat' => 'plate-bills', 'processor' => $processor->id, 'show' => 'due'], 'Rs 1,500'],
        ]);

        RimLoading::factory()->create(['amount' => 800]);
        YounusPayment::query()->create(['kind' => YounusPayment::Advance, 'paid_on' => today(), 'amount' => 300, 'note' => 'Chai advance']);
        $week = YounusPayment::weekStart(today())->toDateString();

        $this->assertCardsOpen(route('rim-loadings.index'), [
            [['stat' => 'younus-week-bill', 'week' => $week], 'Rs 800'],
            [['stat' => 'younus-week-advances', 'week' => $week], 'Chai advance'],
            ['younus-to-pay', 'Rs 500'],
        ]);
    }
}
