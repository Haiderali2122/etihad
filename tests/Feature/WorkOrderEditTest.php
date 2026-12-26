<?php

namespace Tests\Feature;

use App\Enums\PartyKind;
use App\Enums\RimMove;
use App\Enums\WorkOrderStage;
use App\Models\BookFormat;
use App\Models\Machine;
use App\Models\PaperReceipt;
use App\Models\PaperType;
use App\Models\Party;
use App\Models\RimLoading;
use App\Models\User;
use App\Models\WorkOrder;
use App\Support\PaperStock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Every order still in progress can be corrected. Anything else the change touches (paper issued from stock,
 * where it went, Younus's printing lines) is shown in a popup first and changed only once confirmed.
 * An order can also go back a stage; nothing recorded is deleted.
 */
class WorkOrderEditTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private PaperType $paper;

    private Party $party;

    private BookFormat $format;

    protected function setUp(): void
    {
        parent::setUp();
        $this->manager = User::factory()->create();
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

    public function test_the_edit_form_opens_with_the_order_filled_in(): void
    {
        $this->actingAs($this->manager)->post(route('work-orders.store'), $this->form(['note' => 'Rush job']))->assertSessionHasNoErrors();
        $order = WorkOrder::query()->sole();

        $this->actingAs($this->manager)->get(route('work-orders.show', $order))->assertOk()->assertSee(route('work-orders.edit', $order));
        $this->actingAs($this->manager)->get(route('work-orders.edit', $order))->assertOk()
            ->assertSee('Edit work order '.$order->number)->assertSee('value="10000"', false)->assertSee('value="Rush job"', false)
            ->assertSee('Save changes');
    }

    public function test_changing_the_rims_asks_first_then_changes_the_paper_issued(): void
    {
        $this->actingAs($this->manager)->post(route('work-orders.store'), $this->form())->assertSessionHasNoErrors();
        $order = WorkOrder::query()->sole();
        $this->assertSame(200, $order->rims_needed);
        $this->assertSame(800, $this->balance());

        // Not confirmed: nothing changes, the popup lists what would.
        $this->actingAs($this->manager)->from(route('work-orders.edit', $order))->put(route('work-orders.update', $order), $this->form(['copies' => 15000]))
            ->assertRedirect(route('work-orders.edit', $order))->assertSessionHas('editChanges', fn (array $c) => str_contains($c[0], 'changes from 200 to 300 rims'));
        $this->assertSame(200, $order->refresh()->rims_needed);
        $this->assertSame(800, $this->balance());
        $this->actingAs($this->manager)->get(route('work-orders.edit', $order))->assertSee('This also changes')->assertSee('Yes, save and change these');

        // Confirmed: the order and its paper issue change together.
        $this->actingAs($this->manager)->put(route('work-orders.update', $order), $this->form(['copies' => 15000, 'confirmed' => 1]))
            ->assertRedirect(route('work-orders.show', $order));
        $this->assertSame([15000, 300], [$order->refresh()->copies, $order->rims_needed]);
        $this->assertSame(300, $order->paperIssue->quantity);
        $this->assertSame(700, $this->balance());
    }

    public function test_a_change_that_touches_nothing_else_saves_straight_away(): void
    {
        $this->actingAs($this->manager)->post(route('work-orders.store'), $this->form())->assertSessionHasNoErrors();
        $order = WorkOrder::query()->sole();

        $this->actingAs($this->manager)->put(route('work-orders.update', $order), $this->form(['machine_id' => $order->machine_id, 'note' => 'Fixed', 'due_on' => today()->addWeek()->toDateString()]))
            ->assertRedirect(route('work-orders.show', $order))->assertSessionMissing('editChanges');
        $this->assertSame('Fixed', $order->refresh()->note);
    }

    public function test_a_new_printing_rate_changes_younus_unpaid_printing_lines_once_confirmed(): void
    {
        $press = Party::factory()->create(['kind' => PartyKind::Press, 'name' => 'Al-Noor Press']);
        $outside = ['mode' => 'outsource', 'machine_id' => null, 'press_id' => $press->id, 'printing_rate' => 40];
        $this->actingAs($this->manager)->post(route('work-orders.store'), $this->form($outside))->assertSessionHasNoErrors();
        $order = WorkOrder::query()->sole();
        $this->actingAs($this->manager)->post(route('work-orders.younus-paper', $order), ['carried_on' => today()->toDateString(), 'younus_rims' => 200, 'younus_rate' => 5])->assertSessionHasNoErrors();
        $line = $order->rimLoadings()->where('kind', RimMove::Printing)->sole();
        $this->assertSame(8000, $line->amount);

        $this->actingAs($this->manager)->put(route('work-orders.update', $order), $this->form(['printing_rate' => 45] + $outside))
            ->assertSessionHas('editChanges', fn (array $c) => collect($c)->contains(fn ($m) => str_contains($m, 'Rs 8,000 → Rs 9,000')));
        $this->assertSame(8000, $line->refresh()->amount);

        $this->actingAs($this->manager)->put(route('work-orders.update', $order), $this->form(['printing_rate' => 45, 'confirmed' => 1] + $outside))->assertSessionHasNoErrors();
        $this->assertSame(9000, $line->refresh()->amount);
        $this->assertSame(1000, RimLoading::query()->where('kind', RimMove::ToOutside)->sole()->amount, 'carrying is left as entered');
    }

    public function test_changes_that_would_break_records_are_refused(): void
    {
        $press = Party::factory()->create(['kind' => PartyKind::Press]);
        $this->actingAs($this->manager)->post(route('work-orders.store'), $this->form())->assertSessionHasNoErrors();
        $order = WorkOrder::query()->sole();

        // More rims than the stock holds (its own 200 count as in stock).
        $this->actingAs($this->manager)->put(route('work-orders.update', $order), $this->form(['copies' => 60000, 'confirmed' => 1]))->assertSessionHasErrors('paper_type_id');
        // In-house or outside cannot change once printing work is recorded.
        $this->actingAs($this->manager)->post(route('work-orders.younus-paper', $order), ['carried_on' => today()->toDateString(), 'younus_rims' => 200, 'younus_rate' => 5])->assertSessionHasNoErrors();
        $this->actingAs($this->manager)->put(route('work-orders.update', $order), $this->form(['mode' => 'outsource', 'machine_id' => null, 'press_id' => $press->id, 'printing_rate' => 40, 'confirmed' => 1]))
            ->assertSessionHasErrors('order');
        $this->assertSame(200, $order->refresh()->rims_needed);

        // A dispatched order is closed.
        $order->forceFill(['stage' => WorkOrderStage::Dispatched])->save();
        $this->actingAs($this->manager)->get(route('work-orders.edit', $order))->assertStatus(409);
    }

    public function test_an_order_moves_back_a_stage_and_keeps_what_was_recorded(): void
    {
        $this->actingAs($this->manager)->post(route('work-orders.store'), $this->form())->assertSessionHasNoErrors();
        $order = WorkOrder::query()->sole();
        $this->actingAs($this->manager)->patch(route('work-orders.advance', $order), ['printed_copies' => 10000, 'printed_on' => today()->toDateString()])->assertSessionHasNoErrors();
        $this->assertSame(WorkOrderStage::ToFolding, $order->refresh()->stage);

        $this->actingAs($this->manager)->get(route('work-orders.show', $order))->assertOk()
            ->assertSee('Move back to Printing')->assertSee('10,000 printed copies stay recorded');
        $this->actingAs($this->manager)->patch(route('work-orders.back', $order))->assertSessionHasNoErrors();
        $this->assertSame(WorkOrderStage::Printing, $order->refresh()->stage);
        $this->assertSame(10000, $order->printed_copies);

        // Printing is the first stage once paper is out.
        $this->actingAs($this->manager)->patch(route('work-orders.back', $order))->assertSessionHasErrors('stage');
    }
}
