<?php

namespace App\Http\Controllers;

use App\Enums\ApprovalStatus;
use App\Enums\PartyKind;
use App\Enums\RimMove;
use App\Http\Requests\StorePaperReceiptRequest;
use App\Models\Godown;
use App\Models\PaperReceipt;
use App\Models\PaperType;
use App\Models\Party;
use App\Models\RimLoading;
use App\Support\PaperStock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class PaperReceiptController extends Controller
{
    public function create(Request $request): View
    {
        $lastSlip = PaperReceipt::query()->pluck('slip_no')
            ->filter(fn (string $slip): bool => ctype_digit($slip))
            ->map(fn (string $slip): int => (int) $slip)
            ->max();

        return view('paper.receipts.create', [
            'parties' => Party::query()->active()->whereIn('kind', [PartyKind::PaperParty, PartyKind::Supplier])->orderBy('name')->get(),
            'paperTypes' => PaperType::query()->active()->orderBy('code')->get(),
            'nextSlip' => $lastSlip === null ? '' : (string) ($lastSlip + 1),
            'godowns' => Godown::query()->active()->orderBy('name')->get(),
            'receivedBy' => $request->user()->name,
            'lastLabourRate' => RimLoading::lastRate(RimMove::IntoGodown),
        ]);
    }

    public function store(StorePaperReceiptRequest $request): RedirectResponse
    {
        $receipt = DB::transaction(function () use ($request): PaperReceipt {
            $receipt = PaperReceipt::create($request->safe()->except(['attachment']) + [
                'attachment' => $this->storeAttachment($request, 'paper'),
                'created_by' => $request->user()->id,
            ]);
            $this->syncKhata($receipt, $request);

            return $receipt;
        });

        $message = $receipt->isPending()
            ? __('Slip :no saved and sent for approval.', ['no' => $receipt->slip_no])
            : __('Slip :no saved.', ['no' => $receipt->slip_no]);

        return redirect()->route('paper-receipts.show', $receipt)->with('status', $message);
    }

    public function edit(Request $request, PaperReceipt $paperReceipt): View
    {
        return view('paper.receipts.create', [
            'receipt' => $paperReceipt,
            'parties' => Party::query()->whereIn('kind', [PartyKind::PaperParty, PartyKind::Supplier])
                ->where(fn ($q) => $q->where('is_active', true)->orWhereKey($paperReceipt->party_id))->orderBy('name')->get(),
            'paperTypes' => PaperType::query()->where(fn ($q) => $q->where('is_active', true)->orWhereKey($paperReceipt->paper_type_id))->orderBy('code')->get(),
            'godowns' => Godown::query()->where(fn ($q) => $q->where('is_active', true)->orWhereKey($paperReceipt->godown_id))->orderBy('name')->get(),
            'nextSlip' => $paperReceipt->slip_no,
            'receivedBy' => $paperReceipt->received_by,
            'lastLabourRate' => RimLoading::lastRate(RimMove::IntoGodown),
        ]);
    }

    /**
     * Correct a slip. Paper already issued from it must still be covered, so the rims cannot drop below what
     * has gone out. The owner's changes stand; anyone else's go back to the owner for approval.
     */
    public function update(StorePaperReceiptRequest $request, PaperReceipt $paperReceipt, PaperStock $stock): RedirectResponse
    {
        $data = $request->safe()->except(['attachment']);
        $samePile = (int) $data['paper_type_id'] === $paperReceipt->paper_type_id && (int) $data['party_id'] === $paperReceipt->party_id;
        $leftInOldPile = $stock->available($paperReceipt->paper_type_id, $paperReceipt->party_id)
            - ($paperReceipt->status === ApprovalStatus::Rejected ? 0 : $paperReceipt->quantity)
            + ($samePile ? (int) $data['quantity'] : 0);

        if ($leftInOldPile < 0) {
            return back()->withInput()->withErrors(['quantity' => __(':n more rims of this paper have already been issued than this slip would leave in stock.', ['n' => number_format(-$leftInOldPile)])]);
        }

        $paperReceipt->fill($data);
        if ($request->hasFile('attachment')) {
            $paperReceipt->attachment = $this->storeAttachment($request, 'paper');
        }
        $user = $request->user();
        $paperReceipt->forceFill($user->can('approve')
            ? ['status' => ApprovalStatus::Approved, 'reviewed_by' => $user->id, 'reviewed_at' => now()]
            : ['status' => ApprovalStatus::Pending, 'reviewed_by' => null, 'reviewed_at' => null])->save();
        $this->syncKhata($paperReceipt, $request);

        return redirect()->route('paper-receipts.show', $paperReceipt)->with('status', $paperReceipt->isPending()
            ? __('Slip :no changed and sent to the owner for approval.', ['no' => $paperReceipt->slip_no])
            : __('Slip :no saved.', ['no' => $paperReceipt->slip_no]));
    }

    /**
     * The truck's rent and the labour for its rims, written in Younus ka khata when it is to pay them: added,
     * changed, or taken out again (paid by the manager instead, they come off his cash). A line Younus has
     * already been paid for stays as it is.
     */
    private function syncKhata(PaperReceipt $receipt, Request $request): void
    {
        $receipt->loadMissing(['party', 'paperType']);
        $details = trim(__('Slip :no', ['no' => $receipt->slip_no]).' · '.$receipt->party?->name.($receipt->truck_no ? ' · '.$receipt->truck_no : ''));
        $on = $receipt->received_at->toDateString();
        $toKhata = $receipt->costs_paid_by === PaperReceipt::PaidByKhata;

        $lines = [
            [$receipt->rentLine(), $toKhata && $receipt->truck_rent > 0, [
                'kind' => RimMove::Other, 'work_type' => PaperReceipt::TruckRent, 'rims' => 1, 'unit' => 'truck',
                'rate_per_rim' => (int) $receipt->truck_rent, 'amount' => (int) $receipt->truck_rent,
            ]],
            [$receipt->labourLine(), $toKhata && $receipt->labourAmount() > 0, [
                'kind' => RimMove::IntoGodown, 'work_type' => null, 'rims' => $receipt->quantity, 'unit' => 'rims',
                'rate_per_rim' => (float) $receipt->labour_rate, 'amount' => $receipt->labourAmount(),
            ]],
        ];
        foreach ($lines as [$line, $wanted, $fields]) {
            if ($line?->isPaid()) {
                continue;
            }
            if (! $wanted) {
                $line?->delete();

                continue;
            }
            $fields += ['details' => $details, 'loaded_on' => $on, 'loaded_by' => 'Younus'];
            $line ? $line->update($fields) : $receipt->rimLoadings()->create($fields + ['created_by' => $request->user()->id]);
        }
    }

    /**
     * The digital receipt slip, drawn on the Etihad letterhead and ready to print.
     */
    public function show(PaperReceipt $paperReceipt): View
    {
        return view('paper.receipts.show', [
            'receipt' => $paperReceipt->load(['party', 'paperType', 'godown', 'creator', 'reviewer']),
        ]);
    }
}
