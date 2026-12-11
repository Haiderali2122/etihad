<?php

namespace Tests\Feature;

use App\Models\BillPayment;
use App\Models\CashFloat;
use App\Models\Expense;
use App\Models\InventoryCategory;
use App\Models\InventoryItem;
use App\Models\Party;
use App\Models\Purchase;
use App\Models\SupplierPayment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Add purchase is one supplier's bill with many rows, all into stock. Each supplier has a page like Younus's khata:
 * bills, a Pay form and an Advance form; both come off the manager's cash once and clear the oldest bills first.
 */
class SupplierKhataTest extends TestCase
{
    use RefreshDatabase;

    private function bill(User $by, string $supplier, array $rows, array $extra = []): void
    {
        $this->actingAs($by)->post(route('purchases.store-bill'), [
            'purchased_on' => today()->toDateString(), 'supplier_name' => $supplier,
            'items' => array_map(fn (array $r) => ['item' => $r[0], 'quantity' => $r[1], 'rate' => $r[2]], $rows),
        ] + $extra)->assertSessionHasNoErrors();
    }

    public function test_a_bill_with_many_rows_goes_into_stock_and_pays_only_what_was_paid_now(): void
    {
        $owner = User::factory()->owner()->create();
        $manager = User::factory()->create(['name' => 'Faisal']);
        CashFloat::factory()->create(['user_id' => $manager->id, 'amount' => 100000]);
        $chemical = InventoryCategory::factory()->create(['name' => 'Camical', 'tracks_stock' => true, 'show_as_tab' => true]);
        $alqa = InventoryItem::factory()->create(['name' => 'Alqa blu', 'inventory_category_id' => $chemical->id, 'unit' => 'kg']);

        $this->actingAs($owner)->get(route('purchases.create', ['item' => $alqa->id]))->assertOk()
            ->assertSee('value="Alqa blu"', false)->assertSee('name="items[1][item]"', false);

        // Empty rows are ignored; a new supplier and a new item are made as they are typed.
        $this->bill($owner, 'Qasim Alka Blu', [['Alqa blu', 450, 190], ['Plate cleaner', 208, 530], ['', '', '']], ['bill_no' => '77', 'paid_now' => 50000]);

        $supplier = Party::query()->where('name', 'Qasim Alka Blu')->sole();
        $purchases = Purchase::query()->orderBy('id')->get();
        $this->assertCount(2, $purchases);
        $this->assertSame(1, $purchases->pluck('receipt_no')->unique()->count());
        $this->assertStringStartsWith('PB-', $purchases->first()->receipt_no);
        $this->assertSame(450.0, $alqa->fresh()->balance());
        $cleaner = InventoryItem::query()->where('name', 'Plate cleaner')->sole();
        $this->assertSame(208.0, $cleaner->balance());
        $this->assertSame('General', $cleaner->category->name);
        $this->assertTrue($cleaner->category->show_as_tab, 'A new item gets a tab of its own.');

        // Paid now: one Cash-out line off the manager's cash, spread over this bill's rows.
        $expense = Expense::query()->sole();
        $this->assertSame(50000, (int) $expense->amount);
        $this->assertSame($manager->id, $expense->user_id);
        $this->assertSame(50000, (int) BillPayment::query()->sum('amount'));
        $this->assertSame(450 * 190 + 208 * 530 - 50000, SupplierPayment::owedTo($supplier->id));

        $this->actingAs($owner)->get(route('suppliers.show', $supplier))->assertOk()
            ->assertSee('Alqa blu')->assertSee('Plate cleaner')->assertSee('Rs '.number_format(450 * 190 + 208 * 530 - 50000));
    }

