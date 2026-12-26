<?php

namespace App\Models;

use App\Enums\ApprovalStatus;
use App\Enums\ContractorJobKind;
use App\Enums\PaperIssueKind;
use App\Enums\PrintMode;
use App\Enums\RimMove;
use App\Enums\WorkOrderStage;
use App\Models\Concerns\RecordsDeletion;
use App\Models\Concerns\RequiresApproval;
use App\Support\PaperStock;
use App\Support\PressMath;
use Database\Factories\WorkOrderFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A book order through the press: printed in-house or outsourced, then folded, bound and loaded.
 * Its paper leaves stock when the owner approves it.
 */
#[Fillable(['number', 'ordered_on', 'book_format_id', 'copies', 'forms', 'wastage_percent', 'rims_needed', 'paper_type_id', 'party_id', 'mode', 'machine_id', 'press_id', 'printing_rate', 'buyer_id', 'due_on', 'stage', 'note', 'created_by'])]
class WorkOrder extends Model
{
    /** @use HasFactory<WorkOrderFactory> */
    use HasFactory, RecordsDeletion, RequiresApproval;

    protected function casts(): array
    {
        return [
            'ordered_on' => 'date',
            'due_on' => 'date',
            'printed_on' => 'date',
            'printed_copies' => 'integer',
            'copies' => 'integer',
            'forms' => 'decimal:3',
            'wastage_percent' => 'decimal:2',
            'rims_needed' => 'integer',
            'printing_rate' => 'decimal:2',
            'mode' => PrintMode::class,
            'stage' => WorkOrderStage::class,
        ];
    }

    /**
     * Saved work orders are approved at once (they do not wait for the owner); the paper is issued and printing starts.
     */
    protected static function booted(): void
    {
        $start = function (self $order): void {
            if ($order->status === ApprovalStatus::Approved && ! $order->paper_issue_id) {
                $order->issuePaperAndStart();
            }
        };

        // Work orders do not wait for the owner: saved is approved, so the paper is issued straight away.
        static::creating(function (self $order): void {
            $order->status = ApprovalStatus::Approved;
            $order->reviewed_by ??= $order->created_by;
            $order->reviewed_at ??= now();
        });
        static::created($start);
        static::updated($start);
    }

    public static function nextNumber(): string
    {
        $last = static::query()->where('number', 'like', 'WO-%')->orderByDesc('id')->value('number');

        return 'WO-'.($last ? (int) substr($last, 3) + 1 : 1001);
    }

    /**
     * @return array{base: int, needed: int}
     */
    public static function rims(float $forms, int $copies, float $wastagePercent, int $sheetsPerUnit = 500): array
    {
        return [
            'base' => PressMath::rimsFor($forms, $copies, 0, $sheetsPerUnit),
            'needed' => PressMath::rimsFor($forms, $copies, $wastagePercent, $sheetsPerUnit),
        ];
    }

    /**
     * Set before saving a new order whose paper falls short: [paper type id, party id] of the stock that covers the
     * rest. Not stored on the order; the shortage is kept as a PaperLoan.
     *
     * @var array{0: int, 1: int}|null
     */
    public ?array $shortageStock = null;

