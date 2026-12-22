<?php

namespace App\Http\Controllers;

use App\Enums\PrintColour;
use App\Enums\RimMove;
use App\Models\Book;
use App\Models\OutsideBill;
use App\Models\OutsideBoardSend;
use App\Models\OutsidePressPayment;
use App\Models\PaperIssue;
use App\Models\PressReturn;
use App\Models\RimLoading;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * One outside press: the rims sent to it (from which stocks), the printed rims it sent back with their waste, and
 * what is still with it (below nothing, the press owes the rims). A return can be written in Younus ka khata for loading it back.
 */
class PressReturnController extends Controller
{
    public function show(Request $request): View
    {
        $press = trim((string) $request->query('press'));
        $issues = PressReturn::issuesTo($press)->with(['party', 'paperType'])->latest('issued_on')->latest('id')->get();
        $bills = OutsideBill::query()->forPress($press)->latest('billed_on')->latest('id')->get();
        $payments = OutsidePressPayment::query()->forPress($press)->latest('paid_on')->latest('id')->get();
        $boardSends = OutsideBoardSend::query()->forPress($press)->latest('sent_on')->latest('id')->get();
        abort_if($press === '' || ($issues->isEmpty() && $bills->isEmpty() && $payments->isEmpty() && $boardSends->isEmpty()), 404);

        $returns = PressReturn::query()->forPress($press)->with('rimLoading')->latest('returned_on')->latest('id')->get();
        $billed = (int) $bills->sum('amount');
        $moneyGiven = (int) $payments->sum('amount');

        return view('paper.presses.show', [
            'press' => $issues->first()?->issued_to ?? $bills->first()?->press_name ?? $payments->first()?->press_name ?? $boardSends->first()->press_name,
            'bills' => $bills,
            'payments' => $payments,
            'boardSends' => $boardSends,
            'board' => OutsideBill::boardStock($press)->first(),
            'billPaid' => OutsideBill::paidMap([$press]),
            'billed' => $billed,
            'moneyGiven' => $moneyGiven,
            'owed' => $billed - $moneyGiven,
            'issues' => $issues,
            'returns' => $returns,
            // Each stock the rims came from: whose paper and which paper, with the rims sent from it.
            'stocks' => $issues->groupBy(fn (PaperIssue $i) => $i->party_id.'|'.$i->paper_type_id)
                ->map(fn (Collection $group) => ['party' => $group->first()->party, 'paper' => $group->first()->paperType, 'rims' => (int) $group->sum('quantity'), 'times' => $group->count()])
                ->sortByDesc('rims')->values(),
            ...$this->totals($issues, $returns),
            'books' => $this->books(),
            'colours' => PrintColour::cases(),
            'canKhata' => Gate::allows('orders.manage'),
            'lastRate' => RimLoading::lastRate(RimMove::FromOutside),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $press = trim((string) $request->input('press'));
        $issues = PressReturn::issuesTo($press)->get();
        abort_if($press === '' || $issues->isEmpty(), 404);
        // Waste may take the press below nothing (then it owes rims), but more rims than were given cannot come back.
        $totals = $this->totals($issues, PressReturn::query()->forPress($press)->get());
        $canReturn = max(0, round($totals['given'] - $totals['returned'], 2));

        $data = $request->validate([
            'returned_on' => ['required', 'date', 'before_or_equal:today'],
            'book_name' => ['required', 'string', 'max:150'],
            'form_numbers' => ['nullable', 'string', 'max:80'],
            'rims' => ['required', 'numeric', 'min:0.01', 'max:'.max(0.01, $canReturn)],
            'colour' => ['nullable', Rule::enum(PrintColour::class)],
            'note' => ['nullable', 'string', 'max:255'],
            'to_khata' => ['boolean'],
            'rate' => ['nullable', 'required_if_accepted:to_khata', 'numeric', 'min:0', 'max:1000000'],
            'loaded_on' => ['nullable', 'required_if_accepted:to_khata', 'date', 'before_or_equal:today'],
        ], [
            'rims.max' => __('Only :n rims were given to this press and not yet returned.', ['n' => $this->number($canReturn)]),
        ], [
            'rims' => __('rims'), 'rate' => __('rate'), 'loaded_on' => __('date'), 'book_name' => __('book'),
        ]);

        if ($request->boolean('to_khata')) {
            abort_unless(Gate::allows('orders.manage'), 403);
        }

        $press = $issues->first()->issued_to;
        $colour = PrintColour::tryFrom((string) ($data['colour'] ?? ''));
        $book = $this->knownBook($data['book_name']);
        $rims = (float) $data['rims'];

        $return = DB::transaction(function () use ($data, $request, $press, $colour, $book, $rims): PressReturn {
            $line = null;
            if ($request->boolean('to_khata')) {
                $line = RimLoading::create([
                    'kind' => RimMove::FromOutside,
                    'details' => collect([$press, $book, filled($data['form_numbers'] ?? null) ? __('Forms').' '.$data['form_numbers'] : null])->filter()->join(' — '),
                    'loaded_on' => $data['loaded_on'], 'rims' => $rims, 'unit' => 'rims', 'rate_per_rim' => $data['rate'],
                    'amount' => RimLoading::price($rims, (float) $data['rate']), 'loaded_by' => 'Younus', 'created_by' => $request->user()->id,
                ]);
            }

            return PressReturn::create([
                'press_name' => $press, 'returned_on' => $data['returned_on'], 'book_name' => $book,
                'form_numbers' => filled($data['form_numbers'] ?? null) ? trim($data['form_numbers']) : null,
                'rims' => $rims, 'colour' => $colour, 'waste_percent' => $colour?->wastePercent() ?? 0,
                'waste_rims' => $colour ? PressReturn::wasteFor($rims, $colour) : 0, 'rim_loading_id' => $line?->id,
                'note' => $data['note'] ?? null, 'created_by' => $request->user()->id,
            ]);
        });

        $message = __(':n rims returned by :press, :w rims waste.', ['n' => $this->number($rims), 'press' => $press, 'w' => $this->number((float) $return->waste_rims)]);
        if ($return->rimLoading) {
            $message .= ' '.__('Written in Younus ka khata: Rs :amount.', ['amount' => number_format($return->rimLoading->amount)]);
        }

        return redirect()->route('paper-presses.show', ['press' => $press])->with('status', $message);
    }

    /**
     * @param  Collection<int, PaperIssue>  $issues
     * @param  Collection<int, PressReturn>  $returns
     * @return array{given: int, returned: float, waste: float, remaining: float}
     */
    private function totals(Collection $issues, Collection $returns): array
    {
        $given = (int) $issues->sum('quantity');
        $returned = round((float) $returns->sum(fn (PressReturn $r) => (float) $r->rims), 2);
        $waste = round((float) $returns->sum(fn (PressReturn $r) => (float) $r->waste_rims), 2);

        return ['given' => $given, 'returned' => $returned, 'waste' => $waste, 'remaining' => round($given - $returned - $waste, 2)];
    }

    /**
     * Books on the Books list, then books typed on earlier returns.
     *
     * @return Collection<int, string>
     */
    private function books(): Collection
    {
        return Book::query()->active()->orderBy('name')->pluck('name')
            ->merge(PressReturn::query()->whereNotNull('book_name')->distinct()->orderBy('book_name')->pluck('book_name'))
            ->unique(fn (string $b) => mb_strtolower(trim($b)))->values();
    }

    /**
     * A book on the list is spelled as it is there; anything else is kept as typed.
     */
    private function knownBook(string $typed): string
    {
        $typed = trim((string) preg_replace('/\s+/u', ' ', $typed));

        return Book::query()->get(['name'])->first(fn (Book $b) => mb_strtolower($b->name) === mb_strtolower($typed))?->name ?? $typed;
    }

    private function number(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2), '0'), '.');
    }
}
