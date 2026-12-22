<?php

namespace App\Models;

use App\Enums\ApprovalStatus;
use App\Enums\PaperIssueKind;
use App\Models\Concerns\RecordsDeletion;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * One line of a bill from an outside press or office.
 *
 * - Printing: the rate is per colour, so a rim costs rate × colours (150 at four colour is 600 a rim), × rims.
 * - Outer office work: rate × formas is the price of 1,000 books, × the books in thousands; pinning, when ticked,
 *   adds its own rate per 1,000 books. The books an office made go on to the board office
 *   (OutsideBoardSend); what is not sent yet is still with the office.
 *
 * What is paid is worked out from the press's payments: money paid with a bill goes on that bill, the rest on the
 * oldest bills first; more than the bills is an advance the next bills use up.
 */
#[Fillable(['kind', 'bill_no', 'billed_on', 'press_name', 'book_name', 'form_numbers', 'colour', 'colours', 'rate', 'rims', 'forms', 'books', 'pinning_rate', 'amount', 'note', 'created_by'])]
class OutsideBill extends Model
{
    use RecordsDeletion;

    public const Printing = 'printing';

    public const OfficeWork = 'office_work';

    /** Colours offered on the printing bill; anything else can be typed. */
    public const Colours = ['Four colour', '2 colour', 'Single colour'];

    protected function casts(): array
    {
        return [
            'billed_on' => 'date',
            'bill_no' => 'integer',
            'colours' => 'integer',
            'rate' => 'decimal:2',
            'rims' => 'decimal:2',
            'forms' => 'decimal:3',
            'books' => 'decimal:3',
            'pinning_rate' => 'decimal:2',
            'amount' => 'integer',
        ];
    }

    public function isPrinting(): bool
    {
        return $this->kind === self::Printing;
    }

    /**
     * How many colours a typed colour means: a number in it ("2 colour"), or the word (four, single …); else 1.
     */
    public static function coloursIn(?string $colour): int
    {
        $text = mb_strtolower(trim((string) $colour));
        if (preg_match('/\d+/', $text, $m)) {
            return max(1, min(12, (int) $m[0]));
        }
        foreach (['single' => 1, 'one' => 1, 'two' => 2, 'double' => 2, 'three' => 3, 'four' => 4, 'five' => 5, 'six' => 6] as $word => $n) {
            if (str_contains($text, $word)) {
                return $n;
            }
        }

        return 1;
    }

    public static function printingAmount(float $rate, int $colours, float $rims): int
    {
        return (int) round($rate * $colours * $rims);
    }

    public static function officeAmount(float $forms, float $rate, float $books, ?float $pinningRate): int
    {
        return (int) round($forms * $rate * $books + (float) $pinningRate * $books);
    }

    public function ratePerRim(): float
    {
        return (float) $this->rate * max(1, (int) $this->colours);
    }

    /**
     * @param  Builder<OutsideBill>  $query
     */
    public function scopeForPress(Builder $query, string $press): void
    {
        $query->whereRaw('LOWER(TRIM(press_name)) = ?', [PressReturn::key($press)]);
    }

    /**
     * Names to offer: outside presses paper was sent to, then names typed on earlier bills and payments.
     *
     * @return Collection<int, string>
     */
    public static function pressNames(): Collection
    {
        return PaperIssue::query()->where('kind', PaperIssueKind::Outsource)->where('status', '!=', ApprovalStatus::Rejected)
            ->whereNotNull('issued_to')->distinct()->orderBy('issued_to')->pluck('issued_to')
            ->merge(static::query()->distinct()->orderBy('press_name')->pluck('press_name'))
            ->map(fn ($n) => trim((string) $n))->filter()
            ->unique(fn (string $n) => PressReturn::key($n))->values();
    }

    /**
     * A name already known is spelled as it was first written; anything else is kept as typed.
     */
    public static function pressName(string $typed): string
    {
        $typed = trim((string) preg_replace('/\s+/u', ' ', $typed));

        return static::pressNames()->first(fn (string $n) => PressReturn::key($n) === PressReturn::key($typed)) ?? $typed;
    }