    public function issuePaperAndStart(): void
    {
        // Paper (and Younus's line for carrying it) is issued once per order.
        if ($this->paper_issue_id) {
            return;
        }
        $available = app(PaperStock::class)->available((int) $this->paper_type_id, (int) $this->party_id);
        $short = $this->shortageStock ? max(0, (int) $this->rims_needed - $available) : 0;

        // The order itself was approved, so its paper issue is too.
        $issue = (new PaperIssue)->forceFill([
            'status' => ApprovalStatus::Approved,
            'reviewed_by' => $this->reviewed_by,
            'reviewed_at' => $this->reviewed_at ?? now(),
            'issued_on' => now()->toDateString(),
            'kind' => $this->mode === PrintMode::Outsource ? PaperIssueKind::Outsource : PaperIssueKind::InHouse,
            'party_id' => $this->party_id,
            'paper_type_id' => $this->paper_type_id,
            'quantity' => $short > 0 ? $available : $this->rims_needed,
            'reference' => $this->number,
            'book_format_id' => $this->book_format_id,
            'book_name' => $this->bookName(),
            'copies' => $this->copies,
            'issued_to' => $this->printedAt(),
            'machine_id' => $this->mode === PrintMode::InHouse ? $this->machine_id : null,
            'wastage_percent' => $this->wastage_percent,
            'created_by' => $this->reviewed_by ?? $this->created_by,
        ]);
        if ($short === 0 || $available > 0) {
            $issue->save();
        }

        if ($short > 0) {
            // The rest from the picked stock; the order's party owes those rims until it pays them back.
            [$coverType, $coverParty] = $this->shortageStock;
            $cover = $issue->replicate()->forceFill([
                'party_id' => $coverParty, 'paper_type_id' => $coverType, 'quantity' => $short,
                'note' => __('Shortage of :n rims for :party', ['n' => $short, 'party' => $this->party?->name]),
            ]);
            $cover->save();
            PaperLoan::create([
                'borrowed_on' => now()->toDateString(), 'paper_type_id' => $coverType, 'rims' => $short,
                'borrower_party_id' => $this->party_id, 'lender_party_id' => $coverParty,
                'paper_issue_id' => $issue->exists ? $issue->id : $cover->id, 'cover_issue_id' => $cover->id,
                'note' => $this->number, 'created_by' => $this->created_by,
            ]);
            $issue = $issue->exists ? $issue : $cover;
        }

        $this->forceFill(['paper_issue_id' => $issue->id, 'stage' => $this->stage === WorkOrderStage::Waiting || $this->stage === null ? WorkOrderStage::Printing : $this->stage])->saveQuietly();
    }

    /**
     * Stops the owner approving an order the godown can no longer cover.
     */
    public function approvalBlocker(): ?string
    {
        $available = app(PaperStock::class)->available($this->paper_type_id, $this->party_id);

        return $this->rims_needed > $available
            ? __('Only :n rims of this paper are in stock for :party; the order needs :need.', ['n' => number_format($available), 'party' => $this->party->name, 'need' => number_format($this->rims_needed)])
            : null;
    }

    public function bookName(): string
    {
        $format = $this->bookFormat;

        return $format->book->formats()->count() > 1 ? "{$format->book->name} — {$format->name}" : $format->book->name;
    }

    public function printedAt(): string
    {
        return $this->mode === PrintMode::Outsource
            ? ($this->press?->name ?? __('Outside press'))
            : __('Machine :code', ['code' => $this->machine?->code ?? '—']);
    }

    /**
     * Rims sent out less what came back unused: leftovers from the outside press, or rims returned
     * from the machine at the end of the shift.
     */
    public function rimsUsed(): int
    {
        return $this->rims_needed - (int) $this->outsideReceipts()->sum('leftover_rims') - (int) ($this->paperIssue?->returned_quantity ?? 0);
    }

    /**
     * Copies that came off the press: entered when in-house printing is finished, or received back from the outside press.
     */
    public function printedCopies(): int
    {
        return $this->mode === PrintMode::Outsource
            ? (int) $this->outsideReceipts()->sum('printed_copies')
            : (int) $this->printed_copies;
    }

    public function copiesLeftToLoad(): int
    {
        return max(0, $this->copies - (int) $this->dispatches()->sum('copies'));
    }

    /**
     * Books can be loaded from binding onwards, while copies are left.
     */
    public function canBeLoaded(): bool
    {
        return in_array($this->stage, Dispatch::orderStages(), true) && $this->copiesLeftToLoad() > 0;
    }

