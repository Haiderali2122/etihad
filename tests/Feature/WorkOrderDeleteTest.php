<?php

namespace Tests\Feature;

use App\Enums\RimMove;
use App\Enums\WorkOrderStage;
use App\Models\AuditLog;
use App\Models\BookFormat;
use App\Models\ContractorJob;
use App\Models\ContractorPayment;
use App\Models\Deletion;
use App\Models\Dispatch;
use App\Models\Expense;
use App\Models\Machine;
use App\Models\PaperIssue;
use App\Models\PaperReceipt;
use App\Models\PaperType;
use App\Models\Party;
use App\Models\PlateJob;
use App\Models\RimLoading;
use App\Models\User;
use App\Models\WasteEntry;
use App\Models\WorkOrder;
use App\Support\PaperStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Any work order can be deleted. Everything recorded on it is turned back (paper to stock, Younus ka khata lines
 * out, money back to the manager's cash), listed in a popup first, and the deletion is kept in the deletion log and
 * the audit log. Edits to an order are kept in the audit log too.
 */
class WorkOrderDeleteTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private PaperType $paper;

    private Party $party;

    private BookFormat $format;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->owner()->create();
        $this->paper = PaperType::factory()->create(['sheets_per_unit' => 500]);
        $this->party = Party::factory()->create();
        PaperReceipt::factory()->for($this->paper)->for($this->party)->create(['quantity' => 1000]);
        $this->format = BookFormat::factory()->create(['forms' => 10]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function form(array $overrides = []): array
    {
        return $overrides + [
            'ordered_on' => today()->toDateString(), 'book_format_id' => $this->format->id, 'copies' => 10000, 'wastage_percent' => 0,
            'paper_type_id' => $this->paper->id, 'party_id' => $this->party->id, 'mode' => 'in_house', 'machine_id' => Machine::factory()->create(['type' => 'printing'])->id,
        ];
    }

    private function balance(): int
    {
        return app(PaperStock::class)->available($this->paper->id, $this->party->id);
    }

    /**
     * An order far along: printed, carried by Younus (one line paid), folded by a contractor, part loaded.
     */
    private function orderWithWork(): WorkOrder
    {
        $this->actingAs($this->owner)->post(route('work-orders.store'), $this->form())->assertSessionHasNoErrors();
        $order = WorkOrder::query()->sole();
        $order->forceFill(['printed_copies' => 10000, 'stage' => WorkOrderStage::Binding])->save();

        RimLoading::create(['work_order_id' => $order->id, 'kind' => RimMove::ToFolding, 'loaded_on' => today(), 'rims' => 200, 'unit' => 'rims', 'rate_per_rim' => 10, 'amount' => 2000, 'loaded_by' => 'Younus', 'paid_on' => today(), 'created_by' => $this->owner->id]);
        RimLoading::create(['work_order_id' => $order->id, 'kind' => RimMove::ToPress, 'loaded_on' => today(), 'rims' => 200, 'unit' => 'rims', 'rate_per_rim' => 5, 'amount' => 1000, 'loaded_by' => 'Younus', 'created_by' => $this->owner->id]);
        ContractorJob::factory()->create(['work_order_id' => $order->id]);
        ContractorPayment::factory()->create(['work_order_id' => $order->id, 'amount' => 3000, 'created_by' => $this->owner->id]);
        Dispatch::factory()->create(['work_order_id' => $order->id, 'copies' => 2500, 'labour_amount' => 500, 'labour_paid_to' => 'Loaders', 'created_by' => $this->owner->id]);
        WasteEntry::query()->create(['work_order_id' => $order->id, 'recorded_on' => today(), 'stage' => 'printing', 'quantity' => 5, 'unit' => 'kg', 'responsible' => 'Press', 'disposal' => 'kept', 'created_by' => $this->owner->id]);
        PlateJob::factory()->create(['work_order_id' => $order->id]);

        return $order->refresh();
    }

    public function test_the_delete_popup_lists_everything_that_is_turned_back(): void
    {
        $order = $this->orderWithWork();

        $this->actingAs($this->owner)->get(route('work-orders.show', $order))->assertOk()
            ->assertSee('Delete '.$order->number.'?')
            ->assertSee('200 rims of '.$this->paper->code.' go back into '.$this->party->name)
            ->assertSee('Rs 2,000 is taken out of the khata.')
            ->assertSee('Rs 2,000 comes back to')
            ->assertSee('Rs 1,000 is taken out of the khata.')
            ->assertSee('is taken out of their hisab')
            ->assertSee('Rs 3,000')
            ->assertSee('(2,500 copies) is taken off the dispatch list')
            ->assertSee('Waste entry of 5 kg is removed.')
            ->assertSee('it is no longer linked to this order')
            ->assertSee('Yes, delete and turn these back');
    }

    public function test_deleting_an_order_far_along_turns_everything_back(): void
    {
        $order = $this->orderWithWork();
        $this->assertSame(800, $this->balance());
        $this->assertGreaterThan(0, Expense::query()->count());

        $this->actingAs($this->owner)->delete(route('work-orders.destroy', $order), ['delete_note' => 'Entered for the wrong party'])
            ->assertRedirect(route('work-orders.index'))->assertSessionHas('status', $order->number.' deleted.');

        $this->assertModelMissing($order);
        $this->assertSame(1000, $this->balance());
        $this->assertSame(0, PaperIssue::query()->count());
        $this->assertSame(0, RimLoading::query()->count());
        $this->assertSame(0, ContractorJob::query()->count());
        $this->assertSame(0, ContractorPayment::query()->count());
        $this->assertSame(0, Dispatch::query()->count());
        $this->assertSame(0, WasteEntry::query()->count());
        // Money paid for its work comes back to the cash it came from.
        $this->assertSame(0, Expense::query()->count());
        // The plate bill is the processor's and stays, unlinked.
        $this->assertNull(PlateJob::query()->sole()->work_order_id);

        // The deletion log has the order with the reason, and each record that went with it.
        $logged = Deletion::query()->where('kind', 'Work order')->sole();
        $this->assertSame('Entered for the wrong party', $logged->note);
        $this->assertTrue(Deletion::query()->where('note', 'like', '%Deleted with work order '.$order->number)->exists());
        $this->assertGreaterThanOrEqual(7, Deletion::query()->count());

        // The audit log has the deleted order and what was turned back.
        $audit = AuditLog::query()->where('subject_type', $order->getMorphClass())->where('event', 'deleted')->sole();
        $this->assertSame($order->number, $audit->diff['number'][0]);
        $this->assertStringContainsString('go back into', $audit->diff['turned_back'][0]);
        $this->actingAs($this->owner)->get(route('audit.index', ['type' => 'orders']))->assertOk()
            ->assertSee('Work order '.$order->number)->assertSee('Turned back by the delete')->assertSee('Removed');
    }

    public function test_an_order_with_nothing_recorded_is_deleted_and_its_rims_go_back(): void
    {
        $this->actingAs($this->owner)->post(route('work-orders.store'), $this->form())->assertSessionHasNoErrors();
        $order = WorkOrder::query()->sole();
        $this->assertSame(800, $this->balance());

        $this->actingAs($this->owner)->get(route('work-orders.show', $order))->assertSee('200 rims of');
        $this->actingAs($this->owner)->delete(route('work-orders.destroy', $order))->assertRedirect(route('work-orders.index'));

        $this->assertModelMissing($order);
        $this->assertSame(1000, $this->balance());
    }

    public function test_edits_and_moving_back_are_kept_in_the_audit_log(): void
    {
        $this->actingAs($this->owner)->post(route('work-orders.store'), $this->form())->assertSessionHasNoErrors();
        $order = WorkOrder::query()->sole();

        $this->actingAs($this->owner)->put(route('work-orders.update', $order), $this->form(['machine_id' => $order->machine_id, 'copies' => 15000, 'note' => 'Rush', 'confirmed' => 1]))
            ->assertRedirect(route('work-orders.show', $order));
        $edit = AuditLog::query()->where('subject_type', $order->getMorphClass())->where('event', 'updated')->sole();
        $this->assertSame(['10,000', '15,000'], $edit->diff['copies']);
        $this->assertSame(['200', '300'], $edit->diff['rims_needed']);
        $this->assertSame([null, 'Rush'], $edit->diff['note']);
        $this->assertSame($order->number, $edit->orderNumber());

        $order->refresh()->forceFill(['stage' => WorkOrderStage::ToFolding])->save();
        $this->actingAs($this->owner)->patch(route('work-orders.back', $order))->assertSessionHasNoErrors();
        $this->assertTrue(AuditLog::query()->where('event', 'updated')->where('diff', 'like', '%Loading to folding%')->exists());

        $this->actingAs($this->owner)->get(route('audit.index', ['type' => 'orders', 'q' => $order->number]))->assertOk()
            ->assertSee('Work order '.$order->number)->assertSee('15,000')->assertSee(route('work-orders.show', $order));
    }
}
