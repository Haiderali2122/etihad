<?php

namespace App\Support\StatDetails;

use App\Enums\ApprovalStatus;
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
use App\Models\ProcessorPayment;
use App\Models\RimLoading;
use App\Models\WorkOrder;
use App\Models\YounusPayment;
use App\Support\StatDetail;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The records behind the production cards: work orders, dispatch, buyers, contractors, plates and Younus.
 * Used by App\Support\StatDetails, which gives $this->request, month() and money().
 */
trait ProductionStats
{
    // Work orders board

    /**
     * The orders on the board, as the board picks them.
     *
     * @return Collection<int, WorkOrder>
     */
    private function boardOrders(): Collection
    {
        return WorkOrder::query()->with(['bookFormat.book', 'buyer'])
            ->where('status', '!=', ApprovalStatus::Rejected)
            ->where(fn ($q) => $q->where('stage', '!=', WorkOrderStage::Dispatched)->orWhere('updated_at', '>=', now()->subDays(30)))
            ->orderBy('due_on')->orderBy('id')
            ->get();
    }

    /**
     * @param  Collection<int, WorkOrder>  $orders
     */
    private function ordersDetail(string $title, Collection $orders): StatDetail
    {
        return new StatDetail(
            title: $title,
            ability: 'orders.view',
            rows: $orders->values(),
            columns: [
                [__('Order'), fn (WorkOrder $o) => $o->number],
                [__('Book'), fn (WorkOrder $o) => $o->bookName()],
                [__('Buyer'), fn (WorkOrder $o) => $o->buyer?->name],
                [__('Stage'), fn (WorkOrder $o) => $o->stage->label()],
                [__('Ordered on'), fn (WorkOrder $o) => $o->ordered_on, 'date'],
                [__('Due on'), fn (WorkOrder $o) => $o->due_on, 'date'],
                [__('Copies'), fn (WorkOrder $o) => $o->copies, 'num'],
            ],
            totals: [__('Orders') => number_format($orders->count()), __('Copies') => number_format($orders->sum('copies'))],
            back: route('work-orders.index'),
        );
    }

    private function statOrdersInProduction(): StatDetail
    {
        return $this->ordersDetail(__('Orders in production'), $this->boardOrders()
            ->whereIn('stage', [WorkOrderStage::Printing, WorkOrderStage::ToFolding, WorkOrderStage::Folding, WorkOrderStage::Binding]));
    }

    private function statOrdersWaiting(): StatDetail
    {
        return $this->ordersDetail(__('Orders waiting approval'), $this->boardOrders()->where('stage', WorkOrderStage::Waiting));
    }

    private function statOrdersOverdue(): StatDetail
    {
        return $this->ordersDetail(__('Orders past due date'), $this->boardOrders()
            ->filter(fn (WorkOrder $o) => $o->due_on && $o->due_on->isPast() && $o->stage !== WorkOrderStage::Dispatched));
    }

    // One work order

    private function order(): WorkOrder
    {
        return WorkOrder::query()->with('bookFormat.book')->findOrFail($this->request->integer('order'));
    }

    private function statOrderPaper(): StatDetail
    {
        $order = $this->order()->load(['paperIssue.party', 'paperIssue.paperType', 'paperType', 'party']);
        $issue = $order->paperIssue;

        return new StatDetail(
            title: __('Paper for :order', ['order' => $order->number]),
            ability: 'orders.view',
            rows: collect($issue ? [$issue] : []),
            columns: [
                [__('Date'), fn ($i) => $i->issued_on, 'date'],
                [__('Party'), fn ($i) => $i->party?->name],
                [__('Paper'), fn ($i) => $i->paperType?->label()],
                [__('Rims'), fn ($i) => $i->quantity, 'num'],
            ],
            subtitle: $order->bookName(),
            totals: [__('Rims needed') => number_format($order->rims_needed), __('Paper') => $order->paperType->label().' · '.$order->party->name],
            back: route('work-orders.show', $order),
        );
    }

