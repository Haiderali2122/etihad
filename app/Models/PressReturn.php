<?php

namespace App\Models;

use App\Enums\ApprovalStatus;
use App\Enums\PaperIssueKind;
use App\Enums\PrintColour;
use App\Models\Concerns\RecordsDeletion;
use Database\Factories\PressReturnFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Printed rims an outside press sent back for one book and its forms. Their printing used the rims returned plus
 * the waste of the colour ticked, if any (four colour 3%, single colour 2%); what is left of the paper given is still
 * with the press, and below nothing the press owes it.
 * It may have a line in Younus ka khata for loading the rims back.
 */
#[Fillable(['press_name', 'returned_on', 'book_name', 'form_numbers', 'rims', 'colour', 'waste_percent', 'waste_rims', 'rim_loading_id', 'note', 'created_by'])]
class PressReturn extends Model
{
    /** @use HasFactory<PressReturnFactory> */
    use HasFactory, RecordsDeletion;

    protected function casts(): array
    {
        return [
            'returned_on' => 'date',
            'rims' => 'decimal:2',
            'colour' => PrintColour::class,
            'waste_percent' => 'decimal:2',
            'waste_rims' => 'decimal:2',
        ];
    }

    public static function wasteFor(float $rims, PrintColour $colour): float
    {
        return round($rims * $colour->wastePercent() / 100, 2);
    }

    /**
     * Rows for one press however its name was typed (spaces and capitals do not matter).
     */
    public function scopeForPress(Builder $query, string $press): void
    {
        $query->whereRaw('LOWER(TRIM(press_name)) = ?', [self::key($press)]);
    }

    /**
     * Paper sent to one outside press, leaving out entries the owner sent back.
     *
     * @return Builder<PaperIssue>
     */
    public static function issuesTo(string $press): Builder
    {
        return PaperIssue::query()->where('kind', PaperIssueKind::Outsource)
            ->whereRaw('LOWER(TRIM(issued_to)) = ?', [self::key($press)])
            ->where('status', '!=', ApprovalStatus::Rejected);
    }

    public static function key(string $press): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $press)));
    }

    /**
     * @return BelongsTo<RimLoading, $this>
     */
    public function rimLoading(): BelongsTo
    {
        return $this->belongsTo(RimLoading::class);
    }

    public function deletionBlocker(): ?string
    {
        return $this->rimLoading?->isPaid() ? __('Its loading in Younus ka khata is already paid.') : null;
    }

    protected static function booted(): void
    {
        // The loading written for this return goes with it.
        static::deleted(fn (self $return) => $return->rimLoading?->delete());
    }

    public function deletionLabel(): string
    {
        return __('Rims returned').' — '.rtrim(rtrim(number_format((float) $this->rims, 2), '0'), '.').' '.__('rims').', '.$this->press_name.', '.$this->returned_on?->format('j M Y');
    }
}
