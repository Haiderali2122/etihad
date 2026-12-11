{{-- Inventory has two views: the items (stock, purchases, moved out, each item's tab) and the suppliers. --}}
<div class="tabs" role="tablist" style="margin-bottom:16px;max-width:420px">
    <a role="tab" aria-selected="{{ $on === 'items' ? 'true' : 'false' }}" @class(['tab', 'on' => $on === 'items']) style="text-decoration:none" href="{{ route('inventory.index') }}"><x-icon name="box" />{{ __('Items') }}</a>
    <a role="tab" aria-selected="{{ $on === 'suppliers' ? 'true' : 'false' }}" @class(['tab', 'on' => $on === 'suppliers']) style="text-decoration:none" href="{{ route('suppliers.index') }}"><x-icon name="users" />{{ __('Suppliers') }}</a>
</div>