    private function statOrderYounus(): StatDetail
    {
        $order = $this->order();
        $rows = RimLoading::query()->where('work_order_id', $order->id)->orderBy('loaded_on')->orderBy('id')->get();

        return new StatDetail(
            title: __('Younus ka khata for :order', ['order' => $order->number]),
            ability: 'orders.view',
            rows: $rows,
            columns: [
                [__('Date'), fn (RimLoading $l) => $l->loaded_on, 'date'],
                [__('Work'), fn (RimLoading $l) => $l->workLabel()],
                [__('Rims'), fn (RimLoading $l) => (float) $l->rims, 'qty'],
                [__('Rate'), fn (RimLoading $l) => (float) $l->rate_per_rim, 'qty'],
                [__('Amount'), fn (RimLoading $l) => $l->amount, 'money'],
                [__('Paid on'), fn (RimLoading $l) => $l->paid_on, 'date'],
            ],
            subtitle: $order->bookName(),
            totals: [__('Total') => $this->money($rows->sum('amount')), __('Unpaid') => $this->money($rows->whereNull('paid_on')->sum('amount'))],
            back: route('work-orders.show', $order),
        );
    }

    private function statOrderContractors(): StatDetail
    {
        $order = $this->order();
        $rows = ContractorJob::query()->with('contractor')->where('work_order_id', $order->id)->latest('job_on')->latest('id')->get();

        return new StatDetail(
            title: __('Folding & binding for :order', ['order' => $order->number]),
            ability: 'orders.view',
            rows: $rows,
            columns: [
                [__('Date'), fn (ContractorJob $j) => $j->job_on, 'date'],
                [__('Contractor'), fn (ContractorJob $j) => $j->contractor?->name],
                [__('Work'), fn (ContractorJob $j) => $j->kind->label()],
                [__('Copies'), fn (ContractorJob $j) => $j->copies, 'num'],
                [__('Amount'), fn (ContractorJob $j) => $j->amount, 'money'],
            ],
            subtitle: $order->bookName(),
            totals: [__('Total') => $this->money($rows->sum('amount'))],
            back: route('work-orders.show', $order),
        );
    }

    private function statOrderDispatched(): StatDetail
    {
        $order = $this->order();
        $rows = Dispatch::query()->with('buyer')->where('work_order_id', $order->id)->latest('dispatched_on')->latest('id')->get();

        return new StatDetail(
            title: __('Dispatched for :order', ['order' => $order->number]),
            ability: 'orders.view',
            rows: $rows,
            columns: $this->dispatchColumns(),
            subtitle: $order->bookName(),
            totals: [__('Copies sent') => number_format($rows->sum('copies')), __('Copies ordered') => number_format($order->copies)],
            back: route('work-orders.show', $order),
        );
    }

    // Dispatch and buyers

    /**
     * @return list<array{0: string, 1: \Closure(Dispatch): mixed, 2?: string}>
     */
    private function dispatchColumns(): array
    {
        return [
            [__('Date'), fn (Dispatch $d) => $d->dispatched_on, 'date'],
            [__('Slip'), fn (Dispatch $d) => $d->number],
            [__('Buyer'), fn (Dispatch $d) => $d->buyer?->name],
            [__('Book'), fn (Dispatch $d) => $d->bookFormat?->book?->name ?? $d->workOrder?->bookName()],
            [__('Bundles'), fn (Dispatch $d) => $d->bundles, 'num'],
            [__('Copies'), fn (Dispatch $d) => $d->copies, 'num'],
            [__('Loading labour'), fn (Dispatch $d) => $d->labour_amount, 'money'],
        ];
    }

