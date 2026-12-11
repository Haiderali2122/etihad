<?php

namespace App\Models;

use App\Models\Concerns\RecordsCashOut;
use App\Models\Concerns\RecordsDeletion;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * Money given to an inventory supplier from their page: a payment toward their bills or an advance. Either way it
 * clears their oldest unpaid purchase bills first; anything more is kept as an advance and the next bills use it
 * up. It comes off the manager's cash once, for the whole amount.
 */
#[Fillable(['party_id', 'kind', 'paid_on', 'amount', 'note', 'created_by'])]
class SupplierPayment extends Model
{
    use RecordsCashOut, RecordsDeletion;

    public const Payment = 'payment';

    public const Advance = 'advance';

    protected function casts(): array
    {
        return [
            'paid_on' => 'date',
            'amount' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        // Removed by mistake: the bills it paid are unpaid again (or use another advance the supplier has).
        static::deleting(fn (self $payment) => $payment->billPayments()->get()->each->delete());
        static::deleted(fn (self $payment) => static::applyFor((int) $payment->party_id));
    }

    /**
     * @return BelongsTo<Party, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'party_id');
    }

    /**
     * The parts of it used on purchase bills.
     *
     * @return HasMany<BillPayment, $this>
     */
    public function billPayments(): HasMany
    {
        return $this->hasMany(BillPayment::class);
    }

    public function isAdvance(): bool
    {
        return $this->kind === self::Advance;
    }

    public function used(): int
    {
        return (int) $this->billPayments()->sum('amount');
    }

    /**
     * What is still kept as an advance.
     */
    public function left(): int
    {
        return max(0, (int) $this->amount - $this->used());
    }

    /**
     * Everything the supplier is owed on purchase bills (not sent back).
     */
    public static function owedTo(int $partyId): int
    {
        return (int) Purchase::query()->notRejected()->where('party_id', $partyId)->sum(DB::raw('amount - paid_amount'));
    }

    /**
     * Money given to the supplier and not used on a bill yet.
     */
    public static function advanceWith(int $partyId): int
    {
        return (int) static::query()->where('party_id', $partyId)->sum('amount')
            - (int) BillPayment::query()->whereIn('supplier_payment_id', static::query()->select('id')->where('party_id', $partyId))->sum('amount');
    }

    /**
     * Uses the supplier's money (oldest first) on their unpaid purchase bills (oldest first). Run after money is
     * given, a bill is added, or either is deleted. Bills in $first are paid before the older ones (money paid
     * along with a new bill goes on that bill).
     *
     * @param  list<int>  $first
     */
    public static function applyFor(int $partyId, array $first = []): void
    {
        DB::transaction(function () use ($partyId, $first): void {
            $payments = static::query()->where('party_id', $partyId)->orderBy('paid_on')->orderBy('id')->get()
                ->filter(fn (self $p) => $p->left() > 0);
            if ($payments->isEmpty()) {
                return;
            }
            $bills = Purchase::query()->notRejected()->where('party_id', $partyId)->whereColumn('paid_amount', '<', 'amount')
                ->orderBy('purchased_on')->orderBy('id')->get()
                ->sortBy(fn (Purchase $bill) => in_array($bill->id, $first, true) ? 0 : 1)->values();
            foreach ($payments as $payment) {
                $left = $payment->left();
                foreach ($bills as $bill) {
                    if ($left <= 0) {
                        break;
                    }
                    $part = min($left, $bill->unpaid());
                    if ($part <= 0) {
                        continue;
                    }
                    // Dated when both the money and the bill were there.
                    $later = $bill->purchased_on->greaterThan($payment->paid_on);
                    $bill->payments()->create([
                        'supplier_payment_id' => $payment->id, 'paid_on' => ($later ? $bill->purchased_on : $payment->paid_on)->toDateString(), 'amount' => $part,
                        'note' => $later ? __('From advance of :date', ['date' => $payment->paid_on->format('j M')]) : null,
                        'created_by' => $payment->created_by,
                    ]);
                    $bill->refresh();
                    $left -= $part;
                }
            }
        });
    }

    public function cashOut(): ?array
    {
        return [
            'amount' => (int) $this->amount,
            'date' => $this->paid_on,
            'paid_to' => (string) $this->supplier?->name,
            'reason' => trim(($this->isAdvance() ? 'Supplier advance' : 'Supplier payment').($this->note ? ', '.$this->note : '')),
            'head' => 'Purchases',
        ];
    }

    public function cashOutUrl(): string
    {
        return route('suppliers.show', $this->party_id);
    }

    public function cashOutSource(): string
    {
        return $this->isAdvance() ? __('Supplier advance') : __('Supplier payment');
    }

    /**
     * Comes off the manager's cash, whoever enters it.
     */
    protected function cashOutPayer(): ?int
    {
        return $this->managerWithCash();
    }

    public function deletionKind(): string
    {
        return $this->cashOutSource();
    }

    public function deletionLabel(): string
    {
        return ($this->supplier?->name ?? '').' Rs '.number_format($this->amount).', '.$this->paid_on?->format('j M Y');
    }
}
