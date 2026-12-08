<?php

namespace Tests\Feature;

use App\Enums\PaperIssueKind;
use App\Enums\RimMove;
use App\Models\Book;
use App\Models\PaperIssue;
use App\Models\Party;
use App\Models\PressReturn;
use App\Models\RimLoading;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * An outside press's page: the rims sent to it from each stock, the printed rims it returns with their waste
 * (four colour 3%, single colour 2%), what is still with it, and the loading back written in Younus ka khata.
 */
class PressReturnsTest extends TestCase
{
    use RefreshDatabase;

    private function sendToPress(): array
    {
        $ali = Party::factory()->create(['name' => 'Ali Books']);
        $bilal = Party::factory()->create(['name' => 'Bilal Traders']);
        PaperIssue::factory()->create(['kind' => PaperIssueKind::Outsource, 'issued_to' => 'Al-Noor Press', 'party_id' => $ali->id, 'quantity' => 60]);
        PaperIssue::factory()->create(['kind' => PaperIssueKind::Outsource, 'issued_to' => 'al-noor press ', 'party_id' => $bilal->id, 'quantity' => 40]);
        // Our own machine and another press are not counted.
        PaperIssue::factory()->create(['kind' => PaperIssueKind::InHouse, 'issued_to' => 'Machine P-01', 'quantity' => 500]);
        PaperIssue::factory()->create(['kind' => PaperIssueKind::Outsource, 'issued_to' => 'Imran Press', 'quantity' => 70]);

        return [$ali, $bilal];
    }

    public function test_the_press_page_shows_rims_given_from_each_stock(): void
    {
        $owner = User::factory()->owner()->create();
        $this->sendToPress();

        $this->actingAs($owner)->get(route('paper.index', ['tab' => 'issues']))->assertOk()
            ->assertSee(route('paper-presses.show', ['press' => 'Al-Noor Press']), false)
            ->assertDontSee(route('paper-presses.show', ['press' => 'Machine P-01']), false);

        $this->actingAs($owner)->get(route('paper-presses.show', ['press' => 'Al-Noor Press']))->assertOk()
            ->assertSee('Total rims given')->assertSee('Remaining rims')
            ->assertSee('Ali Books')->assertSee('Bilal Traders')->assertSeeInOrder(['Total', '100'])
            ->assertSee('name="book_name"', false)->assertSee('name="form_numbers"', false)->assertSee('type="checkbox" name="colour" value="four"', false)
            ->assertSee('name="to_khata"', false);

        $this->actingAs($owner)->get(route('paper-presses.show', ['press' => 'Machine P-01']))->assertNotFound();
    }

    public function test_a_four_colour_return_takes_three_percent_waste_and_can_go_into_younus_ka_khata(): void
    {
        $owner = User::factory()->owner()->create();
        $this->sendToPress();
        Book::factory()->create(['name' => 'Urdu Qaida']);

        $this->actingAs($owner)->post(route('paper-presses.returns.store'), [
            'press' => 'Al-Noor Press', 'book_name' => 'urdu qaida', 'form_numbers' => '1-4', 'rims' => 50, 'colour' => 'four',
            'returned_on' => today()->toDateString(), 'to_khata' => '1', 'rate' => 20, 'loaded_on' => today()->toDateString(),
        ])->assertSessionHasNoErrors()->assertRedirect(route('paper-presses.show', ['press' => 'Al-Noor Press']));

        $return = PressReturn::query()->sole();
        $this->assertSame('Urdu Qaida', $return->book_name);
        $this->assertSame('1.50', $return->waste_rims);
        $this->assertSame('3.00', $return->waste_percent);

        $line = RimLoading::query()->sole();
        $this->assertSame(RimMove::FromOutside, $line->kind);
        $this->assertSame(1000, $line->amount);
        $this->assertStringContainsString('Urdu Qaida', $line->details);
        $this->assertSame($line->id, $return->rim_loading_id);
        $this->actingAs($owner)->get(route('rim-loadings.index'))->assertOk()->assertSee('Urdu Qaida');

        // 100 given − 50 returned − 1.5 waste.
        $this->actingAs($owner)->get(route('paper-presses.show', ['press' => 'Al-Noor Press']))->assertOk()->assertSee('48.5');

        // A single colour return without the khata: 2% waste, no khata line.
        $this->actingAs($owner)->post(route('paper-presses.returns.store'), [
            'press' => 'Al-Noor Press', 'book_name' => 'Islamiat 3', 'rims' => 10, 'colour' => 'single', 'returned_on' => today()->toDateString(), 'to_khata' => '0',
        ])->assertSessionHasNoErrors();
        $this->assertSame('0.20', PressReturn::query()->latest('id')->first()->waste_rims);
        $this->assertSame(1, RimLoading::query()->count());

        // More rims than were given and not yet returned (100 − 60) are refused.
        $this->actingAs($owner)->post(route('paper-presses.returns.store'), [
            'press' => 'Al-Noor Press', 'book_name' => 'Islamiat 3', 'rims' => 41, 'colour' => 'single', 'returned_on' => today()->toDateString(),
        ])->assertSessionHasErrors('rims');

        // The khata needs its rate when ticked.
        $this->actingAs($owner)->post(route('paper-presses.returns.store'), [
            'press' => 'Al-Noor Press', 'book_name' => 'Islamiat 3', 'rims' => 5, 'colour' => 'single', 'returned_on' => today()->toDateString(), 'to_khata' => '1',
        ])->assertSessionHasErrors('rate');
    }

