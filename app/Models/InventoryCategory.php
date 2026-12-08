<?php

namespace App\Models;

use App\Models\Concerns\RecordsDeletion;
use Database\Factories\InventoryCategoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A group of inventory items, e.g. Ink, Plates, Glue.
 * Categories that don't track stock (paper) only record bills; their stock lives elsewhere.
 */
#[Fillable(['name', 'name_ur', 'tracks_stock', 'for_machines', 'show_as_tab', 'is_active'])]
class InventoryCategory extends Model
{
    /** @use HasFactory<InventoryCategoryFactory> */
    use HasFactory, RecordsDeletion;

    protected function casts(): array
    {
        return [
            'tracks_stock' => 'boolean',
            'for_machines' => 'boolean',
            'show_as_tab' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * @return HasMany<InventoryItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(InventoryItem::class);
    }

    /**
     * The unit new items in this category start with: litres for Diesel, otherwise kg.
     */
    public function defaultUnit(): string
    {
        return mb_strtolower(trim($this->name)) === 'diesel' ? 'litre' : 'kg';
    }

    /**
     * Every material tab (except Raddi, which is sold) is bought on bills: quantity × price, paid later in parts.
     */
    public function usesQuantity(): bool
    {
        return ! $this->isSale();
    }

    /**
     * Diesel, Glue, Ink and Raddi hold several items each: they have a link in the sidebar and a tab for the whole
     * category. In every other category each item is its own tab on the Inventory page.
     */
    public const InSidebar = ['diesel', 'glue', 'ink', 'raddi'];

    public function scopeInSidebar(Builder $query): void
    {
        $query->whereRaw('LOWER(TRIM(name)) IN (?, ?, ?, ?)', self::InSidebar);
    }

    public function scopeNotInSidebar(Builder $query): void
    {
        $query->whereRaw('LOWER(TRIM(name)) NOT IN (?, ?, ?, ?)', self::InSidebar);
    }

    public function isInSidebar(): bool
    {
        return in_array(mb_strtolower(trim($this->name)), self::InSidebar, true);
    }

    /**
     * The Inventory tab something bought in this category shows on: the category's own tab for Diesel, Glue, Ink and
     * Raddi, otherwise the item's tab.
     */
    public function tabFor(?InventoryItem $item): string
    {
        return $this->isInSidebar() || ! $item ? 'material-'.$this->id : 'item-'.$item->id;
    }

    /**
     * Ink and glue bills name their supplier.
     */
    public function needsSupplier(): bool
    {
        return in_array(mb_strtolower(trim($this->name)), ['glue', 'ink'], true);
    }

    /**
     * Whatever is bought goes into stock as soon as it is bought, paid or not. Raddi is sold, not bought.
     */
    public function addsStock(): bool
    {
        return ! $this->isSale();
    }

    /**
     * The stock item with this name in the category, made (or switched back on) the first time it is bought.
     */
    public function stockItemNamed(string $name): InventoryItem
    {
        $item = $this->items()->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower(trim($name))])->first()
            ?? $this->items()->create(['name' => trim($name), 'unit' => $this->defaultUnit(), 'is_active' => true]);
        if (! $item->is_active) {
            $item->update(['is_active' => true]);
        }

        return $item;
    }

    /**
     * Raddi is sold, not bought: its tab records sales (money in) instead of expenses.
     */
    public function isSale(): bool
    {
        return mb_strtolower(trim($this->name)) === 'raddi';
    }

    public function localName(): string
    {
        return app()->getLocale() === 'ur' && $this->name_ur ? $this->name_ur : $this->name;
    }
}