    /**
     * Why the order cannot move to its next stage yet, or null when it can. Each stage needs its own work recorded first:
     * printing needs the printed copies, the printed rims must be loaded to folding, folding and binding need
     * their contractor jobs given out and finished,
     * and dispatch happens only by loading the books.
     */
    public function advanceBlocker(): ?string
    {
        $jobsDone = function (ContractorJobKind $kind): ?string {
            $jobs = $this->contractorJobs()->where('kind', $kind)->get();

            return match (true) {
                $jobs->isEmpty() => __('Give the :work job to a contractor first.', ['work' => mb_strtolower($kind->label())]),
                $jobs->contains(fn (ContractorJob $job) => ! $job->isDone()) => __('Mark the :work job as done first.', ['work' => mb_strtolower($kind->label())]),
                default => null,
            };
        };

        return match ($this->stage) {
            WorkOrderStage::Waiting => __('Waiting for the owner\'s approval.'),
            WorkOrderStage::Printing => $this->mode === PrintMode::Outsource && $this->printedCopies() === 0
                ? __('Record the printed work received from the outside press first.')
                : null,
            WorkOrderStage::ToFolding => $this->rimLoadings()->whereIn('kind', [RimMove::ToFolding, RimMove::FromOutside])->doesntExist()
                ? __('Add the loading to folding on Younus ka khata first; saving it there moves the order on.')
                : null,
            WorkOrderStage::Folding => $jobsDone(ContractorJobKind::Folding),
            WorkOrderStage::Binding => $jobsDone(ContractorJobKind::Binding),
            WorkOrderStage::Ready => __('Load the books to dispatch them; the order closes once every copy is loaded.'),
            WorkOrderStage::Dispatched => __('This order is already dispatched.'),
        };
    }

    /**
     * Every order still in progress can be corrected; a dispatched or sent-back one cannot.
     */
    public function canBeEdited(): bool
    {
        return $this->stage !== WorkOrderStage::Dispatched && $this->status !== ApprovalStatus::Rejected;
    }

    /**
     * Why the order cannot go back a stage, or null when it can.
     */
    public function backBlocker(): ?string
    {
        return match (true) {
            ! $this->paper_issue_id || $this->stage->previous() === null => __('This order is at its first stage.'),
            $this->stage === WorkOrderStage::Dispatched && $this->copiesLeftToLoad() === 0 => __('Every copy is loaded. Delete a load from the dispatch list to open the order again.'),
            default => null,
        };
    }

    /**
     * What stays recorded when the order goes back a stage. Nothing is deleted; the work is kept and the order
     * moves on again from there.
     *
     * @return list<string>
     */
    public function backKeeps(): array
    {
        $jobs = fn (ContractorJobKind $kind) => $this->contractorJobs()->with('contractor')->where('kind', $kind)->get()
            ->map(fn (ContractorJob $job) => __(':work job of :name (Rs :n) stays recorded.', ['work' => $kind->label(), 'name' => $job->contractor?->name, 'n' => number_format($job->amount)]))->all();

        return match ($this->stage) {
            WorkOrderStage::ToFolding => $this->mode === PrintMode::InHouse
                ? array_values(array_filter([$this->printed_copies ? __(':n printed copies stay recorded; press Printing done again to move on.', ['n' => number_format($this->printed_copies)]) : null]))
                : $this->outsideReceipts()->get()->map(fn (OutsidePrintReceipt $r) => __(':n printed copies received on :date stay recorded.', ['n' => number_format($r->printed_copies), 'date' => $r->received_on->format('j M Y')]))->all(),
            WorkOrderStage::Folding => $this->rimLoadings()->whereIn('kind', [RimMove::ToFolding, RimMove::FromOutside])->get()
                ->map(fn (RimLoading $l) => __('Younus ka khata: :work, :rims rims, Rs :n stays in the khata.', ['work' => $l->workLabel(), 'rims' => InventoryItem::qty($l->rims), 'n' => number_format($l->amount)]))->all(),
            WorkOrderStage::Binding => $jobs(ContractorJobKind::Folding),
            WorkOrderStage::Ready => $jobs(ContractorJobKind::Binding),
            WorkOrderStage::Dispatched => [__(':n copies already loaded stay on the dispatch list.', ['n' => number_format((int) $this->dispatches()->sum('copies'))])],
            default => [],
        };
    }

