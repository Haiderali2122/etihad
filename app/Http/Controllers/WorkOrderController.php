<?php

namespace App\Http\Controllers;

use App\Enums\ApprovalStatus;
use App\Enums\PaperIssueKind;
use App\Enums\PartyKind;
use App\Enums\PrintMode;
use App\Enums\RimMove;
use App\Enums\WorkOrderStage;
use App\Http\Requests\StoreWorkOrderRequest;
use App\Models\Book;
use App\Models\BookFormat;
use App\Models\Godown;
use App\Models\InventoryItem;
use App\Models\Machine;
use App\Models\OutsidePrintReceipt;
use App\Models\PaperIssue;
use App\Models\PaperLoan;
use App\Models\PaperReceipt;
use App\Models\PaperType;
use App\Models\Party;
use App\Models\RimLoading;
use App\Models\Setting;
use App\Models\WorkOrder;
use App\Support\PaperStock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class WorkOrderController extends Controller
{
    /**
     * Orders on a board, one column per stage. Dispatched orders show for the last 30 days.
     */
    public function index(Request $request): View
    {
        $orders = WorkOrder::query()->with(['bookFormat.book', 'machine', 'press', 'buyer'])
            ->where('status', '!=', ApprovalStatus::Rejected)
            ->where(fn ($q) => $q->where('stage', '!=', WorkOrderStage::Dispatched)->orWhere('updated_at', '>=', now()->subDays(30)))
            ->orderBy('due_on')->orderBy('id')
            ->get();

        return view('work-orders.index', [
            'columns' => collect(WorkOrderStage::cases())->mapWithKeys(fn (WorkOrderStage $s) => [$s->value => $orders->where('stage', $s)->values()]),
            'rejected' => WorkOrder::query()->where('status', ApprovalStatus::Rejected)->latest()->take(5)->get(),
            'inProduction' => $orders->whereIn('stage', [WorkOrderStage::Printing, WorkOrderStage::ToFolding, WorkOrderStage::Folding, WorkOrderStage::Binding]),
            'overdue' => $orders->filter(fn (WorkOrder $o) => $o->due_on && $o->due_on->isPast() && $o->stage !== WorkOrderStage::Dispatched)->count(),
        ]);
    }

    public function create(Request $request, PaperStock $stock): View
    {
        return view('work-orders.create', [
            'number' => WorkOrder::nextNumber(),
            'books' => Book::query()->active()->whereHas('formats')->with('formats')->orderBy('name')->get(),
            'balances' => $stock->balances()->filter(fn (array $row) => $row['balance'] > 0)->values(),
            // Every stock with rims, for covering a shortage from another party's (or the press's) paper.
            'covers' => $stock->balances()->filter(fn (array $row) => $row['balance'] > 0)
                ->map(fn (array $row) => ['type' => $row['paper_type']->id, 'party' => $row['party']->id, 'name' => $row['party']->name, 'paper' => $row['paper_type']->label(), 'balance' => $row['balance']])->values(),
            'machines' => Machine::query()->where('type', 'printing')->orderBy('code')->get(),
            'presses' => Party::query()->active()->where('kind', PartyKind::Press)->orderBy('name')->get(),
            'buyers' => Party::query()->active()->where('kind', PartyKind::Buyer)->orderBy('name')->get(),
            'defaultWastage' => (float) Setting::get(Setting::DefaultWastagePercent, 3),
            'formatId' => $request->integer('format') ?: null,
        ]);
    }

    public function store(StoreWorkOrderRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $format = BookFormat::query()->findOrFail($data['book_format_id']);
        $isOutsource = $data['mode'] === PrintMode::Outsource->value;

        $order = new WorkOrder(array_merge(collect($data)->except('shortage_stock')->all(), [
            'number' => WorkOrder::nextNumber(),
            'forms' => $format->forms,
            'rims_needed' => $request->rimsNeeded(),
            'machine_id' => $isOutsource ? null : $data['machine_id'],
            'press_id' => $isOutsource ? $data['press_id'] : null,
            'printing_rate' => $isOutsource ? $data['printing_rate'] : null,
            'stage' => WorkOrderStage::Waiting,
            'created_by' => $request->user()->id,
        ]));
        $order->shortageStock = $request->shortageStock();
        $order->save();

        $message = __(':number saved; :rims rims issued from stock.', ['number' => $order->number, 'rims' => number_format($order->rims_needed)]);
        if ($loan = PaperLoan::query()->where('note', $order->number)->latest('id')->first()) {
            $message .= ' '.__(':short rims were short and came from :lender; :party owes them (see Paper owed).', ['short' => $loan->rims, 'lender' => $loan->lender->name, 'party' => $loan->borrower->name]);
        }

        return redirect()->route('work-orders.show', $order)->with('status', $message);
    }

    /**
     * The order's form, filled in, to correct it.
     */
    public function edit(WorkOrder $workOrder, PaperStock $stock): View
    {
        abort_unless($workOrder->canBeEdited(), 409, __('A dispatched order cannot be changed.'));
        $issued = (int) ($workOrder->paperIssue?->quantity ?? 0);

        return view('work-orders.create', [
            'order' => $workOrder,
            'number' => $workOrder->number,
            'books' => Book::query()->where(fn ($q) => $q->active()->orWhereHas('formats', fn ($f) => $f->whereKey($workOrder->book_format_id)))
                ->whereHas('formats')->with('formats')->orderBy('name')->get(),
            // The order's own rims count as in stock for it: they go back if it takes fewer or other paper.
            'balances' => $stock->balances()->map(fn (array $row) => $row['paper_type']->id === $workOrder->paper_type_id && $row['party']->id === $workOrder->party_id
                ? ['balance' => $row['balance'] + $issued] + $row : $row)
                ->filter(fn (array $row) => $row['balance'] > 0 || ($row['paper_type']->id === $workOrder->paper_type_id && $row['party']->id === $workOrder->party_id))->values(),
            'covers' => collect(),
            'machines' => Machine::query()->where('type', 'printing')->orderBy('code')->get(),
            'presses' => Party::query()->where('kind', PartyKind::Press)->where(fn ($q) => $q->where('is_active', true)->orWhereKey($workOrder->press_id))->orderBy('name')->get(),
            'buyers' => Party::query()->where('kind', PartyKind::Buyer)->where(fn ($q) => $q->where('is_active', true)->orWhereKey($workOrder->buyer_id))->orderBy('name')->get(),
            'defaultWastage' => (float) $workOrder->wastage_percent,
            'formatId' => $workOrder->book_format_id,
        ]);
    }

    /**
     * Save a corrected order. What else it changes (paper issued from stock, its press or machine, Younus's
     * printing lines) is listed first; the manager confirms, then the order and those records change together.
     */
    public function update(StoreWorkOrderRequest $request, WorkOrder $workOrder): RedirectResponse
    {
        abort_unless($workOrder->canBeEdited(), 409, __('A dispatched order cannot be changed.'));
        $data = collect($request->validated())->except('shortage_stock')->all();
        $format = BookFormat::query()->findOrFail($data['book_format_id']);
        $isOutsource = $data['mode'] === PrintMode::Outsource->value;
        $new = array_merge($data, [
            'forms' => $format->forms,
            'rims_needed' => $request->rimsNeeded(),
            'machine_id' => $isOutsource ? null : $data['machine_id'],
            'press_id' => $isOutsource ? $data['press_id'] : null,
            'printing_rate' => $isOutsource ? $data['printing_rate'] : null,
        ]);

        [$blocks, $changes] = $this->editEffects($workOrder, $new);
        if ($blocks) {
            return back()->withInput()->withErrors(['order' => $blocks[0]]);
        }
        if ($changes && ! $request->boolean('confirmed')) {
            return back()->withInput()->with('editChanges', $changes);
        }

        DB::transaction(function () use ($workOrder, $new): void {
            $workOrder->fill($new)->save();
            $workOrder->refresh();

            // Its paper issue follows the order: rims, paper and party, book, and where it went.
            if ($issue = $workOrder->paperIssue) {
                $issue->forceFill([
                    'paper_type_id' => $workOrder->paper_type_id, 'party_id' => $workOrder->party_id, 'quantity' => $workOrder->rims_needed,
                    'kind' => $workOrder->mode === PrintMode::Outsource ? PaperIssueKind::Outsource : PaperIssueKind::InHouse,
                    'book_format_id' => $workOrder->book_format_id, 'book_name' => $workOrder->bookName(), 'copies' => $workOrder->copies,
                    'wastage_percent' => $workOrder->wastage_percent, 'issued_to' => $workOrder->printedAt(),
                    'machine_id' => $workOrder->mode === PrintMode::InHouse ? $workOrder->machine_id : null,
                ])->save();
            }

            // Unpaid printing lines in Younus ka khata take the new rate; paid ones stay as they were.
            if ($workOrder->printing_rate !== null) {
                $workOrder->rimLoadings()->where('kind', RimMove::Printing)->whereNull('paid_on')->get()
                    ->each(fn (RimLoading $line) => $line->update([
                        'rate_per_rim' => $workOrder->printing_rate,
                        'amount' => RimLoading::price((float) $line->rims, (float) $workOrder->printing_rate),
                    ]));
            }
        });

        return redirect()->route('work-orders.show', $workOrder)->with('status', __(':number saved.', ['number' => $workOrder->number]));
    }

    /**
     * What editing the order would do to the records linked to it: changes that cannot be made, and the changes
     * to confirm.
     *
     * @param  array<string, mixed>  $new
     * @return array{0: list<string>, 1: list<string>}
     */
    private function editEffects(WorkOrder $order, array $new): array
    {
        $blocks = [];
        $changes = [];
        $issue = $order->paperIssue;
        $rims = (int) $new['rims_needed'];
        $samePile = (int) $new['paper_type_id'] === $order->paper_type_id && (int) $new['party_id'] === $order->party_id;
        $paperChanges = $rims !== (int) $order->rims_needed || ! $samePile;
        $modeChanges = $new['mode'] !== $order->mode->value;
        $loaded = (int) $order->dispatches()->sum('copies');
        $back = (int) $order->outsideReceipts()->sum('leftover_rims') + (int) ($issue?->returned_quantity ?? 0);

        if ($paperChanges && PaperLoan::query()->where('note', $order->number)->exists()) {
            $blocks[] = __('This order took rims from another stock to cover a shortage, so its paper and rims cannot be changed here.');
        }
        if ($paperChanges && $rims < $back) {
            $blocks[] = __(':n rims of this order already came back unused, so it cannot need fewer than that.', ['n' => number_format($back)]);
        }
        if ((int) $new['copies'] < $loaded) {
            $blocks[] = __(':n copies are already loaded, so the order cannot be for fewer.', ['n' => number_format($loaded)]);
        }
        if ($modeChanges && ($order->rimLoadings()->exists() || $order->outsideReceipts()->exists() || $order->printed_copies)) {
            $blocks[] = __('Work is already recorded for printing at :where, so in-house or outside cannot be changed.', ['where' => $order->printedAt()]);
        }

        if ($issue && $paperChanges) {
            $oldPile = $order->paperType?->code.' — '.$order->party?->name;
            $newPile = PaperType::query()->whereKey($new['paper_type_id'])->value('code').' — '.Party::query()->whereKey($new['party_id'])->value('name');
            $changes[] = $samePile
                ? __('Paper issued from stock (:pile) changes from :old to :new rims; :diff rims :way stock.', [
                    'pile' => $oldPile, 'old' => number_format($order->rims_needed), 'new' => number_format($rims),
                    'diff' => number_format(abs($rims - $order->rims_needed)), 'way' => $rims > $order->rims_needed ? __('more come out of') : __('go back into'),
                ])
                : __('The :old rims go back into the stock of :from, and :new rims come out of the stock of :to.', [
                    'old' => number_format($order->rims_needed), 'from' => $oldPile, 'new' => number_format($rims), 'to' => $newPile,
                ]);
            $carried = $order->rimLoadings()->whereIn('kind', [RimMove::ToPress, RimMove::ToOutside])->get();
            if ($carried->isNotEmpty()) {
                $changes[] = __('Younus ka khata: carrying :rims rims to the press stays as entered; change it in the khata if fewer or more rims went.', ['rims' => InventoryItem::qty($carried->sum('rims'))]);
            }
        }
        $newWhere = $new['mode'] === PrintMode::Outsource->value
            ? Party::query()->whereKey($new['press_id'])->value('name')
            : __('Machine :code', ['code' => Machine::query()->whereKey($new['machine_id'])->value('code') ?? '—']);
        if ($issue && $newWhere !== $order->printedAt()) {
            $changes[] = __('Paper issue: sent to :old becomes :new.', ['old' => $order->printedAt(), 'new' => $newWhere]);
        }
        if ((int) $new['book_format_id'] !== $order->book_format_id && $issue) {
            $changes[] = __('Paper issue: the book changes to :book.', ['book' => BookFormat::query()->with('book')->find($new['book_format_id'])?->book?->name]);
        }
        $printing = $order->rimLoadings()->where('kind', RimMove::Printing)->get();
        if ($new['printing_rate'] !== null && $printing->isNotEmpty() && (float) $new['printing_rate'] !== (float) $order->printing_rate) {
            $unpaid = $printing->whereNull('paid_on');
            if ($unpaid->isNotEmpty()) {
                $changes[] = __('Younus ka khata: :n unpaid printing line(s) change from Rs :old to Rs :new a rim (Rs :from → Rs :to).', [
                    'n' => $unpaid->count(), 'old' => InventoryItem::qty($order->printing_rate), 'new' => InventoryItem::qty($new['printing_rate']),
                    'from' => number_format($unpaid->sum('amount')), 'to' => number_format($unpaid->sum(fn (RimLoading $l) => RimLoading::price((float) $l->rims, (float) $new['printing_rate']))),
                ]);
            }
            if ($printing->whereNotNull('paid_on')->isNotEmpty()) {
                $changes[] = __('Younus ka khata: :n printing line(s) already paid stay at the old rate.', ['n' => $printing->whereNotNull('paid_on')->count()]);
            }
        }
        if ((int) $new['copies'] !== $order->copies && $order->contractorJobs()->exists()) {
            $changes[] = __('Contractor jobs keep their own copies and amounts; change them on each job if needed.');
        }

        return [$blocks, $changes];
    }

    /**
     * Take the order back one stage. Nothing recorded is deleted; it moves on again from there.
     */
    public function back(WorkOrder $workOrder): RedirectResponse
    {
        if ($blocker = $workOrder->backBlocker()) {
            return back()->withErrors(['stage' => $blocker]);
        }
        $previous = $workOrder->stage->previous();
        $workOrder->forceFill(['stage' => $previous])->save();

        return back()->with('status', __(':number moved back to :stage.', ['number' => $workOrder->number, 'stage' => $previous->label()]));
    }

    /**
     * Everything about one order: paper, outside printing, contractors, plates, waste and dispatch.
     */
    public function show(WorkOrder $workOrder): View
    {
        $workOrder->load(['bookFormat.book', 'paperType', 'party', 'machine', 'press', 'buyer', 'paperIssue', 'creator', 'reviewer',
            'outsideReceipts', 'contractorJobs.contractor', 'plateJobs.processor', 'dispatches.buyer', 'wasteEntries', 'rimLoadings']);
        $sheets = $workOrder->paperType->sheets_per_unit ?: 500;

        return view('work-orders.show', [
            'order' => $workOrder,
            'rims' => WorkOrder::rims((float) $workOrder->forms, $workOrder->copies, (float) $workOrder->wastage_percent, $sheets),
            'godowns' => Godown::query()->active()->orderBy('name')->get(),
            'dispatched' => $workOrder->dispatches->sum('copies'),
            'printedBack' => $workOrder->outsideReceipts->sum('printed_copies'),
        ]);
    }

    /**
     * Move the order to its next stage once that stage's work is recorded. Finishing in-house printing
     * asks for the printed copies and the date here.
     */
    public function advance(Request $request, WorkOrder $workOrder): RedirectResponse
    {
        $next = $workOrder->stage->next();
        abort_unless($next && ! $workOrder->isPending() && $workOrder->paper_issue_id, 409, __('This order cannot move on yet.'));

        if ($workOrder->stage === WorkOrderStage::Printing && $workOrder->mode === PrintMode::InHouse) {
            $data = $request->validate([
                'printed_copies' => ['required', 'integer', 'min:1'],
                'printed_on' => ['required', 'date', 'after_or_equal:'.$workOrder->ordered_on->toDateString(), 'before_or_equal:today'],
            ]);
            $workOrder->forceFill($data);
        }

        if ($blocker = $workOrder->advanceBlocker()) {
            return back()->withErrors(['stage' => $blocker]);
        }

        $workOrder->forceFill(['stage' => $next])->save();

        return back()->with('status', __(':number moved to :stage.', ['number' => $workOrder->number, 'stage' => $next->label()]));
    }

    /**
     * Younus carried the paper from the godown to our press, or to the outside press (with the printing charge he
     * takes there). Entered on the work order when the rims move.
     */
    public function carryPaper(Request $request, WorkOrder $workOrder): RedirectResponse
    {
        abort_unless($workOrder->paper_issue_id, 409, __('Paper has not been issued for this order yet.'));
        $outside = $workOrder->mode === PrintMode::Outsource;
        $data = $request->validate([
            'carried_on' => ['required', 'date', 'before_or_equal:today'],
            'younus_rims' => ['required', 'numeric', 'min:0.5'],
            'younus_rate' => ['required', 'numeric', 'min:0'],
            'printing_rate' => [$outside && $workOrder->printing_rate === null ? 'required' : 'nullable', 'numeric', 'min:0'],
        ]);

        DB::transaction(function () use ($data, $workOrder, $outside, $request): void {
            $by = $request->user()->id;
            RimLoading::record($workOrder, $outside ? RimMove::ToOutside : RimMove::ToPress, (float) $data['younus_rims'], (float) $data['younus_rate'], $data['carried_on'], $by);
            if ($outside) {
                if ($workOrder->printing_rate === null) {
                    $workOrder->forceFill(['printing_rate' => $data['printing_rate']])->save();
                }
                RimLoading::record($workOrder, RimMove::Printing, (float) $data['younus_rims'], (float) $workOrder->printing_rate, $data['carried_on'], $by);
            }
        });

        return back()->with('status', __('Added to Younus ka khata.'));
    }

    /**
     * Printed work back from the outside press; unused rims return to the godown as a receipt slip.
     */
    public function receiveOutside(Request $request, WorkOrder $workOrder): RedirectResponse
    {
        abort_unless($workOrder->mode === PrintMode::Outsource && $workOrder->paper_issue_id, 409);

        $data = $request->validate([
            'received_on' => ['required', 'date'],
            'printed_copies' => ['required', 'integer', 'min:0'],
            'leftover_rims' => ['nullable', 'integer', 'min:0', 'max:'.max(0, $workOrder->rimsUsed())],
            'godown_id' => ['nullable', 'required_with:leftover_rims', Rule::exists('godowns', 'id')->where('is_active', true)],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        DB::transaction(function () use ($data, $workOrder, $request): void {
            $receipt = null;
            if ((int) ($data['leftover_rims'] ?? 0) > 0) {
                $receipt = PaperReceipt::create([
                    'slip_no' => 'RET-'.$workOrder->number.'-'.(OutsidePrintReceipt::query()->where('work_order_id', $workOrder->id)->count() + 1),
                    'received_at' => $data['received_on'].' '.now()->format('H:i'),
                    'party_id' => $workOrder->party_id, 'paper_type_id' => $workOrder->paper_type_id,
                    'quantity' => $data['leftover_rims'], 'godown_id' => $data['godown_id'],
                    'received_by' => $request->user()->name,
                    'note' => __('Unused paper returned by :press for :number', ['press' => $workOrder->press?->name, 'number' => $workOrder->number]),
                    'created_by' => $request->user()->id,
                ]);
            }

            OutsidePrintReceipt::create([
                'work_order_id' => $workOrder->id, 'received_on' => $data['received_on'],
                'printed_copies' => $data['printed_copies'], 'leftover_rims' => (int) ($data['leftover_rims'] ?? 0),
                'paper_receipt_id' => $receipt?->id,
                'note' => $data['note'] ?? null, 'created_by' => $request->user()->id,
            ]);

        });

        return back()->with('status', __('Printed work received from :press.', ['press' => $workOrder->press?->name]));
    }

    /**
     * Only an order still waiting for approval can be deleted; nothing has left the godown yet.
     */
    public function destroy(WorkOrder $workOrder): RedirectResponse
    {
        abort_unless($workOrder->canBeDeleted(), 409, __('Work has already been recorded on this order, so it cannot be deleted.'));

        // Its paper goes back into stock.
        DB::transaction(function () use ($workOrder): void {
            // All the paper it took goes back, and a shortage it caused is no longer owed.
            $issues = PaperIssue::query()->where('reference', $workOrder->number)->get();
            PaperLoan::query()->whereIn('paper_issue_id', $issues->pluck('id'))->delete();
            $workOrder->delete();
            $issues->each->delete();
        });

        return redirect()->route('work-orders.index')->with('status', __(':number deleted.', ['number' => $workOrder->number]));
    }
}