    private function statDispatchedMonth(): StatDetail
    {
        [$from, $to] = $this->month();
        $rows = Dispatch::query()->with(['buyer', 'bookFormat.book', 'workOrder.bookFormat.book'])
            ->whereBetween('dispatched_on', [$from->toDateString(), $to->toDateString()])->latest('dispatched_on')->latest('id')->get();

        return new StatDetail(
            title: __('Dispatched in :month', ['month' => $from->translatedFormat('F Y')]),
            ability: 'orders.view',
            rows: $rows,
            columns: $this->dispatchColumns(),
            totals: [
                __('Copies') => number_format($rows->sum('copies')),
                __('Bundles') => number_format($rows->sum('bundles')),
                __('Loading labour') => $this->money($rows->sum('labour_amount')),
            ],
            back: route('dispatches.index'),
        );
    }

    private function buyer(): Party
    {
        $buyer = Party::query()->findOrFail($this->request->integer('buyer'));
        abort_unless($buyer->kind === PartyKind::Buyer, 404);

        return $buyer;
    }

    private function statBuyerDispatches(): StatDetail
    {
        $buyer = $this->buyer();
        $rows = Dispatch::query()->with(['buyer', 'bookFormat.book', 'workOrder.bookFormat.book'])->where('buyer_id', $buyer->id)->latest('dispatched_on')->latest('id')->get();

        return new StatDetail(
            title: __('Copies supplied to :buyer', ['buyer' => $buyer->name]),
            ability: 'orders.view',
            rows: $rows,
            columns: $this->dispatchColumns(),
            totals: [__('Copies') => number_format($rows->sum('copies')), __('Loads') => number_format($rows->count())],
            back: route('buyers.show', $buyer),
        );
    }

    private function statBuyerAdvances(): StatDetail
    {
        $buyer = $this->buyer();
        $left = $this->request->query('show') === 'left';
        $entries = BuyerEntry::query()->where('party_id', $buyer->id)->latest('entry_on')->latest('id')->get();
        $advances = (int) $entries->where('kind', BuyerEntryKind::Advance)->sum('amount');
        $adjusted = (int) $entries->where('kind', BuyerEntryKind::Adjustment)->sum('amount');
        $rows = $left ? $entries : $entries->where('kind', BuyerEntryKind::Advance)->values();

        return new StatDetail(
            title: $left ? __('Advance left to adjust for :buyer', ['buyer' => $buyer->name]) : __('Advances from :buyer', ['buyer' => $buyer->name]),
            ability: 'orders.view',
            rows: $rows,
            columns: [
                [__('Date'), fn (BuyerEntry $e) => $e->entry_on, 'date'],
                [__('Entry'), fn (BuyerEntry $e) => $e->kind->label()],
                [__('Details'), fn (BuyerEntry $e) => $e->note],
                [__('Received'), fn (BuyerEntry $e) => $e->kind === BuyerEntryKind::Advance ? $e->amount : null, 'money'],
                [__('Adjusted'), fn (BuyerEntry $e) => $e->kind === BuyerEntryKind::Adjustment ? $e->amount : null, 'money'],
            ],
            totals: array_filter([
                __('Advances received') => $this->money($advances),
                __('Adjusted') => $left ? $this->money($adjusted) : null,
                __('Left to adjust') => $left ? $this->money($advances - $adjusted) : null,
            ]),
            back: route('buyers.show', $buyer),
        );
    }

    // Contractors

    /**
     * Each contractor with what was earned and paid, filtered.
     *
     * @param  \Closure(int, int): bool  $keep  earned, paid
     */
    private function contractorsDetail(string $title, \Closure $keep, string $figure): StatDetail
    {
        $rows = Contractor::query()
            ->withSum('jobs', 'amount')
            ->withSum(['payments' => fn ($q) => $q->notRejected()], 'amount')
            ->orderBy('name')->get()
            ->filter(fn (Contractor $c) => $keep((int) $c->jobs_sum_amount, (int) $c->payments_sum_amount))->values();
        $amount = fn (Contractor $c) => abs((int) $c->jobs_sum_amount - (int) $c->payments_sum_amount);

        return new StatDetail(
            title: $title,
            ability: 'orders.view',
            rows: $rows,
            columns: [
                [__('Contractor'), fn (Contractor $c) => $c->name],
                [__('Earned on jobs'), fn (Contractor $c) => (int) $c->jobs_sum_amount, 'money'],
                [__('Advances and payments'), fn (Contractor $c) => (int) $c->payments_sum_amount, 'money'],
                [$figure, $amount, 'money'],
            ],
            totals: [$figure => $this->money($rows->sum($amount))],
            back: route('contractors.index'),
        );
    }

