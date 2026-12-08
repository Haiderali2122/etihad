<?php

namespace App\Support;

use App\Enums\AttendanceStatus;
use App\Http\Controllers\ApprovalController;
use App\Models\Attendance;
use App\Models\CashFloat;
use App\Models\Employee;
use App\Models\Expense;
use App\Models\InventoryIssue;
use App\Models\InventoryItem;
use App\Models\Loan;
use App\Models\Machine;
use App\Models\MachineRepair;
use App\Models\PaperIssue;
use App\Models\PaperReceipt;
use App\Models\PayrollLine;
use App\Models\PayrollRun;
use App\Models\PressReturn;
use App\Models\Purchase;
use App\Models\SalaryAdvance;
use App\Models\Sale;
use App\Models\SaleReceipt;
use App\Support\StatDetails\ProductionStats;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What each stat card adds up, as rows: the details page behind every card. A card links to
 * route('details.show', ['stat' => key, ...]) and gets the records its figure is made of.
 */
class StatDetails
{
    use ProductionStats;

    public function __construct(private Request $request) {}

    public function find(string $key): ?StatDetail
    {
        // Only the stat… methods are cards; a key never reaches the helpers.
        $method = 'stat'.Str::studly($key);

        return preg_match('/^[a-z-]+$/', $key) && method_exists($this, $method) ? $this->{$method}() : null;
    }