    /**
     * @return BelongsTo<BookFormat, $this>
     */
    public function bookFormat(): BelongsTo
    {
        return $this->belongsTo(BookFormat::class);
    }

    /**
     * @return BelongsTo<PaperType, $this>
     */
    public function paperType(): BelongsTo
    {
        return $this->belongsTo(PaperType::class);
    }

    /**
     * Whose paper the order is printed on.
     *
     * @return BelongsTo<Party, $this>
     */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    /**
     * @return BelongsTo<Machine, $this>
     */
    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class);
    }

    /**
     * @return BelongsTo<Party, $this>
     */
    public function press(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'press_id');
    }

    /**
     * @return BelongsTo<Party, $this>
     */
    public function buyer(): BelongsTo
    {
        return $this->belongsTo(Party::class, 'buyer_id');
    }

    /**
     * Until printing is recorded (and nothing else is), an order entered by mistake can be deleted; its rims go back.
     */
    public function canBeDeleted(): bool
    {
        return in_array($this->stage, [WorkOrderStage::Waiting, WorkOrderStage::Printing], true)
            && ! $this->printed_copies
            && $this->outsideReceipts()->doesntExist()
            && $this->rimLoadings()->doesntExist()
            && $this->wasteEntries()->doesntExist()
            && $this->contractorJobs()->doesntExist()
            && $this->dispatches()->doesntExist();
    }

    /**
     * @return BelongsTo<PaperIssue, $this>
     */
    public function paperIssue(): BelongsTo
    {
        return $this->belongsTo(PaperIssue::class);
    }

    /**
     * @return HasMany<OutsidePrintReceipt, $this>
     */
    public function outsideReceipts(): HasMany
    {
        return $this->hasMany(OutsidePrintReceipt::class);
    }

    /**
     * @return HasMany<ContractorJob, $this>
     */
    public function contractorJobs(): HasMany
    {
        return $this->hasMany(ContractorJob::class);
    }

    /**
     * @return HasMany<PlateJob, $this>
     */
    public function plateJobs(): HasMany
    {
        return $this->hasMany(PlateJob::class);
    }

    /**
     * @return HasMany<Dispatch, $this>
     */
    public function dispatches(): HasMany
    {
        return $this->hasMany(Dispatch::class);
    }

    /**
     * @return HasMany<WasteEntry, $this>
     */
    public function wasteEntries(): HasMany
    {
        return $this->hasMany(WasteEntry::class);
    }

    public function resendUrl(): string
    {
        return route('work-orders.create');
    }

    public function approvalKind(): string
    {
        return __('Work order');
    }

    public function approvalTitle(): string
    {
        return "{$this->number} {$this->bookName()}";
    }

    public function approvalDetail(): string
    {
        return __(':copies copies, :forms forms, :rims rims to :where', [
            'copies' => number_format($this->copies), 'forms' => InventoryItem::qty($this->forms, 3),
            'rims' => number_format($this->rims_needed), 'where' => $this->printedAt(),
        ]);
    }

    public function approvalAmount(): ?int
    {
        return null;
    }

    public function approvalIcon(): string
    {
        return 'orders';
    }

    public function approvalUrl(): string
    {
        return route('work-orders.show', $this);
    }

    /**
     * Printed rims carried to folding (Younus ka khata).
     *
     * @return HasMany<RimLoading, $this>
     */
    public function rimLoadings(): HasMany
    {
        return $this->hasMany(RimLoading::class)->orderBy('loaded_on')->orderBy('id');
    }
}