    private function statContractorsOwed(): StatDetail
    {
        return $this->contractorsDetail(__('Owed to contractors'), fn (int $earned, int $paid) => $earned > $paid, __('Owed'));
    }

    private function statContractorsAdvanced(): StatDetail
    {
        return $this->contractorsDetail(__('Advanced, not yet earned'), fn (int $earned, int $paid) => $paid > $earned, __('Advanced'));
    }

    /**
     * @param  Collection<int, ContractorJob>  $jobs
     */
    private function contractorJobsDetail(string $title, Collection $jobs, ?string $back): StatDetail
    {
        return new StatDetail(
            title: $title,
            ability: 'orders.view',
            rows: $jobs,
            columns: [
                [__('Date'), fn (ContractorJob $j) => $j->job_on, 'date'],
                [__('Contractor'), fn (ContractorJob $j) => $j->contractor?->name],
                [__('Order'), fn (ContractorJob $j) => $j->workOrder?->number],
                [__('Book'), fn (ContractorJob $j) => $j->workOrder?->bookName()],
                [__('Work'), fn (ContractorJob $j) => $j->kind->label()],
                [__('Copies'), fn (ContractorJob $j) => $j->copies, 'num'],
                [__('Amount'), fn (ContractorJob $j) => $j->amount, 'money'],
            ],
            totals: [__('Jobs') => number_format($jobs->count()), __('Amount') => $this->money($jobs->sum('amount'))],
            back: $back,
        );
    }

    private function statContractorJobsOpen(): StatDetail
    {
        $jobs = ContractorJob::query()->with(['contractor', 'workOrder.bookFormat.book'])->where('state', 'in_progress')->latest('job_on')->latest('id')->get();

        return $this->contractorJobsDetail(__('Jobs in progress'), $jobs, route('contractors.index'));
    }

    private function contractor(): Contractor
    {
        return Contractor::query()->findOrFail($this->request->integer('contractor'));
    }

    private function statContractorEarned(): StatDetail
    {
        $contractor = $this->contractor();
        $jobs = $contractor->jobs()->with(['contractor', 'workOrder.bookFormat.book'])->latest('job_on')->latest('id')->get();

        return $this->contractorJobsDetail(__('Earned by :name', ['name' => $contractor->name]), $jobs, route('contractors.show', $contractor));
    }

    private function statContractorPaid(): StatDetail
    {
        $contractor = $this->contractor();
        $payments = $contractor->payments()->with('workOrder')->where('status', '!=', ApprovalStatus::Rejected)->latest('paid_on')->latest('id')->get();

        return new StatDetail(
            title: __('Advances and payments to :name', ['name' => $contractor->name]),
            ability: 'orders.view',
            rows: $payments,
            columns: [
                [__('Date'), fn (ContractorPayment $p) => $p->paid_on, 'date'],
                [__('Entry'), fn (ContractorPayment $p) => $p->kind?->label()],
                [__('Order'), fn (ContractorPayment $p) => $p->workOrder?->number],
                [__('Details'), fn (ContractorPayment $p) => $p->note],
                [__('Status'), fn (ContractorPayment $p) => $p->status->label()],
                [__('Amount'), fn (ContractorPayment $p) => $p->amount, 'money'],
            ],
            totals: [__('Total') => $this->money($payments->sum('amount'))],
            back: route('contractors.show', $contractor),
        );
    }