    /**
     * The month asked for (?month=2026-11), else this month.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private function month(): array
    {
        try {
            $start = Carbon::parse(($this->request->query('month') ?: now()->format('Y-m')).'-01')->startOfMonth();
        } catch (\Throwable) {
            $start = now()->startOfMonth();
        }

        return [$start, $start->copy()->endOfMonth()];
    }

    private function money(int|float $amount): string
    {
        return 'Rs '.number_format($amount);
    }

    // Dashboard

    private function statPaperBalance(): StatDetail
    {
        $rows = app(PaperStock::class)->byPaperType()
            ->when($this->request->query('only') === 'low', fn (Collection $rows) => $rows->filter(fn (array $r) => $r['status'] !== 'ok'))
            ->values();

        return new StatDetail(
            title: $this->request->query('only') === 'low' ? __('Paper below reorder level') : __('Paper in godown'),
            ability: 'paper.view',
            rows: $rows,
            columns: [
                [__('Paper'), fn (array $r) => $r['paper_type']->name],
                [__('Unit'), fn (array $r) => __($r['paper_type']->unit)],
                [__('Balance'), fn (array $r) => $r['balance'], 'num'],
                [__('Reorder level'), fn (array $r) => $r['paper_type']->reorder_level, 'num'],
                [__('Status'), fn (array $r) => ['ok' => __('OK'), 'low' => __('Low'), 'critical' => __('Critical')][$r['status']] ?? $r['status']],
            ],
            totals: [__('Rims in godown') => number_format($rows->where('paper_type.unit', 'rims')->sum('balance'))],
            back: route('paper.index'),
        );
    }

    private function statManagerCash(): StatDetail
    {
        $only = $this->request->query('only');
        $given = CashFloat::query()->with('user')->get()->map(fn (CashFloat $f) => [
            'model' => $f, 'on' => $f->given_on, 'kind' => __('Given'), 'who' => $f->user?->name, 'details' => $f->note, 'in' => (int) $f->amount, 'out' => null,
        ]);
        $spent = Expense::query()->notRejected()->with(['user', 'head'])->whereIn('user_id', CashFloat::query()->select('user_id'))->get()->map(fn (Expense $e) => [
            'model' => $e, 'on' => $e->spent_on, 'kind' => __('Spent'), 'who' => $e->user?->name, 'details' => trim($e->head?->localName().' — '.$e->reason, ' —'), 'in' => null, 'out' => (int) $e->amount,
        ]);
        $rows = match ($only) {
            'given' => $given,
            default => $given->concat($spent),
        };

        return new StatDetail(
            title: $only === 'given' ? __('Cash given to the manager') : __('Cash with manager'),
            ability: 'expenses.view',
            rows: $rows->sortByDesc('on')->values(),
            columns: [
                [__('Date'), fn (array $r) => $r['on'], 'date'],
                [__('Entry'), fn (array $r) => $r['kind']],
                [__('Person'), fn (array $r) => $r['who']],
                [__('Details'), fn (array $r) => $r['details']],
                [__('Given'), fn (array $r) => $r['in'], 'money'],
                [__('Spent'), fn (array $r) => $r['out'], 'money'],
            ],
            totals: array_filter([
                __('Given') => $this->money($given->sum('in')),
                __('Spent') => $only === 'given' ? null : $this->money($spent->sum('out')),
                __('With manager') => $only === 'given' ? null : $this->money($given->sum('in') - $spent->sum('out')),
            ]),
            back: route('expenses.index'),
        );
    }

    private function statMachineSpend(): StatDetail
    {
        [$from, $to] = $this->month();
        $repairs = MachineRepair::query()->approved()->with('machine')->whereBetween('repaired_on', [$from, $to])->get()->map(fn (MachineRepair $m) => [
            'model' => $m, 'on' => $m->repaired_on, 'machine' => $m->machine?->code, 'kind' => __('Repair'), 'details' => $m->description, 'amount' => (int) $m->amount_paid,
        ]);
        $expenses = Expense::query()->approved()->with(['machine', 'head'])->whereNotNull('machine_id')->whereBetween('spent_on', [$from, $to])->get()->map(fn (Expense $e) => [
            'model' => $e, 'on' => $e->spent_on, 'machine' => $e->machine?->code, 'kind' => __('Cash expense'), 'details' => trim($e->head?->localName().' — '.$e->reason, ' —'), 'amount' => (int) $e->amount,
        ]);
        $rows = $repairs->concat($expenses)->sortByDesc('on')->values();

        return new StatDetail(
            title: __('Machine spend, :month', ['month' => $from->translatedFormat('F Y')]),
            ability: 'machines.view',
            rows: $rows,
            columns: [
                [__('Date'), fn (array $r) => $r['on'], 'date'],
                [__('Machine'), fn (array $r) => $r['machine']],
                [__('Entry'), fn (array $r) => $r['kind']],
                [__('Details'), fn (array $r) => $r['details']],
                [__('Amount'), fn (array $r) => $r['amount'], 'money'],
            ],
            totals: [__('Total') => $this->money($rows->sum('amount'))],
            back: route('machines.index'),
        );
    }

    private function statPendingApprovals(): StatDetail
    {
        return new StatDetail(
            title: __('Waiting for approval'),
            ability: 'approve',
            rows: app(ApprovalController::class)->pendingItems(),
            columns: [
                [__('Entered'), fn (array $r) => $r['model']->created_at, 'date'],
                [__('Kind'), fn (array $r) => $r['model']->approvalKind()],
                [__('Entry'), fn (array $r) => $r['model']->approvalTitle()],
                [__('By'), fn (array $r) => $r['model']->creator?->name],
            ],
            back: route('approvals.index'),
        );
    }

    private function statRaddiReceived(): StatDetail
    {
        [$from, $to] = $this->month();
        $rows = SaleReceipt::query()->with('sale')->whereBetween('received_on', [$from->toDateString(), $to->toDateString()])->orderByDesc('received_on')->get();

        return new StatDetail(
            title: __('Raddi received, :month', ['month' => $from->translatedFormat('F Y')]),
            ability: 'purchases.view',
            rows: $rows,
            columns: [
                [__('Received on'), fn (SaleReceipt $r) => $r->received_on, 'date'],
                [__('Sold on'), fn (SaleReceipt $r) => $r->sale?->sold_on, 'date'],
                [__('Note'), fn (SaleReceipt $r) => $r->note],
                [__('Amount'), fn (SaleReceipt $r) => $r->amount, 'money'],
            ],
            totals: [__('Received') => $this->money($rows->sum('amount'))],
            back: route('inventory.index'),
        );
    }

    private function statRaddiToReceive(): StatDetail
    {
        $rows = Sale::query()->whereColumn('received_amount', '<', 'total')->orderByDesc('sold_on')->get();

        return $this->sales(__('Raddi still to be received'), $rows, [__('Still to be received') => $this->money($rows->sum(fn (Sale $s) => $s->total - $s->received_amount))]);
    }

    private function statRaddiSold(): StatDetail
    {
        [$from, $to] = $this->month();
        $rows = Sale::query()->whereBetween('sold_on', [$from->toDateString(), $to->toDateString()])->orderByDesc('sold_on')->get();

        return $this->sales(__('Raddi sold, :month', ['month' => $from->translatedFormat('F Y')]), $rows, [__('Sold') => $this->money($rows->sum('total'))]);
    }

    /**
     * @param  Collection<int, Sale>  $rows
     * @param  array<string, string>  $totals
     */
    private function sales(string $title, Collection $rows, array $totals): StatDetail
    {
        return new StatDetail(
            title: $title,
            ability: 'purchases.view',
            rows: $rows,
            columns: [
                [__('Sold on'), fn (Sale $s) => $s->sold_on, 'date'],
                [__('Total'), fn (Sale $s) => $s->total, 'money'],
                [__('Received'), fn (Sale $s) => $s->received_amount, 'money'],
                [__('Left'), fn (Sale $s) => $s->total - $s->received_amount, 'money'],
            ],
            totals: $totals,
            back: route('inventory.index'),
        );
    }