    public function test_pay_and_advance_clear_the_oldest_bills_and_an_advance_pays_the_next_bill(): void
    {
        $owner = User::factory()->owner()->create();
        $manager = User::factory()->create();
        CashFloat::factory()->create(['user_id' => $manager->id, 'amount' => 100000]);
        $this->bill($owner, 'Malik Naeem', [['Kali seyahi', 2, 7500]]);
        $this->bill($owner, 'Malik Naeem', [['Kali seyahi', 1, 7500]]);
        $supplier = Party::query()->where('name', 'Malik Naeem')->sole();
        [$first, $second] = Purchase::query()->orderBy('id')->get()->all();

        // A payment clears the oldest bill first, and cannot be more than is owed.
        $this->actingAs($owner)->post(route('suppliers.pay', $supplier), ['amount' => 99999, 'paid_on' => today()->toDateString()])->assertSessionHasErrors('amount');
        $this->actingAs($owner)->post(route('suppliers.pay', $supplier), ['amount' => 16000, 'paid_on' => today()->toDateString()])->assertSessionHasNoErrors();
        $this->assertTrue($first->fresh()->isFullyPaid());
        $this->assertSame(1000, $second->fresh()->paid_amount);

        // An advance pays what is left and the rest stays with him for the next bill.
        $this->actingAs($owner)->post(route('suppliers.advance', $supplier), ['amount' => 10000, 'paid_on' => today()->toDateString(), 'note' => 'Eid'])->assertSessionHasNoErrors();
        $this->assertTrue($second->fresh()->isFullyPaid());
        $this->assertSame(3500, SupplierPayment::advanceWith($supplier->id));
        $this->bill($owner, 'Malik Naeem', [['Kali seyahi', 1, 7500]]);
        $this->assertSame(0, SupplierPayment::advanceWith($supplier->id));
        $this->assertSame(4000, SupplierPayment::owedTo($supplier->id));

        // Both off the manager's cash, once each; the bill parts are not counted again.
        $this->assertSame(26000, (int) Expense::query()->sum('amount'));
        $this->assertSame(2, Expense::query()->count());
        $this->assertTrue(Expense::query()->get()->every(fn (Expense $e) => $e->user_id === $manager->id));

        $this->actingAs($owner)->get(route('suppliers.show', $supplier))->assertOk()->assertSee('Give advance')->assertSee('Eid');
        $this->actingAs($owner)->get(route('suppliers.index'))->assertOk()->assertSee('Malik Naeem')->assertSee('Rs 4,000');

        // Deleting the advance takes it out of Cash-out and the bills it paid are owed again.
        $advance = SupplierPayment::query()->where('kind', SupplierPayment::Advance)->sole();
        $this->actingAs($owner)->delete(route('records.destroy', ['supplier-payment', $advance->id]), ['delete_note' => 'Wrong'])->assertSessionHasNoErrors();
        $this->assertSame(16000, (int) Expense::query()->sum('amount'));
        $this->assertSame(30000 - 16000, SupplierPayment::owedTo($supplier->id));
    }

    public function test_the_last_rate_fills_in_wherever_the_item_was_bought(): void
    {
        $owner = User::factory()->owner()->create();
        $diesel = InventoryCategory::query()->whereRaw('LOWER(name) = ?', ['diesel'])->sole();
        $this->actingAs($owner)->post(route('material-bills.store'), [
            'inventory_category_id' => $diesel->id, 'spent_on' => today()->subDays(5)->toDateString(),
            'items' => [['item' => 'Matti ka tail', 'quantity' => '150', 'rate' => '200']],
        ])->assertSessionHasNoErrors();
        $this->actingAs($owner)->post(route('material-bills.store'), [
            'inventory_category_id' => $diesel->id, 'spent_on' => today()->subDay()->toDateString(),
            'items' => [['item' => 'Matti ka tail', 'quantity' => '100', 'rate' => '215']],
        ])->assertSessionHasNoErrors();
        $this->bill($owner, 'Malik Naeem', [['Kali seyahi', 2, 7500]]);

        $this->actingAs($owner)->get(route('purchases.create'))->assertOk()
            ->assertViewHas('lastRates', fn (array $rates) => $rates['Matti ka tail'] === 215.0 && $rates['Kali seyahi'] === 7500.0);
    }

    public function test_inventory_rows_no_longer_carry_pay_boxes(): void
    {
        $owner = User::factory()->owner()->create();
        $this->bill($owner, 'Ali Traders', [['Glue tin', 3, 100]]);
        $purchase = Purchase::query()->sole();

        $this->actingAs($owner)->get(route('inventory.index', ['tab' => 'purchases']))->assertOk()
            ->assertDontSee(route('purchases.pay', $purchase), false)->assertDontSee(route('purchases.pay-all'), false)
            ->assertSee(route('suppliers.show', $purchase->party_id), false)->assertSee(route('suppliers.index'), false);
    }
}
