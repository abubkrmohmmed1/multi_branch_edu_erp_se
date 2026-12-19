@extends('admin.layout')

@section('title', 'بيانات التواصل على الفواتير')

@section('content')
<div class="page-head">
    <div>
        <h1>بيانات التواصل على الفواتير</h1>
        <p>تظهر هذه البيانات في أسفل نسخ الفواتير التي يطبعها الموظفون وأولياء الأمور.</p>
    </div>
    <a href="/admin/institution" class="btn btn-outline">الرجوع إلى المؤسسة</a>
</div>

<div class="card" style="max-width:760px;">
    <form method="GET" action="{{ route('admin.invoice-print-contact', absolute: false) }}" style="margin-bottom:18px;">
        <div class="field">
            <label for="print-profile">اختر المدرسة أو الفرع</label>
            <select id="print-profile" name="print_branch_id">
                @if($isGlobal)
                    <option value="" @selected($printBranchId === null)>بيانات المدرسة الافتراضية</option>
                @endif
                @foreach($switcherBranches as $branch)
                    <option value="{{ $branch->id }}" @selected((int) $branch->id === $printBranchId)>{{ $branch->name }}</option>
                @endforeach
            </select>
        </div>
        <button type="submit" class="btn btn-outline" style="margin-top:8px;">عرض البيانات</button>
    </form>

    <h2 class="card-title">{{ $printBranchId === null ? 'بيانات المدرسة الافتراضية' : $switcherBranches->firstWhere('id', $printBranchId)?->name }}</h2>
    @if($printBranchId !== null)
        <p>إذا تركت خانة فارغة، تظهر بيانات المدرسة في مكانها إن كانت مسجلة.</p>
    @endif
    <form method="POST" action="{{ route('admin.invoice-print-contact.store', absolute: false) }}">
        @csrf
        <input type="hidden" name="print_branch_id" value="{{ $printBranchId }}" />
        <div class="field" style="margin-bottom:12px;">
            <label for="print-address">العنوان</label>
            <textarea id="print-address" name="address" rows="2" maxlength="255">{{ old('address', $profile['address']) }}</textarea>
        </div>
        <div class="field" style="margin-bottom:12px;">
            <label for="print-phones">أرقام الهاتف (حتى 4 أرقام، رقم في كل سطر)</label>
            <textarea id="print-phones" name="phones" dir="ltr" rows="4" maxlength="160">{{ old('phones', implode("\n", $profile['phones'])) }}</textarea>
        </div>
        <div class="field" style="margin-bottom:12px;">
            <label for="print-social">روابط التواصل الاجتماعي (اختياري، حتى 4 روابط، رابط في كل سطر)</label>
            <textarea id="print-social" name="social_links" dir="ltr" rows="4" maxlength="670" aria-describedby="print-social-hint" placeholder="www.example.com/school">{{ old('social_links', implode("\n", $profile['social_links'])) }}</textarea>
            <p id="print-social-hint">يمكنك لصق الرابط بدون HTTPS، ويضيفه النظام تلقائياً. الحد 160 حرفاً للرابط الكامل.</p>
        </div>
        <button type="submit" class="btn">حفظ بيانات الطباعة</button>
    </form>
</div>
@endsection