    private function statContractorBalance(): StatDetail
    {
        $contractor = $this->contractor();
        $jobs = $contractor->jobs()->with('workOrder.bookFormat.book')->get()->map(fn (ContractorJob $j) => [
            'model' => $j, 'on' => $j->job_on, 'kind' => $j->kind->label(), 'order' => $j->workOrder?->number, 'details' => $j->workOrder?->bookName(), 'earned' => $j->amount, 'paid' => null,
        ]);
        $payments = $contractor->payments()->with('workOrder')->where('status', '!=', ApprovalStatus::Rejected)->get()->map(fn (ContractorPayment $p) => [
            'model' => $p, 'on' => $p->paid_on, 'kind' => $p->kind?->label(), 'order' => $p->workOrder?->number, 'details' => $p->note, 'earned' => null, 'paid' => $p->amount,
        ]);
        $balance = (int) $jobs->sum('earned') - (int) $payments->sum('paid');

        return new StatDetail(
            title: __(':name: jobs and payments', ['name' => $contractor->name]),
            ability: 'orders.view',
            rows: $jobs->concat($payments)->sortByDesc('on')->values(),
            columns: [
                [__('Date'), fn (array $r) => $r['on'], 'date'],
                [__('Entry'), fn (array $r) => $r['kind']],
                [__('Order'), fn (array $r) => $r['order']],
                [__('Details'), fn (array $r) => $r['details']],
                [__('Earned'), fn (array $r) => $r['earned'], 'money'],
                [__('Paid'), fn (array $r) => $r['paid'], 'money'],
            ],
            totals: [
                __('Earned on jobs') => $this->money($jobs->sum('earned')),
                __('Advances and payments') => $this->money($payments->sum('paid')),
                ($balance >= 0 ? __('Still to pay') : __('Paid ahead')) => $this->money(abs($balance)),
            ],
            back: route('contractors.show', $contractor),
        );
    }

    // Plates

    /**
     * The processor asked for (?processor=), or null for all; a wrong id is a 404.
     */
    private function processor(): ?Party
    {
        if (! $this->request->filled('processor')) {
            return null;
        }
        $processor = Party::query()->findOrFail($this->request->integer('processor'));
        abort_unless($processor->kind === PartyKind::PlateProcessor, 404);

        return $processor;
    }

    private function plateBack(?Party $processor): string
    {
        return $processor ? route('processors.show', $processor) : route('plate-jobs.index');
    }

    private function statPlateBills(): StatDetail
    {
        $processor = $this->processor();
        $show = $this->request->query('show');
        $jobs = PlateJob::query()->with(['processor', 'workOrder.bookFormat.book'])
            ->when($processor, fn ($q) => $q->where('party_id', $processor->id))
            ->when($show === 'paid', fn ($q) => $q->where('paid_amount', '>', 0))
            ->when($show === 'due', fn ($q) => $q->whereColumn('paid_amount', '<', 'amount'))
            ->latest('job_on')->latest('id')->get();
        $who = $processor?->name ?? __('All processors');

        return new StatDetail(
            title: match ($show) {
                'paid' => __('Paid on plate bills: :who', ['who' => $who]),
                'due' => __('Plate bills still to pay: :who', ['who' => $who]),
                default => __('Plate bills: :who', ['who' => $who]),
            },
            ability: 'orders.view',
            rows: $jobs,
            columns: [
                [__('Date'), fn (PlateJob $j) => $j->job_on, 'date'],
                [__('Processor'), fn (PlateJob $j) => $j->processor?->name],
                [__('Order'), fn (PlateJob $j) => $j->workOrder?->number],
                [__('Plates'), fn (PlateJob $j) => $j->plates, 'num'],
                [__('Bill'), fn (PlateJob $j) => $j->amount, 'money'],
                [__('Paid'), fn (PlateJob $j) => $j->paid_amount, 'money'],
                [__('Left'), fn (PlateJob $j) => max(0, $j->amount - $j->paid_amount), 'money'],
            ],
            totals: [
                __('Plate bills') => $this->money($jobs->sum('amount')),
                __('Paid') => $this->money($jobs->sum('paid_amount')),
                __('Remaining to pay') => $this->money($jobs->sum('amount') - $jobs->sum('paid_amount')),
            ],
            back: $this->plateBack($processor),
        );
    }

