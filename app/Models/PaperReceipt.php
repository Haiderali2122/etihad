<?php

namespace App\Models;

use App\Enums\ApprovalStatus;
use App\Enums\RimMove;
use App\Models\Concerns\RecordsCashOut;
use App\Models\Concerns\RecordsDeletion;
use App\Models\Concerns\RequiresApproval;
use App\Support\PaperStock;
use Database\Factories\PaperReceiptFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One truck of paper unloaded at the godown, recorded from the numbered receipt slip.
 */
#[Fillable(['slip_no', 'received_at', 'party_id', 'paper_type_id', 'quantity', 'truck_no', 'truck_rent', 'labour_rate', 'costs_paid_by', 'godown_id', 'received_by', 'note', 'attachment', 'created_by'])]
class PaperReceipt extends Model
{
    /** @use HasFactory<PaperReceiptFactory> */
    use HasFactory, RecordsCashOut, RecordsDeletion, RequiresApproval;

    protected function casts(): array
    {
        return [
            'received_at' => 'datetime',
            'quantity' => 'integer',
            'truck_rent' => 'integer',
            'labour_rate' => 'decimal:2',
        ];
    }

    public const TruckRent = 'Truck rent';

    /** The truck's rent and labour are paid by the manager off his cash. */
    public const PaidByManager = 'manager';

    /** The truck's rent and labour are bills in Younus ka khata. */
    public const PaidByKhata = 'khata';

    protected static function booted(): void
    {
        // A truck taken off the list takes its unpaid rent and labour out of Younus ka khata too.
        static::deleting(function (self $receipt): void {
            if (! $receipt->isFromKhata()) {
                $receipt->rimLoadings()->whereNull('paid_on')->get()->each->delete();
            }
        });
    }

    /**
     * Rims Younus brought in, entered in his khata (the khata line made this slip).
     */
    public function isFromKhata(): bool
    {
        return str_starts_with((string) $this->slip_no, 'YK-');
    }

    /**
     * Lines in Younus ka khata for this truck: its rent and the labour for its rims.
     *
     * @return HasMany<RimLoading, $this>
     */
    public function rimLoadings(): HasMany
    {
        return $this->hasMany(RimLoading::class);
    }

    public function rentLine(): ?RimLoading
    {
        return $this->rimLoadings()->where('kind', RimMove::Other)->where('work_type', self::TruckRent)->first();
    }

    public function labourLine(): ?RimLoading
    {
        return $this->rimLoadings()->where('kind', RimMove::IntoGodown)->first();
    }

    public function labourAmount(): int
    {
        return $this->labour_rate === null ? 0 : RimLoading::price((float) $this->quantity, (float) $this->labour_rate);
    }

    /**
     * The truck's whole bill: its rent and the labour for its rims.
     */
    public function truckCosts(): int
    {
        return (int) $this->truck_rent + $this->labourAmount();
    }

    /**
     * Paid by the manager: the rent and labour come off his cash, less anything already paid in the khata.
     */
    public function cashOut(): ?array
    {
        if ($this->costs_paid_by !== self::PaidByManager || $this->isFromKhata()) {
            return null;
        }
        $paidInKhata = (int) $this->rimLoadings()->whereNotNull('paid_on')->sum('amount');

        return [
            'amount' => max(0, $this->truckCosts() - $paidInKhata),
            'date' => $this->received_at,
            'paid_to' => (string) ($this->truck_no ?: __('Truck')),
            'reason' => trim('Truck rent and labour, slip '.$this->slip_no.($this->truck_no ? ', '.$this->truck_no : '')),
            'head' => 'Truck rent and labour',
        ];
    }

    public function cashOutUrl(): string
    {
        return route('paper-receipts.show', $this);
    }

    public function cashOutSource(): string
    {
        return __('Truck rent and labour');
    }

    /**
     * Comes off the manager's cash, whoever enters it.
     */
    protected function cashOutPayer(): ?int
    {
        return $this->managerWithCash();
    }

    /**
     * @return BelongsTo<Party, $this>
     */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    /**
     * Where the truck was unloaded.
     *
     * @return BelongsTo<Godown, $this>
     */
    public function godown(): BelongsTo
    {
        return $this->belongsTo(Godown::class);
    }

    /**
     * @return BelongsTo<PaperType, $this>
     */
    public function paperType(): BelongsTo
    {
        return $this->belongsTo(PaperType::class);
    }

    /**
     * Stops the owner sending back a receipt whose paper has already been issued.
     */
    public function rejectionBlocker(): ?string
    {
        $available = app(PaperStock::class)->available($this->paper_type_id, $this->party_id);

        return $this->quantity > $available
            ? __('Paper from this slip has already been issued; reverse the issue first, then send the slip back.')
            : null;
    }

    public function resendUrl(): string
    {
        return route('paper-receipts.create');
    }

    public function resendInput(): array
    {
        return ['received_at' => $this->received_at->format('Y-m-d\TH:i')] + $this->baseResendInput();
    }

    /**
     * The corrected receipt keeps the slip number, so the sent-back one gives it up.
     */
    public function releaseForResend(): void
    {
        $this->forceFill(['slip_no' => $this->slip_no.' ('.__('sent back').' #'.$this->id.')'])->saveQuietly();
    }

    public function approvalKind(): string
    {
        return __('Paper receipt');
    }

    public function approvalTitle(): string
    {
        return __(':qty :unit :paper from :party', [
            'qty' => number_format($this->quantity),
            'unit' => __($this->paperType->unit),
            'paper' => $this->paperType->name,
            'party' => $this->party->name,
        ]);
    }

    public function approvalDetail(): string
    {
        return __('Slip :no, truck :truck, :store', ['no' => $this->slip_no, 'truck' => $this->truck_no ?: '—', 'store' => $this->godown?->localName() ?? '—']);
    }

    public function approvalAmount(): ?int
    {
        return null;
    }

    public function approvalIcon(): string
    {
        return 'truck';
    }

    public function approvalUrl(): string
    {
        return route('paper-receipts.show', $this);
    }

    /**
     * A slip whose rims have already gone out cannot be removed; the stock would go below zero.
     */
    public function deletionBlocker(): ?string
    {
        if (! $this->isFromKhata() && $this->rimLoadings()->whereNotNull('paid_on')->exists()) {
            return __('Its rent or labour is already paid in Younus ka khata.');
        }
        if ($this->status === ApprovalStatus::Rejected) {
            return null;
        }
        $available = app(PaperStock::class)->available($this->paper_type_id, $this->party_id);

        return $available < $this->quantity
            ? __('Rims from slip :no have already been issued (:n left in stock), so it cannot be deleted.', ['no' => $this->slip_no, 'n' => number_format($available)])
            : null;
    }

    public function deletionLabel(): string
    {
        return __('Slip').' '.$this->slip_no.' — '.number_format($this->quantity).' '.($this->paperType?->code ?? '').', '.($this->party?->name ?? '');
    }
}
