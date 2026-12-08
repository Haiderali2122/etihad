<?php

namespace App\Support;

use App\Http\Controllers\RecordDetailController;
use App\Models\Employee;
use App\Models\InventoryItem;
use App\Models\Machine;
use App\Models\PayrollLine;
use App\Models\WorkOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * The records behind one stat card, shown read-only on the details page: a title, who may see it, the rows and
 * their columns, and the figures the card adds up to.
 */
final class StatDetail
{
    /**
     * @param  Builder<Model>|Collection<int, mixed>  $rows
     * @param  list<array{0: string, 1: \Closure(mixed): mixed, 2?: 'text'|'money'|'num'|'date'|'qty'}>  $columns
     * @param  array<string, string>  $totals  label => figure, as on the card
     */
    public function __construct(
        public string $title,
        public string $ability,
        public Builder|Collection $rows,
        public array $columns,
        public ?string $subtitle = null,
        public array $totals = [],
        public ?string $back = null,
    ) {}

    /**
     * Where a row opens: the record's own read-only page, or the page of the person, order, item or machine it is.
     * A row is a model, or an array carrying its record under 'model'.
     */
    public function linkFor(mixed $row): ?string
    {
        $record = $row instanceof Model ? $row : (is_array($row) && ($row['model'] ?? null) instanceof Model ? $row['model'] : null);
        if ($record instanceof PayrollLine) {
            $record = $record->employee;
        }
        if ($record === null) {
            return null;
        }

        foreach (RecordDetailController::Types as $type => [$class, $permission]) {
            if ($record::class === $class) {
                return Gate::allows($permission) ? route('records.show', [$type, $record->getKey()]) : null;
            }
        }

        return match (true) {
            $record instanceof Employee => Gate::allows('staff.view') ? route('employees.show', $record) : null,
            $record instanceof WorkOrder => Gate::allows('orders.view') ? route('work-orders.show', $record) : null,
            $record instanceof InventoryItem => Gate::allows('purchases.view') ? route('inventory-items.show', $record) : null,
            $record instanceof Machine => Gate::allows('machines.view') ? route('machines.show', $record) : null,
            default => null,
        };
    }

    /**
     * One cell as it is shown on the page.
     */
    public static function format(mixed $value, string $type = 'text'): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        return match ($type) {
            'money' => 'Rs '.number_format((float) $value),
            'num' => number_format((float) $value),
            'qty' => InventoryItem::qty((float) $value),
            'date' => $value instanceof \DateTimeInterface ? $value->format('j M Y') : Carbon::parse($value)->format('j M Y'),
            default => (string) $value,
        };
    }

    /**
     * Whether every word searched for is somewhere in the row as shown (amounts also match without "Rs" or commas).
     */
    public function matches(mixed $row, string $search): bool
    {
        $text = Str::lower(collect($this->columns)->map(function (array $column) use ($row): string {
            $shown = self::format(($column[1])($row), $column[2] ?? 'text');

            return $shown.' '.str_replace(',', '', $shown);
        })->join(' | '));

        return collect(preg_split('/\s+/', Str::lower(trim($search))) ?: [])->filter()
            ->every(fn (string $word) => str_contains($text, str_replace(',', '', $word)) || str_contains($text, $word));
    }
}