    private function statPlateAdvance(): StatDetail
    {
        $processor = $this->processor();
        $payments = ProcessorPayment::query()->with(['processor', 'billPayments'])
            ->when($processor, fn ($q) => $q->where('party_id', $processor->id))
            ->latest('paid_on')->latest('id')->get();
        $left = fn (ProcessorPayment $p) => max(0, (int) $p->amount - (int) $p->billPayments->sum('amount'));
        $rows = $payments->filter(fn (ProcessorPayment $p) => $left($p) > 0)->values();

        return new StatDetail(
            title: __('Advance with :who', ['who' => $processor?->name ?? __('All processors')]),
            ability: 'orders.view',
            rows: $rows,
            columns: [
                [__('Date'), fn (ProcessorPayment $p) => $p->paid_on, 'date'],
                [__('Processor'), fn (ProcessorPayment $p) => $p->processor?->name],
                [__('Details'), fn (ProcessorPayment $p) => $p->note],
                [__('Given'), fn (ProcessorPayment $p) => $p->amount, 'money'],
                [__('Used on bills'), fn (ProcessorPayment $p) => (int) $p->billPayments->sum('amount'), 'money'],
                [__('Left'), $left, 'money'],
            ],
            totals: [__('Advance left') => $this->money($rows->sum($left))],
            back: $this->plateBack($processor),
        );
    }

    private function statProcessorPlates(): StatDetail
    {
        $processor = $this->processor();
        abort_if($processor === null, 404);
        $held = $this->request->query('show') === 'held';
        $jobs = PlateJob::query()->with('workOrder.bookFormat.book')->where('party_id', $processor->id)
            ->when($held, fn ($q) => $q->whereColumn('returned_plates', '<', 'plates'))
            ->latest('job_on')->latest('id')->get();

        return new StatDetail(
            title: $held ? __('Plates still with :name', ['name' => $processor->name]) : __('Plates given to :name', ['name' => $processor->name]),
            ability: 'orders.view',
            rows: $jobs,
            columns: [
                [__('Date'), fn (PlateJob $j) => $j->job_on, 'date'],
                [__('Order'), fn (PlateJob $j) => $j->workOrder?->number],
                [__('Book'), fn (PlateJob $j) => $j->workOrder?->bookName()],
                [__('Plates'), fn (PlateJob $j) => $j->plates, 'num'],
                [__('Returned'), fn (PlateJob $j) => $j->returned_plates, 'num'],
                [__('With processor'), fn (PlateJob $j) => max(0, $j->plates - $j->returned_plates), 'num'],
            ],
            totals: [
                __('Plates given') => number_format($jobs->sum('plates')),
                __('Returned') => number_format($jobs->sum('returned_plates')),
                __('Still with processor') => number_format($jobs->sum('plates') - $jobs->sum('returned_plates')),
            ],
            back: route('processors.show', $processor),
        );
    }

    // Younus (rim loading)

    /**
     * The week shown on the Younus page (?week=), Sunday to Saturday.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private function younusWeek(): array
    {
        $week = YounusPayment::weekStart(rescue(fn () => Carbon::parse((string) $this->request->query('week', today()->toDateString())), today(), false));

        return [$week, $week->copy()->addDays(6)];
    }

    /**
     * @return list<array{0: string, 1: \Closure(RimLoading): mixed, 2?: string}>
     */
    private function loadingColumns(): array
    {
        return [
            [__('Date'), fn (RimLoading $l) => $l->loaded_on, 'date'],
            [__('Order'), fn (RimLoading $l) => $l->workOrder?->number],
            [__('Work'), fn (RimLoading $l) => $l->workLabel()],
            [__('Rims'), fn (RimLoading $l) => (float) $l->rims, 'qty'],
            [__('Rate'), fn (RimLoading $l) => (float) $l->rate_per_rim, 'qty'],
            [__('Amount'), fn (RimLoading $l) => $l->amount, 'money'],
        ];
    }

