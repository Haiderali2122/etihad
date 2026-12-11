<?php

namespace App\Http\Controllers;

use App\Models\BillPayment;
use App\Models\MaterialBill;
use App\Models\Party;
use App\Models\Purchase;
use App\Models\SupplierPayment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Inventory suppliers: everyone stock was bought from, with what they billed, what they were paid and what is
 * still owed; and each supplier's own page (like Younus's khata) with their bills, a Pay form and an Advance
 * form. Payments and advances come off the manager's cash.
 */
class SupplierController extends Controller
{
    public function index(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $bills = Purchase::query()->notRejected()
            ->selectRaw('party_id, COUNT(*) as bills, SUM(amount) as billed, SUM(paid_amount) as paid, MAX(purchased_on) as last_on')
            ->groupBy('party_id')->get()->keyBy('party_id');
        $given = SupplierPayment::query()->selectRaw('party_id, SUM(amount) as given')->groupBy('party_id')->pluck('given', 'party_id');
        $used = BillPayment::query()->join('supplier_payments', 'supplier_payments.id', '=', 'bill_payments.supplier_payment_id')
            ->selectRaw('supplier_payments.party_id as party_id, SUM(bill_payments.amount) as used')->groupBy('supplier_payments.party_id')->pluck('used', 'party_id');

        $suppliers = Party::query()->whereIn('id', $bills->keys()->merge($given->keys())->unique())
            ->when($search !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%")))
            ->orderBy('name')->get()
            ->map(function (Party $party) use ($bills, $given, $used): array {
                $row = $bills->get($party->id);

                return [
                    'party' => $party,
                    'bills' => (int) ($row->bills ?? 0),
                    'billed' => (int) ($row->billed ?? 0),
                    'paid' => (int) ($row->paid ?? 0),
                    'owed' => (int) ($row->billed ?? 0) - (int) ($row->paid ?? 0),
                    'advance' => max(0, (int) ($given[$party->id] ?? 0) - (int) ($used[$party->id] ?? 0)),
                    'last_on' => $row?->last_on,
                ];
            })
            ->sortByDesc('owed')->values();

        return view('suppliers.index', [
            'suppliers' => $suppliers,
            // What used to be the Unpaid tab: every bill not fully paid, oldest first.
            'unpaidPurchases' => Purchase::query()->notRejected()->whereColumn('paid_amount', '<', 'amount')->with(['party', 'item.category'])
                ->orderBy('purchased_on')->orderBy('id')->get(),
            'unpaidBills' => MaterialBill::query()->whereColumn('paid_amount', '<', 'total')->with(['category', 'items'])
                ->orderBy('bill_on')->orderBy('id')->get(),
            'search' => $search,
            'totals' => ['billed' => $suppliers->sum('billed'), 'paid' => $suppliers->sum('paid'), 'owed' => $suppliers->sum('owed'), 'advance' => $suppliers->sum('advance')],
        ]);
    }

    public function show(Party $supplier): View
    {
        $purchases = $supplier->purchases()->with(['item.category', 'payments'])->latest('purchased_on')->latest('id')->get();
        $live = $purchases->filter(fn (Purchase $p) => $p->status->value !== 'rejected');
        $billed = (int) $live->sum('amount');
        $paid = (int) $live->sum('paid_amount');

        // Money given from this page, and payments made on a bill directly (from the Purchases tab).
        $given = $supplier->supplierPayments()->withSum('billPayments', 'amount')->latest('paid_on')->latest('id')->get();
        $direct = BillPayment::query()->whereNull('supplier_payment_id')->whereNull('processor_payment_id')
            ->where('payable_type', (new Purchase)->getMorphClass())->whereIn('payable_id', $purchases->pluck('id'))
            ->latest('paid_on')->latest('id')->get();

        return view('suppliers.show', [
            'supplier' => $supplier,
            'receipts' => $this->receipts($purchases),
            'billed' => $billed,
            'paid' => $paid,
            'owed' => $billed - $paid,
            'advance' => SupplierPayment::advanceWith($supplier->id),
            'given' => $given,
            'direct' => $direct,
            'advancesGiven' => (int) $given->where('kind', SupplierPayment::Advance)->sum('amount'),
            'paymentsGiven' => (int) $given->where('kind', SupplierPayment::Payment)->sum('amount') + (int) $direct->sum('amount'),
        ]);
    }

    /**
     * A payment toward the supplier's bills, up to what is owed.
     */
    public function pay(Request $request, Party $supplier): RedirectResponse
    {
        $owed = SupplierPayment::owedTo($supplier->id) - SupplierPayment::advanceWith($supplier->id);
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1', 'max:'.max(1, $owed)],
            'paid_on' => ['required', 'date', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:255'],
        ], ['amount.max' => __('Only Rs :n is owed to :name.', ['n' => number_format(max(0, $owed)), 'name' => $supplier->name])]);

        return $this->give($request, $supplier, SupplierPayment::Payment, $data);
    }

    /**
     * Money given ahead of the bills; the next bills use it up.
     */
    public function advance(Request $request, Party $supplier): RedirectResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'paid_on' => ['required', 'date', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        return $this->give($request, $supplier, SupplierPayment::Advance, $data);
    }

    /**
     * @param  array{amount: int, paid_on: string, note?: ?string}  $data
     */
    private function give(Request $request, Party $supplier, string $kind, array $data): RedirectResponse
    {
        $payment = DB::transaction(function () use ($request, $supplier, $kind, $data): SupplierPayment {
            $payment = SupplierPayment::create($data + ['party_id' => $supplier->id, 'kind' => $kind, 'created_by' => $request->user()->id]);
            SupplierPayment::applyFor($supplier->id);

            return $payment;
        });

        $used = $payment->used();
        $message = $kind === SupplierPayment::Advance
            ? __('Rs :n advance given to :name.', ['n' => number_format($payment->amount), 'name' => $supplier->name])
            : __('Rs :n paid to :name.', ['n' => number_format($payment->amount), 'name' => $supplier->name]);
        if ($used > 0 && $kind === SupplierPayment::Advance) {
            $message .= ' '.__('Rs :n of it went on unpaid bills.', ['n' => number_format($used)]);
        }
        $message .= ' '.__('Still to pay: Rs :n.', ['n' => number_format(SupplierPayment::owedTo($supplier->id))]);

        return redirect()->route('suppliers.show', $supplier)->with('status', $message);
    }

    /**
     * The supplier's bills: rows bought together (one receipt) are one bill.
     *
     * @param  Collection<int, Purchase>  $purchases
     * @return Collection<int, array{key: string, date: mixed, bill_no: ?string, lines: Collection<int, Purchase>, total: int, paid: int, rejected: bool, attachment: ?string}>
     */
    private function receipts(Collection $purchases): Collection
    {
        return $purchases->groupBy(fn (Purchase $p) => $p->receipt_no ?: 'PUR-'.str_pad((string) $p->id, 5, '0', STR_PAD_LEFT))
            ->map(fn (Collection $lines, string $key) => [
                'key' => $key,
                'date' => $lines->first()->purchased_on,
                'bill_no' => $lines->first()->bill_no,
                'lines' => $lines->sortBy('id')->values(),
                'total' => (int) $lines->sum('amount'),
                'paid' => (int) $lines->sum('paid_amount'),
                'rejected' => $lines->every(fn (Purchase $p) => $p->status->value === 'rejected'),
                'attachment' => $lines->first()->attachment,
            ])->values();
    }
}