    // Paper

    private function statPaperStock(): StatDetail
    {
        $rows = app(PaperStock::class)->balances($this->request->integer('paper_type_id') ?: null, $this->request->integer('party_id') ?: null);

        return new StatDetail(
            title: __('Paper balance by party'),
            ability: 'paper.view',
            rows: $rows,
            columns: [
                [__('Party'), fn (array $r) => $r['party']->name],
                [__('Paper'), fn (array $r) => $r['paper_type']->name],
                [__('Received'), fn (array $r) => $r['received'], 'num'],
                [__('Issued'), fn (array $r) => $r['issued'], 'num'],
                [__('Balance'), fn (array $r) => $r['balance'], 'num'],
            ],
            totals: [__('Rims in godown') => number_format($rows->where('paper_type.unit', 'rims')->sum('balance'))],
            back: route('paper.index'),
        );
    }

    private function statPaperReceivedWeek(): StatDetail
    {
        $rows = PaperReceipt::query()->notRejected()->with(['party', 'paperType'])->where('received_at', '>=', now()->startOfWeek())->latest('received_at')->get();

        return new StatDetail(
            title: __('Paper received this week'),
            ability: 'paper.view',
            rows: $rows,
            columns: [
                [__('Date'), fn (PaperReceipt $r) => $r->received_at, 'date'],
                [__('Slip'), fn (PaperReceipt $r) => $r->slip_no],
                [__('Party'), fn (PaperReceipt $r) => $r->party?->name],
                [__('Paper'), fn (PaperReceipt $r) => $r->paperType?->name],
                [__('Truck'), fn (PaperReceipt $r) => $r->truck_no],
                [__('Received by'), fn (PaperReceipt $r) => $r->received_by],
                [__('Quantity'), fn (PaperReceipt $r) => $r->quantity, 'num'],
            ],
            totals: [__('Received') => number_format($rows->sum('quantity'))],
            back: route('paper.index'),
        );
    }

    private function statPaperIssuedWeek(): StatDetail
    {
        $rows = PaperIssue::query()->notRejected()->with(['party', 'paperType', 'employee', 'machine'])->where('issued_on', '>=', now()->startOfWeek())->latest('issued_on')->latest('id')->get();

        return new StatDetail(
            title: __('Paper issued this week'),
            ability: 'paper.view',
            rows: $rows,
            columns: [
                [__('Date'), fn (PaperIssue $i) => $i->issued_on, 'date'],
                [__('Kind'), fn (PaperIssue $i) => $i->kind?->label()],
                [__('Party'), fn (PaperIssue $i) => $i->party?->name],
                [__('Paper'), fn (PaperIssue $i) => $i->paperType?->name],
                [__('To'), fn (PaperIssue $i) => $i->issued_to ?: ($i->employee?->name ?? $i->machine?->code)],
                [__('Issued'), fn (PaperIssue $i) => $i->quantity, 'num'],
                [__('Returned'), fn (PaperIssue $i) => $i->returned_quantity, 'num'],
                [__('Used'), fn (PaperIssue $i) => $i->used(), 'num'],
            ],
            totals: [__('Issued') => number_format($rows->sum(fn (PaperIssue $i) => $i->used()))],
            back: route('paper.index'),
        );
    }

