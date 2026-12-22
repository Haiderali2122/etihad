<?php

namespace App\Http\Controllers;

use App\Models\Book;
use App\Models\BookFormat;
use App\Models\OutsideBill;
use App\Models\OutsideBoardSend;
use App\Models\OutsidePressPayment;
use App\Models\PressReturn;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * The two bill forms for work done outside: an outside press's printing bill and an outer office's work bill.
 * One date for the whole entry; each row has its own press or office, and a new row opens as one is filled.
 * "Save & pay now" also pays each press the total of its rows, off the manager's cash.
 */
class OutsideBillController extends Controller
{
    public function printing(): View
    {
        return $this->page(OutsideBill::Printing);
    }

    public function office(): View
    {
        return $this->page(OutsideBill::OfficeWork);
    }

    public function store(Request $request): RedirectResponse
    {
        $kind = (string) $request->input('kind');
        abort_unless(in_array($kind, [OutsideBill::Printing, OutsideBill::OfficeWork], true), 404);
        $printing = $kind === OutsideBill::Printing;

        // Rows left empty are not bills.
        $request->merge(['rows' => array_values(array_filter((array) $request->input('rows', []), fn ($row) => is_array($row)
            && collect($row)->except(['pinning', 'to_board'])->contains(fn ($v) => filled($v))))]);

        $data = $request->validate([
            'billed_on' => ['required', 'date', 'before_or_equal:today'],
            'rows' => ['required', 'array', 'min:1'],
            'rows.*.press_name' => ['required', 'string', 'max:150'],
            'rows.*.book_name' => ['required', 'string', 'max:150'],
            'rows.*.rate' => ['required', 'numeric', 'min:0', 'max:1000000'],
            ...($printing ? [
                'rows.*.form_numbers' => ['nullable', 'string', 'max:80'],
                'rows.*.colour' => ['nullable', 'string', 'max:40'],
                'rows.*.rims' => ['required', 'numeric', 'min:0.01', 'max:1000000'],
            ] : [
                'rows.*.forms' => ['required', 'numeric', 'min:0.001', 'max:1000'],
                'rows.*.books' => ['required', 'numeric', 'min:0.001', 'max:1000000'],
                'rows.*.pinning' => ['nullable', 'boolean'],
                'rows.*.pinning_rate' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
                'rows.*.to_board' => ['nullable', 'boolean'],
                'rows.*.board_books' => ['nullable', 'required_if_accepted:rows.*.to_board', 'integer', 'min:1', 'max:100000000'],
            ]),
            'pay_now' => ['nullable', 'boolean'],
        ], [
            'rows.required' => __('Fill in at least one bill.'),
        ], [
            'rows.*.press_name' => $printing ? __('press') : __('office'), 'rows.*.book_name' => __('book'),
            'rows.*.rate' => __('rate'), 'rows.*.rims' => __('rims'), 'rows.*.forms' => __('formas'), 'rows.*.books' => __('books'), 'rows.*.board_books' => __('books sent to board'),
        ]);

        $bills = DB::transaction(function () use ($data, $kind, $printing, $request): Collection {
            $next = (int) OutsideBill::query()->where('kind', $kind)->lockForUpdate()->max('bill_no') + 1;
            $bills = collect($data['rows'])->values()->map(function (array $row, int $i) use ($data, $kind, $printing, $request, $next): OutsideBill {
                $common = [
                    'kind' => $kind, 'bill_no' => $next + $i, 'billed_on' => $data['billed_on'],
                    'press_name' => OutsideBill::pressName($row['press_name']), 'book_name' => trim($row['book_name']),
                    'rate' => $row['rate'], 'created_by' => $request->user()->id,
                ];
                if ($printing) {
                    $colours = OutsideBill::coloursIn($row['colour'] ?? null);

                    return OutsideBill::create($common + [
                        'form_numbers' => filled($row['form_numbers'] ?? null) ? trim($row['form_numbers']) : null,
                        'colour' => filled($row['colour'] ?? null) ? trim($row['colour']) : null, 'colours' => $colours,
                        'rims' => $row['rims'], 'amount' => OutsideBill::printingAmount((float) $row['rate'], $colours, (float) $row['rims']),
                    ]);
                }
                $pinning = ! empty($row['pinning']) && filled($row['pinning_rate'] ?? null) ? (float) $row['pinning_rate'] : null;
                $bill = OutsideBill::create($common + [
                    'forms' => $row['forms'], 'books' => $row['books'], 'pinning_rate' => $pinning,
                    'amount' => OutsideBill::officeAmount((float) $row['forms'], (float) $row['rate'], (float) $row['books'], $pinning),
                ]);
                if (! empty($row['to_board'])) {
                    $this->sendToBoard($bill->press_name, $bill->book_name, (int) $row['board_books'], $data['billed_on'], $request->user()->id, $bill->id, "rows.$i.board_books");
                }

                return $bill;
            });

            if ($request->boolean('pay_now')) {
                $bills->groupBy(fn (OutsideBill $b) => PressReturn::key($b->press_name))->each(function (Collection $group) use ($data, $request): void {
                    $amount = (int) $group->sum('amount');
                    if ($amount > 0) {
                        OutsidePressPayment::create([
                            'press_name' => $group->first()->press_name, 'kind' => OutsidePressPayment::Payment, 'paid_on' => $data['billed_on'],
                            'amount' => $amount, 'bill_ids' => $group->pluck('id')->all(),
                            'note' => __('Bill :no', ['no' => $group->pluck('bill_no')->implode(', ')]), 'created_by' => $request->user()->id,
                        ]);
                    }
                });
            }

            return $bills;
        });

        $message = __(':n bills saved, Rs :total.', ['n' => $bills->count(), 'total' => number_format($bills->sum('amount'))]);
        if ($request->boolean('pay_now')) {
            $message .= ' '.__('Paid now off the manager\'s cash.');
        }

        return redirect()->route($printing ? 'outside-bills.printing' : 'outside-bills.office')->with('status', $message);
    }