    public function test_waste_of_each_return_adds_up_and_remaining_can_go_below_zero_as_owed(): void
    {
        $owner = User::factory()->owner()->create();
        PaperIssue::factory()->create(['kind' => PaperIssueKind::Outsource, 'issued_to' => 'Al-Noor Press', 'quantity' => 500]);
        $send = fn (int $rims, ?string $colour) => $this->actingAs($owner)->post(route('paper-presses.returns.store'), array_filter([
            'press' => 'Al-Noor Press', 'book_name' => 'Urdu Qaida', 'rims' => $rims, 'colour' => $colour, 'returned_on' => today()->toDateString(),
        ]))->assertSessionHasNoErrors();

        // 200 and 100 four colour (6 + 3 waste), 150 single colour (3 waste): 500 − 450 − 12 = 38 left.
        $send(200, 'four');
        $send(100, 'four');
        $send(150, 'single');
        $this->assertSame([6.0, 3.0, 3.0], PressReturn::query()->orderBy('id')->get()->map(fn ($r) => (float) $r->waste_rims)->all());
        $this->actingAs($owner)->get(route('paper-presses.show', ['press' => 'Al-Noor Press']))->assertOk()
            ->assertSee('Remaining rims')->assertSeeInOrder(['Waste', '12', 'Remaining rims', '38']);

        // No colour ticked: no waste. The last 50 take it to 12 below zero, owed by the press.
        $send(50, null);
        $this->assertSame(0.0, (float) PressReturn::query()->latest('id')->first()->waste_rims);
        $this->actingAs($owner)->get(route('paper-presses.show', ['press' => 'Al-Noor Press']))->assertOk()
            ->assertSee('Owed by Al-Noor Press')->assertSee('-12');
    }

    public function test_deleting_a_return_removes_its_unpaid_khata_line(): void
    {
        $owner = User::factory()->owner()->create();
        $this->sendToPress();
        $this->actingAs($owner)->post(route('paper-presses.returns.store'), [
            'press' => 'Al-Noor Press', 'book_name' => 'Urdu Qaida', 'rims' => 20, 'colour' => 'single',
            'returned_on' => today()->toDateString(), 'to_khata' => '1', 'rate' => 15, 'loaded_on' => today()->toDateString(),
        ])->assertSessionHasNoErrors();

        $this->actingAs($owner)->delete(route('records.destroy', ['press-return', PressReturn::query()->sole()->id]), ['reason' => 'Entered by mistake'])
            ->assertSessionHasNoErrors();

        $this->assertSame(0, PressReturn::query()->count());
        $this->assertSame(0, RimLoading::query()->count());
    }
}