    /**
     * An outside press (?press=): the paper sent to it, the printed rims it sent back with their waste, or both.
     */
    private function statPress(): StatDetail
    {
        $press = trim((string) $this->request->query('press'));
        $show = $this->request->query('show');
        $issues = PressReturn::issuesTo($press)->with(['party', 'paperType'])->get();
        abort_if($press === '' || $issues->isEmpty(), 404);
        $returns = PressReturn::query()->forPress($press)->get();

        $given = $issues->map(fn (PaperIssue $i) => ['model' => $i, 'on' => $i->issued_on, 'kind' => __('Given'), 'details' => trim($i->party?->name.' — '.$i->paperType?->name, ' —'), 'given' => $i->quantity, 'returned' => null, 'waste' => null]);
        $back = $returns->when($show === 'waste', fn ($r) => $r->filter(fn (PressReturn $p) => (float) $p->waste_rims > 0))
            ->map(fn (PressReturn $r) => ['model' => $r, 'on' => $r->returned_on, 'kind' => __('Returned'), 'details' => trim($r->book_name.($r->form_numbers ? ' — '.__('Forms :n', ['n' => $r->form_numbers]) : '').($r->colour ? ' — '.$r->colour->label() : ''), ' —'), 'given' => null, 'returned' => (float) $r->rims, 'waste' => (float) $r->waste_rims]);
        $rows = match ($show) {
            'given' => $given,
            'returned', 'waste' => $back,
            default => $given->concat($back),
        };
        $totalGiven = (int) $issues->sum('quantity');
        $returned = (float) $returns->sum(fn (PressReturn $r) => (float) $r->rims);
        $waste = (float) $returns->sum(fn (PressReturn $r) => (float) $r->waste_rims);

        return new StatDetail(
            title: match ($show) {
                'given' => __('Rims given to :press', ['press' => $issues->first()->issued_to]),
                'returned' => __('Rims returned by :press', ['press' => $issues->first()->issued_to]),
                'waste' => __('Waste on returns from :press', ['press' => $issues->first()->issued_to]),
                default => __('Rims with :press', ['press' => $issues->first()->issued_to]),
            },
            ability: 'paper.view',
            rows: $rows->sortByDesc('on')->values(),
            columns: [
                [__('Date'), fn (array $r) => $r['on'], 'date'],
                [__('Entry'), fn (array $r) => $r['kind']],
                [__('Details'), fn (array $r) => $r['details']],
                [__('Given'), fn (array $r) => $r['given'], 'qty'],
                [__('Returned'), fn (array $r) => $r['returned'], 'qty'],
                [__('Waste'), fn (array $r) => $r['waste'], 'qty'],
            ],
            totals: [
                __('Total rims given') => number_format($totalGiven),
                __('Rims returned') => InventoryItem::qty($returned),
                __('Waste') => InventoryItem::qty($waste),
                __('Remaining rims') => InventoryItem::qty($totalGiven - $returned - $waste),
            ],
            back: route('paper-presses.show', ['press' => $press]),
        );
    }

    // Inventory

    /**
     * Narrows inventory rows to the category picked on the Inventory page (?category=).
     *
     * @param  Builder<Model>  $query
     * @return Builder<Model>
     */
    private function inCategory(Builder $query): Builder
    {
        $categoryId = $this->request->integer('category') ?: null;

        return $query->when($categoryId, fn ($q) => $q->whereHas('item', fn ($q) => $q->where('inventory_category_id', $categoryId)));
    }

    private function statInventoryItems(): StatDetail
    {
        $categoryId = $this->request->integer('category') ?: null;
        $rows = InventoryItem::query()->withStock()->with('category')->where('is_active', true)
            ->whereHas('category', fn ($q) => $q->where('tracks_stock', true))
            ->when($categoryId, fn ($q) => $q->where('inventory_category_id', $categoryId))
            ->orderBy('name')->get()
            ->when($this->request->query('only') === 'low', fn (Collection $items) => $items->filter(fn (InventoryItem $i) => in_array($i->level(), ['low', 'out'], true)))
            ->values();

        return new StatDetail(
            title: $this->request->query('only') === 'low' ? __('Items running low') : __('Items in stock'),
            ability: 'purchases.view',
            rows: $rows,
            columns: [
                [__('Item'), fn (InventoryItem $i) => $i->localName()],
                [__('Category'), fn (InventoryItem $i) => $i->category?->localName()],
                [__('Balance'), fn (InventoryItem $i) => $i->balance(), 'qty'],
                [__('Unit'), fn (InventoryItem $i) => $i->unit],
                [__('Reorder level'), fn (InventoryItem $i) => (float) $i->reorder_level ?: null, 'qty'],
                [__('Status'), fn (InventoryItem $i) => ['ok' => __('OK'), 'low' => __('Low'), 'out' => __('Out of stock'), 'none' => '—'][$i->level()] ?? $i->level()],
            ],
            totals: [__('Items') => number_format($rows->count())],
            back: route('inventory.index'),
        );
    }

