<?php

namespace App\Models\Concerns;

use App\Enums\RimMove;
use App\Models\RimLoading;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A truck's rent and the labour for its rims (a rate per rim), on paper received or issued. Both are paid one
 * way: by the manager off his cash (one Cash-out entry), or as two bills in Younus ka khata, paid there later.
 * The model keeps `truck_rent`, `labour_rate` and `costs_paid_by`.
 */
trait HasTruckCosts
{
    public const TruckRent = 'Truck rent';

    /** The truck's rent and labour are paid by the manager off his cash. */
    public const PaidByManager = 'manager';

    /** The truck's rent and labour are bills in Younus ka khata. */
    public const PaidByKhata = 'khata';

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
        return $this->rimLoadings()->where(fn ($q) => $q->whereNull('work_type')->orWhere('work_type', '!=', self::TruckRent))->first();
    }

    /**
     * The rims the labour is paid for.
     */
    public function labourRims(): float
    {
        return (float) $this->quantity;
    }

    public function labourAmount(): int
    {
        return $this->labour_rate === null ? 0 : RimLoading::price($this->labourRims(), (float) $this->labour_rate);
    }

    /**
     * The truck's whole bill: its rent and the labour for its rims.
     */
    public function truckCosts(): int
    {
        return (int) $this->truck_rent + $this->labourAmount();
    }

    public function truckCostsPaidInKhata(): bool
    {
        return $this->exists && $this->rimLoadings()->whereNotNull('paid_on')->exists();
    }

    /**
     * Paid by the manager: the rent and labour come off his cash, less anything already paid in the khata.
     *
     * @return array{amount: int, date: mixed, paid_to: string, reason: string, head: string}|null
     */
    protected function truckCashOut(mixed $on, string $reason, ?string $paidTo = null): ?array
    {
        if ($this->costs_paid_by !== self::PaidByManager) {
            return null;
        }

        return [
            'amount' => max(0, $this->truckCosts() - (int) $this->rimLoadings()->whereNotNull('paid_on')->sum('amount')),
            'date' => $on,
            'paid_to' => $paidTo ?: __('Truck'),
            'reason' => $reason,
            'head' => 'Truck rent and labour',
        ];
    }

    /**
     * Writes the rent and labour in Younus ka khata when it is to pay them: added, changed, or taken out again.
     * A line Younus has already been paid for stays as it is.
     */
    public function syncTruckKhata(string $details, string $on, RimMove $labourKind, ?int $by, ?string $labourWork = null): void
    {
        $toKhata = $this->costs_paid_by === self::PaidByKhata;
        $lines = [
            [$this->rentLine(), $toKhata && $this->truck_rent > 0, [
                'kind' => RimMove::Other, 'work_type' => self::TruckRent, 'rims' => 1, 'unit' => 'truck',
                'rate_per_rim' => (int) $this->truck_rent, 'amount' => (int) $this->truck_rent,
            ]],
            [$this->labourLine(), $toKhata && $this->labourAmount() > 0, [
                'kind' => $labourKind, 'work_type' => $labourWork, 'rims' => $this->labourRims(), 'unit' => 'rims',
                'rate_per_rim' => (float) $this->labour_rate, 'amount' => $this->labourAmount(),
            ]],
        ];
        foreach ($lines as [$line, $wanted, $fields]) {
            if ($line?->isPaid()) {
                continue;
            }
            if (! $wanted) {
                $line?->delete();

                continue;
            }
            $fields += ['details' => mb_substr($details, 0, 255), 'loaded_on' => $on, 'loaded_by' => 'Younus'];
            $line ? $line->update($fields) : $this->rimLoadings()->create($fields + ['created_by' => $by]);
        }
    }
}
