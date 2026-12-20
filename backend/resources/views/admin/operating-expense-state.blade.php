@php
    $label = match ($doc->state) {
        'draft' => 'مسودة', 'submitted' => 'بانتظار الاعتماد', 'discarded' => 'مسودة ملغاة', 'reversed' => 'معكوسة محاسبياً',
        'pending_bank' => 'بانتظار مطابقة البنك',
        'posted' => $doc->kind === 'voucher' || $paid === (int) $doc->total_cents ? 'مسدد' : ($paid > 0 ? 'مسدد جزئياً' : 'غير مسدد'),
    };
@endphp
<span class="pill {{ $label === 'مسدد' ? 'pill-green' : (in_array($doc->state, ['draft','submitted','pending_bank']) ? 'pill-gold' : '') }}">{{ $label }}</span>
@if($reserved > 0 && $doc->kind === 'bill')<span class="pill pill-gold">تسديد بنكي قيد المطابقة</span>@endif