    private function statInventoryPurchases(): StatDetail
    {
        $pending = $this->request->query('only') === 'pending';
        $query = $this->inCategory(Purchase::query()->with(['party', 'item.category']))
            ->when($pending, fn ($q) => $q->pending(), fn ($q) => $q->notRejected()->where('purchased_on', '>=', now()->startOfMonth()))
            ->latest('purchased_on')->latest('id');
        $total = (int) (clone $query)->sum('amount');

        return new StatDetail(
            title: $pending ? __('Purchases waiting for approval') : __('Purchased this month'),
            ability: 'purchases.view',
            rows: $query,
            columns: [
                [__('Date'), fn (Purchase $p) => $p->purchased_on, 'date'],
                [__('Bill'), fn (Purchase $p) => $p->bill_no],
                [__('Item'), fn (Purchase $p) => $p->item?->localName()],
                [__('Quantity'), fn (Purchase $p) => InventoryItem::qty($p->quantity).' '.$p->item?->unit],
                [__('Party'), fn (Purchase $p) => $p->party?->name],
                [__('Amount'), fn (Purchase $p) => $p->amount, 'money'],
                [__('Paid'), fn (Purchase $p) => $p->paid_amount, 'money'],
                [__('Status'), fn (Purchase $p) => $p->status->label()],
            ],
            totals: [__('Total') => $this->money($total)],
            back: route('inventory.index'),
        );
    }

    private function statInventoryMovedOut(): StatDetail
    {
        $query = $this->inCategory(InventoryIssue::query()->with(['item', 'machine']))
            ->where('issued_on', '>=', now()->startOfMonth())->latest('issued_on')->latest('id');

        return new StatDetail(
            title: __('Moved out this month'),
            ability: 'purchases.view',
            rows: $query,
            columns: [
                [__('Date'), fn (InventoryIssue $i) => $i->issued_on, 'date'],
                [__('Item'), fn (InventoryIssue $i) => $i->item?->localName()],
                [__('Quantity'), fn (InventoryIssue $i) => InventoryItem::qty($i->quantity).' '.$i->item?->unit],
                [__('To'), fn (InventoryIssue $i) => $i->issued_to],
                [__('Machine'), fn (InventoryIssue $i) => $i->machine?->code],
                [__('Reference'), fn (InventoryIssue $i) => $i->reference],
                [__('Status'), fn (InventoryIssue $i) => $i->status->label()],
            ],
            totals: [__('Entries') => number_format((clone $query)->count())],
            back: route('inventory.index'),
        );
    }

    private function statItemLedger(): StatDetail
    {
        $item = InventoryItem::query()->find($this->request->integer('item'));
        abort_if($item === null, 404);
        $show = $this->request->query('show');
        $rows = $item->ledger()->when(in_array($show, ['in', 'out'], true), fn (Collection $rows) => $rows->where('kind', $show))->values();
        $counted = $rows->where('counts', true);

        return new StatDetail(
            title: match ($show) {
                'in' => __(':item bought', ['item' => $item->localName()]),
                'out' => __(':item moved out', ['item' => $item->localName()]),
                default => __(':item, every entry', ['item' => $item->localName()]),
            },
            ability: 'purchases.view',
            rows: $rows,
            columns: [
                [__('Date'), fn (array $r) => $r['date'], 'date'],
                [__('Entry'), fn (array $r) => $r['kind'] === 'in' ? __('In') : __('Out')],
                [__('From / to'), fn (array $r) => $r['who']],
                [__('Reference'), fn (array $r) => $r['ref']],
                [__('Quantity'), fn (array $r) => $r['qty'], 'qty'],
                [__('Balance'), fn (array $r) => $show ? null : $r['balance'], 'qty'],
                [__('Status'), fn (array $r) => $r['status']?->label()],
            ],
            subtitle: $item->unit,
            totals: array_filter([
                __('Bought') => $show === 'out' ? null : InventoryItem::qty($counted->where('kind', 'in')->sum('qty')).' '.$item->unit,
                __('Moved out') => $show === 'in' ? null : InventoryItem::qty($counted->where('kind', 'out')->sum('qty')).' '.$item->unit,
                __('Balance') => $show ? null : InventoryItem::qty($item->balance()).' '.$item->unit,
            ]),
            back: route('inventory-items.show', $item),
        );
    }