    /**
     * What each bill has had paid, for the presses given (all when null), keyed by bill id.
     *
     * @param  list<string>|null  $presses
     * @return array<int, int>
     */
    public static function paidMap(?array $presses = null): array
    {
        $keys = $presses === null ? null : array_map(fn (string $p) => PressReturn::key($p), $presses);
        $inScope = fn (string $name) => $keys === null || in_array(PressReturn::key($name), $keys, true);

        $bills = static::query()->orderBy('billed_on')->orderBy('id')->get()->filter(fn (self $b) => $inScope($b->press_name))
            ->groupBy(fn (self $b) => PressReturn::key($b->press_name));
        $payments = OutsidePressPayment::query()->orderBy('paid_on')->orderBy('id')->get()->filter(fn (OutsidePressPayment $p) => $inScope($p->press_name))
            ->groupBy(fn (OutsidePressPayment $p) => PressReturn::key($p->press_name));

        $paid = [];
        foreach ($bills as $key => $list) {
            foreach ($list as $bill) {
                $paid[$bill->id] = 0;
            }
            foreach ($payments->get($key, collect()) as $payment) {
                $left = (int) $payment->amount;
                $first = array_map('intval', (array) $payment->bill_ids);
                $order = $list->sortBy(fn (self $b) => in_array($b->id, $first, true) ? 0 : 1)->values();
                foreach ($order as $bill) {
                    if ($left <= 0) {
                        break;
                    }
                    $part = min($left, $bill->amount - $paid[$bill->id]);
                    $paid[$bill->id] += max(0, $part);
                    $left -= max(0, $part);
                }
            }
        }

        return $paid;
    }

    /**
     * Bills less everything paid; below nothing it is money the press holds as advance.
     */
    public static function balanceOf(string $press): int
    {
        return (int) static::query()->forPress($press)->sum('amount')
            - (int) OutsidePressPayment::query()->forPress($press)->sum('amount');
    }

    /**
     * Printed rims a press sent back that are not on a printing bill yet, keyed by press name.
     *
     * @return array<string, float>
     */
    public static function unbilledRims(): array
    {
        $billed = static::query()->where('kind', self::Printing)->get(['press_name', 'rims'])
            ->groupBy(fn (self $b) => PressReturn::key($b->press_name))->map(fn (Collection $g) => (float) $g->sum('rims'));

        return PressReturn::query()->get(['press_name', 'rims'])->groupBy(fn (PressReturn $r) => PressReturn::key($r->press_name))
            ->mapWithKeys(fn (Collection $g, string $key) => [$g->first()->press_name => round(max(0, (float) $g->sum('rims') - (float) ($billed[$key] ?? 0)), 2)])
            ->all();
    }

    /**
     * For each outer office and book: books made on its work bills (thousands × 1,000), books sent to the board, and
     * what it still has. Offices are listed in name order, each with its books.
     *
     * @return Collection<int, array{office: string, made: int, sent: int, left: int, last: ?Carbon, books: Collection<int, array{book: string, made: int, sent: int, left: int, last: ?Carbon}>}>
     */
    public static function boardStock(?string $office = null): Collection
    {
        $bills = static::query()->where('kind', self::OfficeWork)->when($office !== null, fn ($q) => $q->forPress($office))->get();
        $sends = OutsideBoardSend::query()->when($office !== null, fn ($q) => $q->forPress($office))->orderByDesc('sent_on')->get();
        $key = fn (string $press, string $book) => PressReturn::key($press).'|'.mb_strtolower(trim($book));

        $rows = [];
        foreach ($bills as $b) {
            $k = $key($b->press_name, $b->book_name);
            $rows[$k] ??= ['office' => $b->press_name, 'book' => $b->book_name, 'made' => 0, 'sent' => 0, 'last' => null];
            $rows[$k]['made'] += (int) round((float) $b->books * 1000);
        }
        foreach ($sends as $s) {
            $k = $key($s->press_name, $s->book_name);
            $rows[$k] ??= ['office' => $s->press_name, 'book' => $s->book_name, 'made' => 0, 'sent' => 0, 'last' => null];
            $rows[$k]['sent'] += $s->books;
            $rows[$k]['last'] ??= $s->sent_on;
        }

        return collect($rows)->map(fn (array $r) => $r + ['left' => $r['made'] - $r['sent']])
            ->groupBy(fn (array $r) => PressReturn::key($r['office']))
            ->map(fn (Collection $books) => [
                'office' => $books->first()['office'],
                'made' => (int) $books->sum('made'), 'sent' => (int) $books->sum('sent'), 'left' => (int) $books->sum('left'),
                'last' => $books->pluck('last')->filter()->max(),
                'books' => $books->map(fn (array $r) => collect($r)->except('office')->all())->sortBy('book')->values(),
            ])->sortBy('office')->values();
    }

    /**
     * Books of this outer office not sent to the board yet.
     */
    public static function boardLeft(string $office, string $book): int
    {
        $books = static::boardStock($office)->first()['books'] ?? collect();
        $row = $books->first(fn (array $r) => mb_strtolower(trim($r['book'])) === mb_strtolower(trim($book)));

        return (int) ($row['left'] ?? 0);
    }

    public function deletionKind(): string
    {
        return $this->isPrinting() ? __('Outside press printing bill') : __('Outer office work bill');
    }

    public function deletionLabel(): string
    {
        return __('Bill :no', ['no' => $this->bill_no]).' · '.$this->press_name.' · '.$this->book_name.' · Rs '.number_format($this->amount);
    }
}
