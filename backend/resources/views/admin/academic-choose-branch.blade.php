@extends('admin.layout')
@section('title', 'اختيار الفرع للقيد والفصول')
@section('content')
    <div class="section-tag">الشؤون الأكاديمية / القيد والفصول</div>
    <div class="page-head overview-page-head"><h1>اختار الفرع للقيد والفصول</h1><p>اختار فرع قبل عرض السنوات والفصول أو فتح نموذج الإسناد.</p></div>
    <section class="work-section" aria-labelledby="branch-options">
        <h2 id="branch-options" class="section-heading">الأفرع النشطة</h2>
        <div class="work-grid work-grid-balanced">
            @forelse($academicBranches as $branch)
                <x-work-card :href="route('admin.academic', ['branch_id' => $branch->id, 'step' => 'stages'])" :title="$branch->name" :description="'فتح الإعداد الأكاديمي لهذا الفرع'" :marker="$loop->iteration" />
            @empty
                <p>ما في أفرع نشطة حالياً.</p>
            @endforelse
        </div>
    </section>
@endsection