    // Cash

    private function statExpensesSpent(): StatDetail
    {
        $today = $this->request->query('only') === 'today';
        $query = Expense::query()->notRejected()->with(['user', 'head', 'machine'])
            ->when($today, fn ($q) => $q->whereDate('spent_on', today()))
            ->latest('spent_on')->latest('id');
        $total = (int) (clone $query)->sum('amount');
        $fromCash = (int) (clone $query)->whereIn('user_id', CashFloat::query()->select('user_id'))->sum('amount');

        return new StatDetail(
            title: $today ? __('Spent today') : __('Total spent'),
            ability: 'expenses.view',
            rows: $query,
            columns: [
                [__('Date'), fn (Expense $e) => $e->spent_on, 'date'],
                [__('By'), fn (Expense $e) => $e->user?->name],
                [__('Head'), fn (Expense $e) => $e->head?->localName()],
                [__('Details'), fn (Expense $e) => trim($e->reason.($e->paid_to && $e->paid_to !== '—' ? ' — '.$e->paid_to : ''), ' —')],
                [__('Machine'), fn (Expense $e) => $e->machine?->code],
                [__('Amount'), fn (Expense $e) => $e->amount, 'money'],
                [__('Status'), fn (Expense $e) => $e->status->label()],
            ],
            totals: [
                __('Total') => $this->money($total),
                __("From manager's cash") => $this->money($fromCash),
                __('Paid by owner') => $this->money($total - $fromCash),
            ],
            back: route('expenses.index'),
        );
    }

    // Machines

    private function statMachine(): StatDetail
    {
        $machine = Machine::query()->find($this->request->integer('machine'));
        abort_if($machine === null, 404);
        $show = $this->request->query('show');

        if ($show === 'expenses') {
            $rows = $machine->expenses()->with('head')->approved()->latest('spent_on')->get();

            return new StatDetail(
                title: __('Cash expenses on :machine', ['machine' => $machine->code]),
                ability: 'machines.view',
                rows: $rows,
                columns: [
                    [__('Date'), fn (Expense $e) => $e->spent_on, 'date'],
                    [__('Head'), fn (Expense $e) => $e->head?->localName()],
                    [__('Details'), fn (Expense $e) => $e->reason],
                    [__('Amount'), fn (Expense $e) => $e->amount, 'money'],
                ],
                totals: [__('Total') => $this->money($rows->sum('amount'))],
                back: route('machines.show', $machine),
            );
        }

        $rows = $machine->repairs()->approved()->with(['part', 'vendor'])->latest('repaired_on')->latest('id')->get()
            ->when($show === 'discounts', fn (Collection $rows) => $rows->filter(fn (MachineRepair $r) => (int) $r->discount > 0))->values();

        return new StatDetail(
            title: $show === 'discounts' ? __('Discounts won on :machine', ['machine' => $machine->code]) : __('Repairs paid on :machine', ['machine' => $machine->code]),
            ability: 'machines.view',
            rows: $rows,
            columns: [
                [__('Date'), fn (MachineRepair $r) => $r->repaired_on, 'date'],
                [__('Part'), fn (MachineRepair $r) => $r->part?->name],
                [__('Details'), fn (MachineRepair $r) => $r->description],
                [__('Vendor'), fn (MachineRepair $r) => $r->vendor?->name],
                [__('Bill'), fn (MachineRepair $r) => $r->bill_amount, 'money'],
                [__('Discount'), fn (MachineRepair $r) => $r->discount, 'money'],
                [__('Paid'), fn (MachineRepair $r) => $r->amount_paid, 'money'],
            ],
            totals: $show === 'discounts' ? [__('Discounts won') => $this->money($rows->sum('discount'))] : [__('Repairs paid') => $this->money($rows->sum('amount_paid'))],
            back: route('machines.show', $machine),
        );
    }