    private function statYounusWeekBill(): StatDetail
    {
        [$week, $weekEnd] = $this->younusWeek();
        $rows = RimLoading::query()->with('workOrder')
            ->whereDate('loaded_on', '>=', $week->toDateString())->whereDate('loaded_on', '<=', $weekEnd->toDateString())
            ->orderBy('loaded_on')->orderBy('id')->get();

        return new StatDetail(
            title: __('Younus bill, :from – :to', ['from' => $week->format('j M'), 'to' => $weekEnd->format('j M Y')]),
            ability: 'orders.view',
            rows: $rows,
            columns: $this->loadingColumns(),
            totals: [__('Total') => $this->money($rows->sum('amount'))],
            back: route('rim-loadings.index', ['week' => $week->toDateString()]),
        );
    }

    private function statYounusWeekAdvances(): StatDetail
    {
        [$week, $weekEnd] = $this->younusWeek();
        $rows = YounusPayment::query()->where('kind', YounusPayment::Advance)
            ->whereDate('paid_on', '>=', $week->toDateString())->whereDate('paid_on', '<=', $weekEnd->toDateString())
            ->orderBy('paid_on')->orderBy('id')->get();

        return new StatDetail(
            title: __('Advances to Younus, :from – :to', ['from' => $week->format('j M'), 'to' => $weekEnd->format('j M Y')]),
            ability: 'orders.view',
            rows: $rows,
            columns: [
                [__('Date'), fn (YounusPayment $p) => $p->paid_on, 'date'],
                [__('Details'), fn (YounusPayment $p) => $p->note],
                [__('Amount'), fn (YounusPayment $p) => $p->amount, 'money'],
            ],
            totals: [__('Total') => $this->money($rows->sum('amount'))],
            back: route('rim-loadings.index', ['week' => $week->toDateString()]),
        );
    }

    private function statYounusToPay(): StatDetail
    {
        $billed = RimLoading::query()->with('workOrder')->whereNull('paid_on')->get()->map(fn (RimLoading $l) => [
            'model' => $l, 'on' => $l->loaded_on, 'kind' => __('Work'), 'details' => trim(($l->workOrder?->number ?? '').' '.$l->workLabel()), 'billed' => $l->amount, 'given' => null,
        ]);
        $given = YounusPayment::query()->get()->map(fn (YounusPayment $p) => [
            'model' => $p, 'on' => $p->paid_on, 'kind' => $p->kind === YounusPayment::Advance ? __('Advance') : __('Payment'), 'details' => $p->note, 'billed' => null, 'given' => $p->amount,
        ]);

        return new StatDetail(
            title: __('To pay Younus'),
            ability: 'orders.view',
            rows: $billed->concat($given)->sortByDesc('on')->values(),
            columns: [
                [__('Date'), fn (array $r) => $r['on'], 'date'],
                [__('Entry'), fn (array $r) => $r['kind']],
                [__('Details'), fn (array $r) => $r['details']],
                [__('Billed'), fn (array $r) => $r['billed'], 'money'],
                [__('Given'), fn (array $r) => $r['given'], 'money'],
            ],
            subtitle: __('All bills less everything given'),
            totals: [
                __('Billed') => $this->money($billed->sum('billed')),
                __('Given') => $this->money($given->sum('given')),
                __('To pay Younus') => $this->money($billed->sum('billed') - $given->sum('given')),
            ],
            back: route('rim-loadings.index'),
        );
    }
}
