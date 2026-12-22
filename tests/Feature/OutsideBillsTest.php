<?php

namespace Tests\Feature;

use App\Enums\PaperIssueKind;
use App\Models\Book;
use App\Models\BookFormat;
use App\Models\CashFloat;
use App\Models\Expense;
use App\Models\OutsideBill;
use App\Models\OutsideBoardSend;
use App\Models\OutsidePressPayment;
use App\Models\PaperIssue;
use App\Models\PressReturn;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Outside press printing bills (rate per colour × colours × rims) and outer office work bills (formas × rate ×
 * thousands of books, plus pinning, and books sent to the board office), paid from the press's page or right away.
 */
class OutsideBillsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->owner()->create();
        $this->manager = User::factory()->create(['name' => 'Faisal']);
        CashFloat::factory()->create(['user_id' => $this->manager->id, 'amount' => 2000000]);
    }

    public function test_the_printing_bill_offers_outside_presses_and_their_unbilled_rims_and_prices_per_colour(): void
    {
        PaperIssue::factory()->create(['kind' => PaperIssueKind::Outsource, 'issued_to' => 'Al-Noor Press', 'quantity' => 100]);
        PaperIssue::factory()->create(['kind' => PaperIssueKind::InHouse, 'issued_to' => 'Machine 1', 'quantity' => 500]);
        PressReturn::factory()->create(['press_name' => 'Al-Noor Press', 'rims' => 40]);

        $this->actingAs($this->owner)->get(route('outside-bills.printing'))->assertOk()
            ->assertSee('Outside press printing bill')->assertSee('Outer office work bill')
            ->assertSee('<option value="Al-Noor Press">', false)->assertDontSee('<option value="Machine 1">', false)
            ->assertSee('name="rows[0][press_name]"', false)
            // Book and forma are one box, picked from the saved books.
            ->assertSee('Book and forma')->assertSee('name="rows[0][book_name]"', false)->assertDontSee('name="rows[0][form_numbers]"', false);
        $this->assertSame(['Al-Noor Press' => 40.0], OutsideBill::unbilledRims(), 'Picking the press fills in the 40 rims it sent back.');

        // Four colour at 150 a colour is 600 a rim; an empty row is left out; the name is spelled as the press's.
        $this->actingAs($this->owner)->post(route('outside-bills.store'), ['kind' => 'printing', 'billed_on' => today()->toDateString(), 'rows' => [
            ['press_name' => ' al-noor press', 'book_name' => 'Urdu 5', 'form_numbers' => '1-4', 'colour' => 'Four colour', 'rate' => 150, 'rims' => 30],
            ['press_name' => 'Al-Noor Press', 'book_name' => 'Math 3', 'colour' => '2 colour', 'rate' => 150, 'rims' => 10],
            ['press_name' => '', 'book_name' => '', 'rate' => '', 'rims' => ''],
        ]])->assertSessionHasNoErrors()->assertRedirect(route('outside-bills.printing'));

        $bills = OutsideBill::query()->orderBy('id')->get();
        $this->assertSame([1, 2], $bills->pluck('bill_no')->all());
        $this->assertSame(['Al-Noor Press', 'Al-Noor Press'], $bills->pluck('press_name')->all());
        $this->assertSame(4, $bills[0]->colours);
        $this->assertSame(18000, $bills[0]->amount, '150 × 4 × 30');
        $this->assertSame(3000, $bills[1]->amount, '150 × 2 × 10');
        $this->assertSame(['Al-Noor Press' => 0.0], OutsideBill::unbilledRims(), 'All 40 rims returned are billed now.');
        $this->assertSame(0, Expense::query()->count(), 'Nothing paid yet.');

        $this->actingAs($this->owner)->get(route('outside-bills.printing'))->assertOk()->assertSee('Rs 18,000')->assertSee('Unpaid');
    }

    public function test_the_outer_office_bill_multiplies_formas_rate_and_thousands_adds_pinning_and_counts_books_sent_to_board(): void
    {
        $book = Book::factory()->create(['name' => 'Urdu 5']);
        BookFormat::factory()->create(['book_id' => $book->id, 'name' => '20x30', 'forms' => 22]);

        $this->actingAs($this->owner)->get(route('outside-bills.office'))->assertOk()
            ->assertSee('<option value="Urdu 5 — 20x30">22 formas</option>', false)->assertSee('No books sent to the board yet');

        $this->actingAs($this->owner)->post(route('outside-bills.store'), ['kind' => 'office_work', 'billed_on' => today()->toDateString(), 'pay_now' => 1, 'rows' => [
            ['press_name' => 'Rehman Binders', 'book_name' => 'Urdu 5 — 20x30', 'forms' => 22, 'rate' => 210, 'books' => 200, 'to_board' => 1, 'board_books' => 150000],
            ['press_name' => 'Rehman Binders', 'book_name' => 'Math 3', 'forms' => 10, 'rate' => 100, 'books' => 5, 'pinning' => 1, 'pinning_rate' => 300],
        ]])->assertSessionHasNoErrors();

        [$first, $second] = OutsideBill::query()->orderBy('id')->get()->all();
        $this->assertSame(924000, $first->amount, '22 × 210 × 200');
        $this->assertSame(150000, (int) OutsideBoardSend::query()->sum('books'));
        $this->assertSame(50000, OutsideBill::boardLeft('Rehman Binders', 'Urdu 5 — 20x30'), '200 thousand made, 150,000 sent.');
        $this->assertSame(6500, $second->amount, '10 × 100 × 5 + 300 × 5 for pinning');

        // Paid now: one payment for the office, off the manager's cash, on these bills.
        $payment = OutsidePressPayment::query()->sole();
        $this->assertSame(930500, $payment->amount);
        $this->assertSame([$first->id, $second->id], $payment->bill_ids);
        $expense = Expense::query()->sole();
        $this->assertSame($this->manager->id, $expense->user_id);
        $this->assertSame('Rehman Binders', $expense->paid_to);

        $this->actingAs($this->owner)->get(route('paper-presses.show', ['press' => 'Rehman Binders']))->assertOk()
            ->assertSee('Rs 930,500')->assertDontSee('Unpaid')
            ->assertSee('150,000 sent · 55,000 still with Rehman Binders');

        // More sent later from the office's page; never more than it still has.
        $this->actingAs($this->owner)->post(route('outside-presses.board'), ['press' => 'rehman binders', 'book_name' => 'urdu 5 — 20x30', 'books' => 60000, 'sent_on' => today()->toDateString()])
            ->assertSessionHasErrors('books');
        $this->actingAs($this->owner)->post(route('outside-presses.board'), ['press' => 'rehman binders', 'book_name' => 'urdu 5 — 20x30', 'books' => 20000, 'sent_on' => today()->toDateString()])
            ->assertSessionHasNoErrors()->assertRedirect(route('paper-presses.show', ['press' => 'Rehman Binders']));
        $this->assertSame('Urdu 5 — 20x30', OutsideBoardSend::query()->latest('id')->value('book_name'));
        $this->assertSame(30000, OutsideBill::boardLeft('Rehman Binders', 'Urdu 5 — 20x30'));

        // The dashboard card shows what the office sent to the board and still has, and opens its page.
        $this->actingAs($this->owner)->get(route('dashboard'))->assertOk()
            ->assertSee('Rehman Binders: sent to board')->assertSee('170,000')->assertSee('35,000 still with them')
            ->assertSee(route('paper-presses.show', ['press' => 'Rehman Binders']).'#board', false);
        $this->actingAs($this->owner)->get(route('outside-bills.office'))->assertOk()->assertSeeInOrder(['Books sent to the board office', 'Rehman Binders', 'Urdu 5 — 20x30', '200,000', '170,000', '30,000']);
    }

    public function test_the_press_page_pays_the_oldest_bills_first_and_an_advance_is_used_by_the_next_bill(): void
    {
        $bill = fn (int $rims) => $this->actingAs($this->owner)->post(route('outside-bills.store'), ['kind' => 'printing', 'billed_on' => today()->toDateString(), 'rows' => [
            ['press_name' => 'Imran Press', 'book_name' => 'Urdu 5', 'colour' => 'Single colour', 'rate' => 100, 'rims' => $rims],
        ]]);
        $bill(10)->assertSessionHasNoErrors();
        $bill(20)->assertSessionHasNoErrors();
        [$old, $new] = OutsideBill::query()->orderBy('id')->get()->all();

        // More than is owed cannot be paid; the rest goes on as an advance instead.
        $this->actingAs($this->owner)->post(route('outside-presses.pay'), ['press' => 'imran press', 'amount' => 5000, 'paid_on' => today()->toDateString()])
            ->assertSessionHasErrors('amount');
        $this->actingAs($this->owner)->post(route('outside-presses.pay'), ['press' => 'imran press', 'amount' => 1500, 'paid_on' => today()->toDateString()])
            ->assertSessionHasNoErrors()->assertRedirect(route('paper-presses.show', ['press' => 'Imran Press']));
        $paid = OutsideBill::paidMap();
        $this->assertSame(1000, $paid[$old->id], 'The oldest bill is paid first.');
        $this->assertSame(500, $paid[$new->id]);

        $this->actingAs($this->owner)->post(route('outside-presses.advance'), ['press' => 'Imran Press', 'amount' => 3000, 'paid_on' => today()->toDateString()])->assertSessionHasNoErrors();
        $this->assertSame(-1500, OutsideBill::balanceOf('Imran Press'), 'Rs 1,500 is left as an advance.');
        $bill(10)->assertSessionHasNoErrors();
        $this->assertSame(1000, OutsideBill::paidMap()[OutsideBill::query()->latest('id')->value('id')], 'The next bill uses the advance.');
        $this->assertSame(2, Expense::query()->count(), 'Each payment is in Cash-out.');

        $this->actingAs($this->owner)->get(route('paper-presses.show', ['press' => 'Imran Press']))->assertOk()
            ->assertSee('Advance with Imran Press')->assertSee('Rs 500');

        // Deleting the payment takes it out of Cash-out too.
        $payment = OutsidePressPayment::query()->where('kind', 'advance')->sole();
        $this->actingAs($this->owner)->delete(route('records.destroy', ['outside-press-payment', $payment->id]), ['delete_note' => 'Typed twice'])->assertSessionHasNoErrors();
        $this->assertSame(1, Expense::query()->count());
    }

    public function test_a_row_needs_its_press_book_rate_and_rims(): void
    {
        $this->actingAs($this->owner)->post(route('outside-bills.store'), ['kind' => 'printing', 'billed_on' => today()->toDateString(), 'rows' => [
            ['press_name' => 'Imran Press', 'book_name' => '', 'rate' => 100, 'rims' => ''],
        ]])->assertSessionHasErrors(['rows.0.book_name', 'rows.0.rims']);
        $this->actingAs($this->owner)->post(route('outside-bills.store'), ['kind' => 'office_work', 'billed_on' => today()->toDateString(), 'rows' => [
            ['press_name' => 'Rehman Binders', 'book_name' => 'Urdu 5', 'forms' => 22, 'rate' => 210, 'books' => 2, 'to_board' => 1],
        ]])->assertSessionHasErrors('rows.0.board_books');
        $this->assertSame(0, OutsideBill::query()->count());
    }
}
