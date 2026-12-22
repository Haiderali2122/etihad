<?php

namespace App\Models;

use App\Models\Concerns\RecordsCashOut;
use App\Models\Concerns\RecordsDeletion;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Money given to an outside press or office: paid on its bills (those it was paid with first, then the oldest)
 * or as an advance the next bills use up. It comes off the manager's cash.
 */
#[Fillable(['press_name', 'kind', 'paid_on', 'amount', 'bill_ids', 'note', 'created_by'])]
class OutsidePressPayment extends Model
{
    use RecordsCashOut, RecordsDeletion;

    public const Payment = 'payment';

    public const Advance = 'advance';

    protected function casts(): array
    {
        return [
            'paid_on' => 'date',
            'amount' => 'integer',
            'bill_ids' => 'array',
        ];
    }

    /**
     * @param  Builder<OutsidePressPayment>  $query
     */
    public function scopeForPress(Builder $query, string $press): void
    {
        $query->whereRaw('LOWER(TRIM(press_name)) = ?', [PressReturn::key($press)]);
    }

    public function isAdvance(): bool
    {
        return $this->kind === self::Advance;
    }

    public function cashOut(): ?array
    {
        return [
            'amount' => (int) $this->amount,
            'date' => $this->paid_on,
            'paid_to' => (string) $this->press_name,
            'reason' => trim(($this->isAdvance() ? 'Outside press advance' : 'Outside press payment').($this->note ? ', '.$this->note : '')),
            'head' => 'Outside printing',
        ];
    }

    public function cashOutUrl(): string
    {
        return route('paper-presses.show', ['press' => $this->press_name]);
    }

    public function cashOutSource(): string
    {
        return $this->isAdvance() ? __('Outside press advance') : __('Outside press payment');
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
        return $this->press_name.' Rs '.number_format($this->amount).', '.$this->paid_on?->format('j M Y');
    }
}
