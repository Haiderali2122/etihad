<?php

namespace App\Http\Controllers;

use App\Enums\PartyKind;
use App\Http\Requests\StoreMaterialPurchaseRequest;
use App\Http\Requests\StorePurchaseBillRequest;
use App\Http\Requests\StorePurchaseRequest;
use App\Models\ExpenseItem;
use App\Models\InventoryCategory;
use App\Models\InventoryItem;
use App\Models\MaterialBillItem;
use App\Models\Party;
use App\Models\Purchase;
use App\Models\SupplierPayment;
use App\Support\ItemPicker;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class PurchaseController extends Controller
{
    /**
     * Add purchase: one supplier's bill, a row per item (typed or picked) with its quantity and rate, like Add
     * expense. ?item= starts the first row with that item, ?supplier= fills in the supplier.
     */
    public function create(Request $request): View
    {
        $items = InventoryItem::query()->active()->with('category')
            ->whereHas('category', fn ($q) => $q->active())->orderBy('name')->get();
        $labels = ItemPicker::labels($items);
        $start = $items->firstWhere('id', $request->integer('item'));
        $rates = $this->lastRates();

        return view('purchases.create', [
            'parties' => Party::query()->active()->where('kind', '!=', PartyKind::Press)->orderBy('name')->get(),
            'labels' => $labels,
            // The rate last paid for each item fills in when it is picked.
            'lastRates' => collect($labels)->map(fn (InventoryItem $item) => (float) ($rates[$item->id] ?? 0))->filter()->all(),
            'startItem' => $start ? (string) array_search($start, $labels, true) : null,
            'supplierId' => $request->integer('supplier') ?: null,
        ]);
    }

    /**
     * One supplier's bill: each row becomes a purchase (into stock) of the item with that name, made under
     * "General" the first time; all rows share one receipt number. Money paid now comes off the manager's cash
     * once and goes on this bill first.
     */
    public function storeBill(StorePurchaseBillRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $attachment = $this->storeAttachment($request, 'purchases');

        $purchases = DB::transaction(function () use ($data, $attachment, $request) {
            $purchases = collect($data['items'])->map(fn (array $row) => Purchase::create([
                'purchased_on' => $data['purchased_on'], 'party_id' => $data['party_id'],
                'inventory_item_id' => ItemPicker::findOrCreateForPurchase($row['item'])->getKey(),
                'quantity' => $row['quantity'], 'rate' => $row['rate'],
                'amount' => (int) round((float) $row['quantity'] * (float) $row['rate']),
                'bill_no' => $data['bill_no'] ?? null, 'note' => $data['note'] ?? null,
                'attachment' => $attachment, 'created_by' => $request->user()->id,
            ]));
            $receiptNo = 'PB-'.str_pad((string) $purchases->first()->id, 5, '0', STR_PAD_LEFT);
            Purchase::query()->whereKey($purchases->pluck('id'))->update(['receipt_no' => $receiptNo]);

            $paid = min((int) ($data['paid_now'] ?? 0), (int) $purchases->sum(fn (Purchase $p) => $p->fresh()->unpaid()));
            if ($paid > 0) {
                SupplierPayment::create([
                    'party_id' => $data['party_id'], 'kind' => SupplierPayment::Payment, 'paid_on' => $data['purchased_on'],
                    'amount' => $paid, 'note' => filled($data['bill_no'] ?? null) ? __('Bill :no', ['no' => $data['bill_no']]) : null,
                    'created_by' => $request->user()->id,
                ]);
                SupplierPayment::applyFor((int) $data['party_id'], $purchases->pluck('id')->all());
            }

            return $purchases;
        });

        return redirect()->route('suppliers.show', $data['party_id'])->with('status', __('Purchase saved: :n items, Rs :total.', [
            'n' => $purchases->count(), 'total' => number_format($purchases->sum('amount')),
        ]));
    }

    /**
     * The rate last paid for each item, wherever it was bought: Add purchase, a Diesel / Glue / Ink bill, or an
     * expense line. The latest date wins.
     *
     * @return array<int, float>
     */
    private function lastRates(): array
    {
        $rows = Purchase::query()->notRejected()->get(['inventory_item_id', 'rate', 'purchased_on'])
            ->map(fn (Purchase $p) => [$p->inventory_item_id, (float) $p->rate, $p->purchased_on->toDateString()])
            ->concat(MaterialBillItem::query()->join('material_bills', 'material_bills.id', '=', 'material_bill_items.material_bill_id')
                ->whereNotNull('material_bill_items.inventory_item_id')->whereNotNull('material_bill_items.rate')
                ->get(['material_bill_items.inventory_item_id', 'material_bill_items.rate', 'material_bills.bill_on'])
                ->map(fn ($l) => [(int) $l->inventory_item_id, (float) $l->rate, substr((string) $l->bill_on, 0, 10)]))
            ->concat(ExpenseItem::query()->join('expenses', 'expenses.id', '=', 'expense_items.expense_id')
                ->whereNotNull('expense_items.inventory_item_id')->whereNotNull('expense_items.rate')->where('expenses.status', '!=', 'rejected')
                ->get(['expense_items.inventory_item_id', 'expense_items.rate', 'expenses.spent_on'])
                ->map(fn ($l) => [(int) $l->inventory_item_id, (float) $l->rate, substr((string) $l->spent_on, 0, 10)]));

        return $rows->filter(fn (array $r) => $r[1] > 0)->sortBy(fn (array $r) => $r[2])
            ->mapWithKeys(fn (array $r) => [$r[0] => $r[1]])->all();
    }

    /**
     * Diesel, glue, ink and raddi have their own purchase form on their tab: supplier, quantity, rate and bill.
     * The purchase is booked on the material's own stock item (made the first time) and comes off the
     * manager's cash through Cash-out like every purchase.
     */
    public function createMaterial(InventoryCategory $inventoryCategory): View
    {
        $category = $inventoryCategory;
        abort_unless($category->show_as_tab && $category->is_active, 404);

        // The material itself is the first item; more (e.g. Mitti ka tel under Diesel) are typed in under "Other…".
        if (! $category->items()->active()->exists()) {
            $category->items()->create([
                'name' => $category->name, 'name_ur' => $category->name_ur,
                'unit' => $category->defaultUnit(), 'is_active' => true,
            ]);
        }

        return view('purchases.material', [
            'category' => $category,
            'items' => $category->items()->active()->orderBy('id')->get(),
            'parties' => Party::query()->active()->where('kind', '!=', PartyKind::Press)->orderBy('name')->get(),
            'back' => route('inventory.index', ['tab' => 'material-'.$category->id]),
        ]);
    }

    /**
     * One bill on a material tab: each line becomes a purchase of that item, all sharing one receipt number.
     */
    public function storeMaterial(StoreMaterialPurchaseRequest $request, InventoryCategory $inventoryCategory): RedirectResponse
    {
        abort_unless($inventoryCategory->show_as_tab, 404);
        $data = $request->validated();
        $attachment = $this->storeAttachment($request, 'purchases');

        $first = DB::transaction(function () use ($data, $attachment, $request): Purchase {
            $purchases = collect($data['items'])->map(fn (array $line) => Purchase::create([
                'purchased_on' => $data['purchased_on'], 'party_id' => $data['party_id'],
                'inventory_item_id' => $line['inventory_item_id'], 'quantity' => $line['quantity'], 'rate' => $line['rate'],
                'amount' => (int) round((float) $line['quantity'] * (float) $line['rate']),
                'bill_no' => $data['bill_no'] ?? null, 'note' => $data['note'] ?? null,
                'attachment' => $attachment, 'created_by' => $request->user()->id,
            ]));
            $receiptNo = 'MP-'.str_pad((string) $purchases->first()->id, 5, '0', STR_PAD_LEFT);
            Purchase::query()->whereKey($purchases->pluck('id'))->update(['receipt_no' => $receiptNo]);

            return $purchases->first();
        });

        return redirect()->route('materials.receipt', $first)->with('status', __('Purchase saved.'));
    }

    /**
     * The printable receipt for one material bill: every line and the total.
     */
    public function materialReceipt(Purchase $purchase): View
    {
        $purchases = $purchase->receipt_no
            ? Purchase::query()->with(['item.category', 'party'])->where('receipt_no', $purchase->receipt_no)->orderBy('id')->get()
            : collect([$purchase->load(['item.category', 'party'])]);

        return view('purchases.receipt', [
            'receiptNo' => $purchase->receipt_no ?? 'PUR-'.str_pad((string) $purchase->id, 5, '0', STR_PAD_LEFT),
            'purchases' => $purchases,
            'first' => $purchases->first(),
        ]);
    }

    public function store(StorePurchaseRequest $request): RedirectResponse
    {
        $data = $request->safe()->except(['attachment', 'paid_now']);

        $purchase = Purchase::create($data + [
            'amount' => (int) round((float) $data['quantity'] * (float) $data['rate']),
            'attachment' => $this->storeAttachment($request, 'purchases'),
            'created_by' => $request->user()->id,
        ]);

        if ((int) $request->validated('paid_now') > 0) {
            $purchase->pay((int) $request->validated('paid_now'), $purchase->purchased_on, $request->user()->id);
        }

        $category = $purchase->item?->category;
        $tab = $category?->show_as_tab ? $category->tabFor($purchase->item) : 'purchases';

        return redirect()->route('inventory.index', ['tab' => $tab])->with('status', $purchase->isPending()
            ? __('Purchase saved and sent for approval.')
            : __('Purchase saved.'));
    }
}
