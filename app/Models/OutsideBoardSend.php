<?php

namespace App\Models;

use App\Models\Concerns\RecordsDeletion;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Books an outer office sent on to the board office: entered with its work bill, or on its own each time it sends more.
 */
#[Fillable(['press_name', 'book_name', 'sent_on', 'books', 'outside_bill_id', 'note', 'created_by'])]
class OutsideBoardSend extends Model
{
    use RecordsDeletion;

    protected function casts(): array
    {
        return [
            'sent_on' => 'date',
            'books' => 'integer',
        ];
    }

    /**
     * @param  Builder<OutsideBoardSend>  $query
     */
    public function scopeForPress(Builder $query, string $press): void
    {
        $query->whereRaw('LOWER(TRIM(press_name)) = ?', [PressReturn::key($press)]);
    }

    public function deletionKind(): string
    {
        return __('Books sent to board');
    }

    public function deletionLabel(): string
    {
        return $this->press_name.' · '.$this->book_name.' · '.number_format($this->books).', '.$this->sent_on?->format('j M Y');
    }
}
