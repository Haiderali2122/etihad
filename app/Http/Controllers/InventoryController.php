<?php

namespace App\Http\Controllers;

use App\Models\BillPayment;
use App\Models\Expense;
use App\Models\InventoryCategory;
use App\Models\InventoryIssue;
use App\Models\InventoryItem;
use App\Models\MaterialBill;
use App\Models\Purchase;
use App\Models\Sale;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class InventoryController extends Controller
{
    /**
     * Inventory in tabs: everything still unpaid, stock on hand, purchases (stock in), items moved out, and a tab
     * for each material.
     */
    public function index(Request $request): View
    {
        // Diesel, Glue, Ink and Raddi each have a tab for the category ("material-<category id>"); in any other category
        // each item has a tab of its own ("item-<item id>"), showing only that item.
        $materialTabs = InventoryCategory::query()->active()->where('show_as_tab', true)->inSidebar()->orderBy('name')->get();
        $itemTabs = InventoryItem::query()->active()->with('category')
            ->whereHas('category', fn ($q) => $q->active()->where('show_as_tab', true)->notInSidebar())->orderBy('name')->get();
        $tabItem = preg_match('/^item-(\d+)$/', (string) $request->query('tab'), $m) ? $itemTabs->firstWhere('id', (int) $m[1]) : null;
        $material = $tabItem?->category ?? (preg_match('/^material-(\d+)$/', (string) $request->query('tab'), $m)
            ? InventoryCategory::query()->active()->where('show_as_tab', true)->find((int) $m[1]) : null);
        $tab = match (true) {
            $tabItem !== null => 'item-'.$tabItem->id,
            $material !== null => 'material-'.$material->id,
            default => in_array($request->query('tab'), ['unpaid', 'stock', 'purchases', 'issues'], true) ? $request->query('tab') : 'stock',
        };
        // On an item's tab, only that item's records.
        $onlyItem = fn ($q) => $q->when($tabItem, fn ($q) => $q->where('inventory_item_id', $tabItem->id));
        $billsWithItem = fn ($q) => $q->when($tabItem, fn ($q) => $q->whereHas('items', fn ($q) => $q->where('inventory_item_id', $tabItem->id)));
        $categoryId = $request->integer('category') ?: null;
        $inCategory = fn ($q) => $q->when($categoryId, fn ($q) => $q->whereHas('item', fn ($q) => $q->where('inventory_category_id', $categoryId)));

        $items = InventoryItem::query()->withStock()->with('category')
            ->whereHas('category', fn ($q) => $q->where('tracks_stock', true))
            ->when($categoryId, fn ($q) => $q->where('inventory_category_id', $categoryId))
            ->orderByDesc('is_active')->orderBy('name')
            ->get();

        $monthStart = now()->startOfMonth();
        // Bought and not fully paid yet: purchases and material bills, oldest first.
        $unpaidPurchases = Purchase::query()->notRejected()->whereColumn('paid_amount', '<', 'amount')->with(['party', 'item.category', 'payments'])
            ->orderBy('purchased_on')->orderBy('id')->get();
        $unpaidBills = MaterialBill::query()->whereColumn('paid_amount', '<', 'total')->with(['category', 'items', 'payments'])
            ->orderBy('bill_on')->orderBy('id')->get();

        return view('inventory.index', [
            'tab' => $tab,
            'unpaidPurchases' => $unpaidPurchases,
            'unpaidBills' => $unpaidBills,
            'unpaidTotal' => (int) $unpaidPurchases->sum(fn (Purchase $p) => $p->amount - $p->paid_amount) + (int) $unpaidBills->sum(fn (MaterialBill $b) => $b->total - $b->paid_amount),
            // Purchases of this tab's material made with Add purchase.
            'materialPurchases' => $material ? Purchase::query()->with(['party', 'item', 'payments'])->whereHas('item', fn ($q) => $q->where('inventory_category_id', $material->id))->tap($onlyItem)
                ->latest('purchased_on')->latest('id')->limit(100)->get() : collect(),
            'items' => $items,
            'lowItems' => $items->where('is_active', true)->filter(fn (InventoryItem $i) => in_array($i->level(), ['low', 'out'], true))->values(),
            'purchasesUnpaid' => (int) Purchase::query()->notRejected()->tap($inCategory)->sum(DB::raw('amount - paid_amount')),
            'purchases' => Purchase::query()->with(['party', 'item.category', 'payments'])->tap($inCategory)
                ->latest('purchased_on')->latest('id')->paginate(25, ['*'], 'page')->withQueryString(),
            'issues' => InventoryIssue::query()->with(['item.category', 'machine'])->tap($inCategory)
                ->latest('issued_on')->latest('id')->paginate(25, ['*'], 'page')->withQueryString(),
            'monthTotal' => (int) Purchase::query()->notRejected()->tap($inCategory)->where('purchased_on', '>=', $monthStart)->sum('amount'),
            'pendingTotal' => (int) Purchase::query()->pending()->tap($inCategory)->sum('amount'),
            'pendingCount' => Purchase::query()->pending()->tap($inCategory)->count(),
            'issuedThisMonth' => InventoryIssue::query()->tap($inCategory)->where('issued_on', '>=', $monthStart)->count(),
            'purchaseCount' => Purchase::query()->tap($inCategory)->count(),
            'issueCount' => InventoryIssue::query()->tap($inCategory)->count(),
            'categories' => InventoryCategory::query()->orderBy('name')->get(),
            'materialTabs' => $materialTabs,
            'itemTabs' => $itemTabs,
            'material' => $material,
            'tabItem' => $tabItem,
            'materialItems' => $material ? InventoryItem::query()->withStock()->where('inventory_category_id', $material->id)->when($tabItem, fn ($q) => $q->whereKey($tabItem->id))->orderBy('name')->get() : collect(),
            // Entries made before bills (already paid) and payments on purchases; payments on this tab's bills show with their bill.
            'materialPayments' => $material ? Expense::query()->with(['head', 'user', 'source'])->where('inventory_category_id', $material->id)
                ->when($tabItem, fn ($q) => $q->whereHas('items', fn ($q) => $q->where('inventory_item_id', $tabItem->id)))
                ->where(fn ($q) => $q->whereNull('source_type')->orWhere('source_type', '!=', (new BillPayment)->getMorphClass())
                    ->orWhereIn('source_id', BillPayment::query()->select('id')->whereNotIn('payable_type', [(new MaterialBill)->getMorphClass(), (new Purchase)->getMorphClass()])))
                ->latest('spent_on')->latest('id')->limit(50)->get() : collect(),
            // Diesel, Glue and Ink bills, paid later in parts.
            'bills' => $material?->usesQuantity() ? MaterialBill::query()->with(['items', 'payments', 'creator'])->where('inventory_category_id', $material->id)->tap($billsWithItem)->latest('bill_on')->latest('id')->limit(100)->get() : collect(),
            'billsUnpaid' => $material?->usesQuantity() ? (int) MaterialBill::query()->where('inventory_category_id', $material->id)->tap($billsWithItem)->sum(DB::raw('total - paid_amount')) : 0,
            'paidThisMonth' => $material ? (int) Expense::query()->notRejected()->where('inventory_category_id', $material->id)->where('spent_on', '>=', $monthStart->toDateString())->sum('amount') : 0,
            'materialIssues' => $material ? InventoryIssue::query()->with(['item', 'machine'])->whereHas('item', fn ($q) => $q->where('inventory_category_id', $material->id))->tap($onlyItem)->latest('issued_on')->latest('id')->limit(20)->get() : collect(),
            'categoryId' => $categoryId,
            // Raddi is sold: its tab lists sales and totals them for last month and this month.
            'sales' => $material?->isSale() ? Sale::query()->with(['items', 'creator', 'receipts'])->where('inventory_category_id', $material->id)->latest('sold_on')->latest('id')->limit(100)->get() : collect(),
            'toReceive' => $material?->isSale() ? (int) Sale::query()->where('inventory_category_id', $material->id)->sum(DB::raw('total - received_amount')) : 0,
            'soldLastMonth' => $material?->isSale() ? (int) Sale::query()->where('inventory_category_id', $material->id)->whereBetween('sold_on', [now()->subMonthNoOverflow()->startOfMonth()->toDateString(), now()->subMonthNoOverflow()->endOfMonth()->toDateString()])->sum('total') : 0,
            'soldThisMonth' => $material?->isSale() ? (int) Sale::query()->where('inventory_category_id', $material->id)->where('sold_on', '>=', $monthStart->toDateString())->sum('total') : 0,
        ]);
    }
}
