@extends('admin.layout')

@section('title', 'إدارة تصنيفات الإيرادات الأخرى')

@section('content')
<div class="section-tag">المالية / الإيرادات الأخرى / التصنيفات</div>
<div class="page-head">
    <div><h1>تصنيفات الإيرادات الأخرى</h1><p>قائمة واحدة للمؤسسة. أضف التصنيفات التي تحتاجها المدرسة، دون قائمة مفروضة مسبقاً.</p></div>
    <a class="btn btn-outline" href="{{ route('admin.other-revenue.index') }}">رجوع إلى سجل الإيرادات</a>
</div>
<section class="card" style="margin-bottom:14px;" aria-labelledby="add-category-title">
    <h2 class="card-title" id="add-category-title">إضافة تصنيف</h2>
    <form method="POST" action="{{ route('admin.other-revenue.categories.add') }}">
        @csrf
        <div class="form-grid" style="margin-bottom:12px;">
            <div class="field"><label for="revenue-category-name">اسم التصنيف</label>
                <input id="revenue-category-name" name="name" type="text" maxlength="100" value="{{ old('name') }}" required></div>
            <div class="field"><label for="revenue-category-type">مسار الاعتماد</label>
                <select id="revenue-category-type" name="revenue_type" aria-describedby="external-rule" required>
                    <option value="">اختر المسار</option>
                    <option value="ordinary" @selected(old('revenue_type') === 'ordinary')>إيراد عادي</option>
                    <option value="external" @selected(old('revenue_type') === 'external')>طرف خارجي</option>
                </select>
            </div>
        </div>
        <p id="external-rule" style="color:var(--text-muted);">طرف خارجي: يلزم مرجع المستند ونسخة منه، ويعتمد المسودة مسؤول مالي غير الشخص الذي أعدّها.</p>
        <button type="submit" class="btn">إضافة التصنيف</button>
    </form>
</section>
<section class="card finance-card" aria-labelledby="revenue-categories-title">
    <div class="finance-head">
        <div><h2 id="revenue-categories-title">تصنيفات المؤسسة</h2><p>يمكن إيقاف التصنيف للمسودات الجديدة أو إعادته. تبقى السندات والمسودات الموجودة على مسارها الأصلي.</p></div>
    </div>
    <table class="finance-table">
        <thead><tr><th scope="col">التصنيف</th><th scope="col">المسار</th><th scope="col">الحالة</th><th scope="col">الإجراء</th></tr></thead>
        <tbody>
            @forelse($categories as $category)
                <tr><td data-label="التصنيف" style="overflow-wrap:anywhere;"><bdi>{{ $category->name }}</bdi></td>
                    <td data-label="المسار">{{ $category->is_external ? 'طرف خارجي' : 'إيراد عادي' }}</td>
                    <td data-label="الحالة"><span class="pill {{ $category->is_active ? 'pill-green' : '' }}">{{ $category->is_active ? 'نشط' : 'موقوف للمسودات الجديدة' }}</span></td>
                    <td data-label="الإجراء"><form method="POST" action="{{ route('admin.other-revenue.categories.status', ['id' => $category->id]) }}">
                        @csrf
                        <input type="hidden" name="status" value="{{ $category->is_active ? 'archived' : 'active' }}">
                        <button type="submit" class="btn btn-outline btn-sm" aria-label="{{ ($category->is_active ? 'إيقاف ' : 'إعادة تفعيل ').$category->name }}">{{ $category->is_active ? 'إيقاف' : 'إعادة تفعيل' }}</button>
                    </form></td>
                </tr>
            @empty
                <tr><td colspan="4" style="padding:12px 18px;">لم تضف المؤسسة أي تصنيفات بعد.</td></tr>
            @endforelse
        </tbody>
    </table>
    @if($categories->previousPageUrl() || $categories->nextPageUrl())
        <nav class="action-row" style="padding:12px 18px;" aria-label="صفحات التصنيفات">
            @if($categories->previousPageUrl())<a class="btn btn-outline" href="{{ $categories->previousPageUrl() }}">السابق</a>@endif
            @if($categories->nextPageUrl())<a class="btn btn-outline" href="{{ $categories->nextPageUrl() }}">التالي</a>@endif
        </nav>
    @endif
</section>
@endsection