    // Staff

    private function statStaff(): StatDetail
    {
        $present = $this->request->query('only') === 'present';
        $query = Employee::query()->active()->byNumber()
            ->when($present, fn ($q) => $q->whereHas('attendances', fn ($q) => $q->whereDate('date', today())->where('status', AttendanceStatus::Present)));

        return new StatDetail(
            title: $present ? __('Present today') : __('Active staff'),
            ability: 'staff.view',
            rows: $query,
            columns: [
                [__('No.'), fn (Employee $e) => $e->code],
                [__('Name'), fn (Employee $e) => $e->localName()],
                [__('Designation'), fn (Employee $e) => $e->designation],
                [__('Shift'), fn (Employee $e) => $e->shift ? __(ucfirst((string) $e->shift)) : null],
                [__('Monthly salary'), fn (Employee $e) => $e->monthly_salary, 'money'],
            ],
            totals: [
                __('Staff') => number_format((clone $query)->count()),
                __('Monthly salaries') => $this->money((int) (clone $query)->sum('monthly_salary')),
            ],
            back: route('employees.index'),
        );
    }

    private function statEmployee(): StatDetail
    {
        $employee = Employee::query()->find($this->request->integer('employee'));
        abort_if($employee === null, 404);
        $show = $this->request->query('show');

        if ($show === 'advances') {
            $rows = $employee->advances()->approved()->whereNull('payroll_run_id')->latest('given_on')->get();

            return new StatDetail(
                title: __('Open advances of :name', ['name' => $employee->localName()]),
                ability: 'staff.view',
                rows: $rows,
                columns: [
                    [__('Date'), fn (SalaryAdvance $a) => $a->given_on, 'date'],
                    [__('Kind'), fn (SalaryAdvance $a) => $a->kind->label()],
                    [__('Note'), fn (SalaryAdvance $a) => $a->note],
                    [__('Amount'), fn (SalaryAdvance $a) => $a->amount, 'money'],
                ],
                totals: [__('Open advances') => $this->money($rows->sum('amount'))],
                back: route('employees.show', $employee),
            );
        }

        if ($show === 'loans') {
            return $this->loans(__('Loans of :name', ['name' => $employee->localName()]), $employee->loans()->getQuery(), route('employees.show', $employee));
        }

        [$from, $to] = $this->month();
        $rows = $employee->attendances()->whereBetween('date', [$from->toDateString(), $to->toDateString()])->orderBy('date')->get();

        return new StatDetail(
            title: __('Attendance of :name, :month', ['name' => $employee->localName(), 'month' => $from->translatedFormat('F Y')]),
            ability: 'staff.view',
            rows: $rows,
            columns: [
                [__('Date'), fn (Attendance $a) => $a->date, 'date'],
                [__('Status'), fn (Attendance $a) => $a->status->label()],
                [__('Overtime'), fn (Attendance $a) => $a->overtime_minutes ? Attendance::hm((int) $a->overtime_minutes) : null],
                [__('Note'), fn (Attendance $a) => $a->note],
            ],
            totals: [
                __('Present') => number_format($rows->where('status', AttendanceStatus::Present)->count()),
                __('Absent') => number_format($rows->where('status', AttendanceStatus::Absent)->count()),
                __('Leave') => number_format($rows->where('status', AttendanceStatus::Leave)->count()),
            ],
            back: route('employees.show', $employee),
        );
    }

