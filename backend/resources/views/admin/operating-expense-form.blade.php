@extends('admin.layout')
@section('title', $kind === 'bill' ? 'مسودة فاتورة مورد' : 'مسودة سند صرف مباشر')
@section('content')
@include('admin.operating-expense-style')
@php
    use App\Services\Accounting\PaymentAmount;
    $fields = old('items', $items->map(fn ($item) => ['description' => $item->description, 'quantity' => $item->quantity, 'unit_amount' => PaymentAmount::decimal((int) $item->unit_cents)])->all());
    if ($fields === []) $fields = [['description' => '', 'quantity' => 1, 'unit_amount' => '']];
@endphp
<div class="section-tag">الموردون والمنصرفات / تسجيل</div>
<div class="page-head"><div><h1>{{ $kind === 'bill' ? 'مسودة فاتورة مورد' : 'مسودة سند صرف مباشر' }}</h1><p>{{ $kind === 'bill' ? 'الفاتورة المعتمدة تثبت المبلغ المستحق للمورد، ولا تعني أنه تم تسديده.' : 'لسند صرف تم فعلاً خارج النظام ولم يسبق تسجيله أو إثباته بفاتورة مورد.' }}</p></div><a class="btn btn-outline" href="{{ route('admin.expenses.index') }}">العودة إلى السجل</a></div>
@if($vendors->isEmpty())
    <div class="card">أضف المورد أو المستفيد من سجل المنصرفات قبل تسجيل المستند.</div>
@else
<form class="card" method="POST" action="{{ $doc ? route('admin.expenses.update', $doc->id) : route('admin.expenses.create') }}" enctype="multipart/form-data">
    @csrf
    <h2 class="card-title">بيانات المستند <span class="pill pill-gold">{{ $branch->name }} · <bdi>{{ $branch->currency_code }}</bdi></span></h2>
    <input type="hidden" name="branch_id" value="{{ $branch->id }}"><input type="hidden" name="currency_code" value="{{ $branch->currency_code }}"><input type="hidden" name="kind" value="{{ $kind }}">
    @if($doc)<input type="hidden" name="revision" value="{{ $doc->revision }}">@else<input type="hidden" name="request_key" value="{{ old('request_key', (string) \Illuminate\Support\Str::uuid()) }}">@endif
    <div class="form-grid expense-fields">
        <div class="field"><label for="expense-vendor">المورد أو المستفيد</label><select id="expense-vendor" name="vendor_id" required><option value="">اختر المورد</option>
            @foreach($vendors as $vendor)<option value="{{ $vendor->id }}" @selected((int) old('vendor_id', $doc?->vendor_id) === (int) $vendor->id)>{{ $vendor->name }}</option>@endforeach
        </select></div>
        <div class="field"><label for="expense-source">مرجع الفاتورة أو المستند</label><input id="expense-source" type="text" name="source_ref" value="{{ old('source_ref', $doc?->source_ref) }}" maxlength="80" required></div>
        <div class="field"><label for="expense-category">تصنيف المصروف</label><input id="expense-category" type="text" name="category" value="{{ old('category', $doc?->category) }}" maxlength="100" placeholder="مثال: صيانة أو خدمات" required></div>
        <div class="field"><label for="expense-document-on">تاريخ المستند</label><input class="expense-input" id="expense-document-on" type="date" name="document_on" value="{{ old('document_on', $doc?->document_on) }}" max="{{ now()->toDateString() }}" required></div>
        <div class="field"><label for="expense-posting-on">{{ $kind === 'bill' ? 'تاريخ القيد' : 'تاريخ الصرف' }}</label><input class="expense-input" id="expense-posting-on" type="date" name="posting_on" value="{{ old('posting_on', $doc?->posting_on) }}" max="{{ now()->toDateString() }}" required></div>
        @if($kind === 'bill')
            <div class="field"><label for="expense-due-on">تاريخ الاستحقاق</label><input class="expense-input" id="expense-due-on" type="date" name="due_on" value="{{ old('due_on', $doc?->due_on) }}" required></div>
        @else
            <div class="field"><label for="expense-voucher-method">طريقة الصرف</label><select id="expense-voucher-method" name="voucher_channel" required><option value="">اختر الطريقة</option>
                <option value="cash" @selected(old('voucher_channel', $doc?->voucher_channel) === 'cash')>نقداً</option><option value="bank" @selected(old('voucher_channel', $doc?->voucher_channel) === 'bank')>تحويل بنكي</option></select></div>
            <div class="field"><label for="expense-voucher-ref">مرجع الصندوق أو التحويل</label><input id="expense-voucher-ref" type="text" name="voucher_payment_ref" value="{{ old('voucher_payment_ref', $doc?->voucher_payment_ref) }}" maxlength="80" required></div>
        @endif
        <div class="field expense-evidence-field"><label for="expense-proof">المستند المؤيد</label><input class="expense-input" id="expense-proof" type="file" name="evidence" accept="application/pdf,image/jpeg,image/png" aria-describedby="expense-proof-help">
            <small id="expense-proof-help">مطلوب قبل المراجعة، PDF أو صورة حتى 2 ميغابايت. {{ $doc?->evidence_id ? 'المرفق السابق محفوظ ما لم تختر بديلاً.' : '' }}</small></div>
    </div>
    <h2 class="card-title" style="margin-top:16px;">بنود المصروف</h2>
    <div id="expense-items" class="expense-items">
        @foreach($fields as $key => $line)
            @continue(!is_array($line))
            @include('admin.operating-expense-item', ['key' => $key, 'line' => $line])
        @endforeach
    </div>
    <template id="expense-item-template">@include('admin.operating-expense-item', ['key' => 'NEW_INDEX', 'line' => []])</template>
    <button type="button" id="expense-add-item" class="btn btn-outline btn-sm">إضافة بند</button>
    <label style="display:flex;gap:8px;align-items:flex-start;margin:14px 0;"><input type="checkbox" name="ordinary_operating" value="1" @checked(old('ordinary_operating', (bool) $doc)) required>
        <span>{{ $kind === 'voucher' ? 'تأكدت أن المبلغ صُرف بالفعل خارج النظام وأنه لم يُسجّل كفاتورة أو تسديد سابق.' : 'هذه فاتورة مصروف تشغيلي مثبتة، وليست مرتباً أو عهدة أو دفعة مقدّمة.' }}</span></label>
    <button type="submit" class="btn">حفظ المسودة</button>
</form>
<script>
    (() => {
        const items = document.getElementById('expense-items');
        const add = document.getElementById('expense-add-item');
        const template = document.getElementById('expense-item-template');
        let next = items.children.length + 20;
        const refresh = () => { add.disabled = items.children.length >= 12; items.querySelectorAll('.remove-expense-item').forEach(button => button.disabled = items.children.length < 2); };
        add.addEventListener('click', () => { if (items.children.length < 12) items.insertAdjacentHTML('beforeend', template.innerHTML.replaceAll('NEW_INDEX', String(next++))); refresh(); });
        items.addEventListener('click', event => { if (event.target.matches('.remove-expense-item') && items.children.length > 1) event.target.closest('.expense-line').remove(); refresh(); });
        refresh();
    })();
</script>
@endif
@endsection