    /**
     * More books an outer office sent on to the board office, from its page.
     */
    public function board(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'press' => ['required', 'string', 'max:150'],
            'book_name' => ['required', 'string', 'max:150'],
            'books' => ['required', 'integer', 'min:1', 'max:100000000'],
            'sent_on' => ['required', 'date', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:255'],
        ], [], ['book_name' => __('book'), 'books' => __('books')]);
        $press = OutsideBill::pressName($data['press']);
        $book = $this->knownBook($press, $data['book_name']);

        DB::transaction(fn () => $this->sendToBoard($press, $book, (int) $data['books'], $data['sent_on'], $request->user()->id, null, 'books', $data['note'] ?? null));

        return redirect()->route('paper-presses.show', ['press' => $press])->with('status', __(':n books of :book sent to the board. :left still with :office.', [
            'n' => number_format($data['books']), 'book' => $book, 'left' => number_format(OutsideBill::boardLeft($press, $book)), 'office' => $press,
        ]));
    }

    /**
     * Books going to the board cannot be more than the office still has of that book.
     */
    private function sendToBoard(string $press, string $book, int $books, string $on, int $by, ?int $billId, string $field, ?string $note = null): void
    {
        $left = OutsideBill::boardLeft($press, $book);
        if ($books > $left) {
            throw ValidationException::withMessages([$field => __(':office has only :n books of :book left to send to the board.', ['office' => $press, 'n' => number_format(max(0, $left)), 'book' => $book])]);
        }
        OutsideBoardSend::create(['press_name' => $press, 'book_name' => $book, 'sent_on' => $on, 'books' => $books, 'outside_bill_id' => $billId, 'note' => $note, 'created_by' => $by]);
    }

    /**
     * A book on the office's bills is spelled as it is there.
     */
    private function knownBook(string $press, string $typed): string
    {
        $typed = trim((string) preg_replace('/\s+/u', ' ', $typed));

        return OutsideBill::query()->where('kind', OutsideBill::OfficeWork)->forPress($press)->pluck('book_name')
            ->first(fn (string $b) => mb_strtolower(trim($b)) === mb_strtolower($typed)) ?? $typed;
    }

    public function pay(Request $request): RedirectResponse
    {
        $press = OutsideBill::pressName((string) $request->input('press'));
        $owed = OutsideBill::balanceOf($press);
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1', 'max:'.max(1, $owed)],
            'paid_on' => ['required', 'date', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:255'],
        ], ['amount.max' => __('Only Rs :n is owed to :name.', ['n' => number_format(max(0, $owed)), 'name' => $press])]);

        return $this->give($request, $press, OutsidePressPayment::Payment, $data);
    }

    public function advance(Request $request): RedirectResponse
    {
        $press = OutsideBill::pressName((string) $request->input('press'));
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:1'],
            'paid_on' => ['required', 'date', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        return $this->give($request, $press, OutsidePressPayment::Advance, $data);
    }

    /**
     * @param  array{amount: int, paid_on: string, note?: ?string}  $data
     */
    private function give(Request $request, string $press, string $kind, array $data): RedirectResponse
    {
        abort_if($press === '', 404);
        OutsidePressPayment::create($data + ['press_name' => $press, 'kind' => $kind, 'created_by' => $request->user()->id]);

        $message = $kind === OutsidePressPayment::Advance
            ? __('Rs :n advance given to :name.', ['n' => number_format($data['amount']), 'name' => $press])
            : __('Rs :n paid to :name.', ['n' => number_format($data['amount']), 'name' => $press]);
        $message .= ' '.__('Still to pay: Rs :n.', ['n' => number_format(max(0, OutsideBill::balanceOf($press)))]);

        return redirect()->route('paper-presses.show', ['press' => $press])->with('status', $message);
    }

    private function page(string $kind): View
    {
        $bills = OutsideBill::query()->where('kind', $kind)->latest('billed_on')->latest('id')->limit(200)->get();

        return view('outside-bills.create', [
            'kind' => $kind,
            'printing' => $kind === OutsideBill::Printing,
            'bills' => $bills,
            'paid' => OutsideBill::paidMap($bills->pluck('press_name')->unique()->values()->all()),
            'board' => $kind === OutsideBill::OfficeWork ? OutsideBill::boardStock() : collect(),
            'nextNo' => (int) OutsideBill::query()->where('kind', $kind)->max('bill_no') + 1,
            'presses' => OutsideBill::pressNames(),
            'unbilledRims' => OutsideBill::unbilledRims(),
            'books' => $this->books($kind),
            'formNumbers' => PressReturn::query()->whereNotNull('form_numbers')->distinct()->orderBy('form_numbers')->pluck('form_numbers')
                ->merge(OutsideBill::query()->whereNotNull('form_numbers')->distinct()->pluck('form_numbers'))->unique()->values(),
            'colours' => collect(OutsideBill::Colours)->merge(OutsideBill::query()->whereNotNull('colour')->distinct()->pluck('colour'))
                ->unique(fn (string $c) => mb_strtolower(trim($c)))->values(),
        ]);
    }

    /**
     * Book names to offer, each with its formas when known (from Books & formats, or an earlier bill).
     *
     * @return Collection<string, float|null>
     */
    private function books(string $kind): Collection
    {
        $formats = BookFormat::query()->with('book')->get()->filter(fn (BookFormat $f) => $f->book !== null)
            ->mapWithKeys(fn (BookFormat $f) => [trim($f->book->name.(filled($f->name) ? ' — '.$f->name : '')) => (float) $f->forms]);
        $earlier = OutsideBill::query()->where('kind', $kind)->latest('id')->get(['book_name', 'forms'])
            ->mapWithKeys(fn (OutsideBill $b) => [$b->book_name => $b->forms !== null ? (float) $b->forms : null]);
        $names = Book::query()->active()->orderBy('name')->pluck('name')
            ->merge(PressReturn::query()->whereNotNull('book_name')->distinct()->pluck('book_name'))
            ->mapWithKeys(fn (string $n) => [$n => null]);

        return ($kind === OutsideBill::Printing ? $names->merge($earlier) : $formats->merge($earlier)->union($names))
            ->sortKeys()->map(fn ($v) => $v);
    }
}