    private function statAdvances(): StatDetail
    {
        $month = $this->request->query('only') === 'month';
        $query = SalaryAdvance::query()->approved()->with('employee')
            ->when($month, fn ($q) => $q->where('given_on', '>=', now()->startOfMonth()), fn ($q) => $q->whereNull('payroll_run_id'))
            ->latest('given_on')->latest('id');

        return new StatDetail(
            title: $month ? __('Advances given this month') : __('Open advances'),
            ability: 'staff.view',
            rows: $query,
            columns: [
                [__('Date'), fn (SalaryAdvance $a) => $a->given_on, 'date'],
                [__('Employee'), fn (SalaryAdvance $a) => $a->employee?->localName()],
                [__('Kind'), fn (SalaryAdvance $a) => $a->kind->label()],
                [__('Note'), fn (SalaryAdvance $a) => $a->note],
                [__('Amount'), fn (SalaryAdvance $a) => $a->amount, 'money'],
            ],
            totals: [
                __('Total') => $this->money((int) (clone $query)->sum('amount')),
                __('Staff') => number_format((clone $query)->distinct()->count('employee_id')),
            ],
            back: route('salary-advances.index'),
        );
    }

    private function statLoans(): StatDetail
    {
        return $this->loans(__('Open loans'), Loan::query(), route('loans.index'));
    }

    /**
     * Approved loans that still have something owed on them.
     *
     * @param  Builder<Loan>  $query
     */
    private function loans(string $title, Builder $query, string $back): StatDetail
    {
        $rows = $query->approved()->with('employee')->withSum('repayments', 'amount')->latest('issued_on')->get()
            ->reject(fn (Loan $l) => $l->isCleared())->values();

        return new StatDetail(
            title: $title,
            ability: 'staff.view',
            rows: $rows,
            columns: [
                [__('Given on'), fn (Loan $l) => $l->issued_on, 'date'],
                [__('Employee'), fn (Loan $l) => $l->employee?->localName()],
                [__('Loan'), fn (Loan $l) => $l->amount, 'money'],
                [__('Repaid'), fn (Loan $l) => $l->repaid(), 'money'],
                [__('Still owed'), fn (Loan $l) => $l->balance(), 'money'],
                [__('Each month'), fn (Loan $l) => min($l->monthly_instalment, $l->balance()), 'money'],
            ],
            totals: [
                __('Owed on loans') => $this->money($rows->sum(fn (Loan $l) => $l->balance())),
                __('Instalments due each month') => $this->money($rows->sum(fn (Loan $l) => min($l->monthly_instalment, $l->balance()))),
                __('Open loans') => number_format($rows->count()),
            ],
            back: $back,
        );
    }

    private function statPayroll(): StatDetail
    {
        $run = PayrollRun::query()->find($this->request->integer('run'));
        abort_if($run === null, 404);
        $show = in_array($this->request->query('show'), ['salary', 'overtime', 'deductions', 'net'], true) ? $this->request->query('show') : 'net';
        $lines = $run->lines()->with('employee')->get()->sortBy(fn (PayrollLine $l) => $l->employee?->code)->values();
        $amount = match ($show) {
            'salary' => fn (PayrollLine $l) => (int) $l->monthly_salary,
            'overtime' => fn (PayrollLine $l) => (int) $l->overtime_amount,
            'deductions' => fn (PayrollLine $l) => (int) $l->advances_deducted + (int) $l->loan_deducted,
            default => fn (PayrollLine $l) => (int) $l->net_pay,
        };
        $rows = $lines->filter(fn (PayrollLine $l) => $show === 'net' || $show === 'salary' || $amount($l) > 0)->values();

        return new StatDetail(
            title: match ($show) {
                'salary' => __('Salaries, :month', ['month' => $run->label()]),
                'overtime' => __('Overtime, :month', ['month' => $run->label()]),
                'deductions' => __('Advance salaries and loans, :month', ['month' => $run->label()]),
                default => __('Net to pay, :month', ['month' => $run->label()]),
            },
            ability: 'staff.view',
            rows: $rows,
            columns: array_values(array_filter([
                [__('No.'), fn (PayrollLine $l) => $l->employee?->code],
                [__('Name'), fn (PayrollLine $l) => $l->employee?->localName()],
                $show === 'overtime' ? [__('Hours'), fn (PayrollLine $l) => $l->overtime_hours, 'num'] : null,
                $show === 'deductions' ? [__('Advances'), fn (PayrollLine $l) => (int) $l->advances_deducted, 'money'] : null,
                $show === 'deductions' ? [__('Loan'), fn (PayrollLine $l) => (int) $l->loan_deducted, 'money'] : null,
                [__('Amount'), $amount, 'money'],
            ])),
            totals: [__('Total') => $this->money($rows->sum($amount))],
            back: route('payroll.show', $run),
        );
    }
}
