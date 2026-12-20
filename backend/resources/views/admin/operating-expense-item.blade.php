<div class="expense-line">
    <div class="field"><label for="expense-item-{{ $key }}">اسم البند</label><input id="expense-item-{{ $key }}" name="items[{{ $key }}][description]" type="text" value="{{ $line['description'] ?? '' }}" maxlength="160" required></div>
    <div class="field"><label for="expense-quantity-{{ $key }}">الكمية</label><input id="expense-quantity-{{ $key }}" name="items[{{ $key }}][quantity]" type="number" value="{{ $line['quantity'] ?? 1 }}" min="1" max="999" required></div>
    <div class="field"><label for="expense-unit-{{ $key }}">سعر الوحدة</label><input id="expense-unit-{{ $key }}" name="items[{{ $key }}][unit_amount]" type="text" dir="ltr" inputmode="decimal" value="{{ $line['unit_amount'] ?? '' }}" maxlength="13" required></div>
    <button type="button" class="btn btn-outline btn-sm remove-expense-item">حذف البند</button>
</div>
