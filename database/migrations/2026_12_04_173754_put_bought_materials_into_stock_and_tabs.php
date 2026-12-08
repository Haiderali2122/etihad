<?php

use App\Models\InventoryCategory;
use App\Models\MaterialBillItem;
use Illuminate\Database\Migrations\Migration;

/**
 * Everything bought goes into stock as soon as it is bought, paid or not: bill lines of every material (Diesel
 * included, Raddi excepted since it is sold) are put on their stock item. Every category with something in it gets
 * its own tab in Inventory, like Ink, Glue, Diesel and Raddi.
 */
return new class extends Migration
{
    public function up(): void
    {
        InventoryCategory::query()->where('is_active', true)->where('tracks_stock', true)->where('show_as_tab', false)
            ->whereHas('items')->update(['show_as_tab' => true]);

        MaterialBillItem::query()->whereNull('inventory_item_id')->with('bill.category')->get()
            ->each(function (MaterialBillItem $line): void {
                $category = $line->bill?->category;
                if (! $category || ! $category->addsStock()) {
                    return;
                }
                $line->forceFill(['inventory_item_id' => $category->stockItemNamed(trim((string) $line->description) ?: $category->name)->getKey()])->saveQuietly();
            });
    }

    public function down(): void
    {
        //
    }
};
