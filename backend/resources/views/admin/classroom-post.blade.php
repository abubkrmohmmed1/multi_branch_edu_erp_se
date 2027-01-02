@extends('admin.layout')
@push('styles')@include('admin.partials.teacher-ui')@endpush
@section('title', $post->title)
@php($scope = ['section' => $pair->section_id, 'subject' => $pair->grade_subject_id])
@php($item = $scope + ['post' => $post->id])
@section('header-tools')<a href="{{ route('admin.teacher.learning.index', $scope) }}" class="button">الدروس والواجبات</a>@endsection
@section('content')
    <style>.classroom-check{display:flex;align-items:center;gap:8px}.classroom-check input{width:auto}.button:disabled{opacity:.55;cursor:not-allowed}</style>
    <section class="hero"><h1>{{ $post->title }}</h1><p>{{ $pair->grade }} · {{ $pair->section }} · {{ $pair->subject }} · {{ $pair->branch }} · <bdi>{{ $pair->school_year }}</bdi></p><p>{{ $post->kind === 'homework' ? 'واجب' : 'درس' }} · {{ $post->state === 'published' ? 'منشور للفصل' : 'مسودة، غير ظاهرة للطلاب' }}</p></section>
    @if(session('teacher_notice'))<p class="notice" role="status">{{ session('teacher_notice') }}</p>@endif
    @if($errors->any())<ul class="errors" role="alert">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>@endif
    <div class="tool-grid">
        <section class="card"><h2>{{ $post->state === 'draft' ? 'مراجعة المسودة' : 'المحتوى المنشور' }}</h2>
            @if($post->file_name)<p><a href="{{ route('admin.teacher.learning.file', $item) }}">تنزيل المرفق <bdi>{{ $post->file_name }}</bdi></a></p>@endif
            @if($post->state === 'draft')
                <form action="{{ route('admin.teacher.learning.save', $item) }}" method="post" enctype="multipart/form-data" class="stack" id="learning-draft">@csrf
                    <input type="hidden" name="revision" value="{{ $post->revision }}">
                    <label>العنوان<input name="title" value="{{ old('title', $post->title) }}" maxlength="160" required></label>
                    <label>المحتوى<textarea name="body" rows="8" maxlength="8000" required>{{ old('body', $post->body) }}</textarea></label>
                    @if($post->kind === 'homework')<label>موعد التسليم<input name="due_on" type="date" value="{{ old('due_on', $post->due_on) }}"></label>@endif
                    <label>مرفق بديل، PDF أو صورة حتى 8 ميغابايت<input type="file" name="attachment" accept="application/pdf,image/png,image/jpeg,image/webp"></label>
                    @if($post->file_name)<label class="classroom-check"><input type="checkbox" name="remove_file" value="1"> إزالة المرفق الحالي</label>@endif
                    <button class="button">حفظ التعديلات</button>
                </form>
            @else
                <p style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $post->body }}</p>
                @if($post->due_on)<p>موعد التسليم: <bdi>{{ $post->due_on }}</bdi></p>@endif
                @if($post->kind === 'homework')<a class="button primary" href="{{ route('admin.teacher.learning.submissions', $item) }}">عرض التسليمات</a>@endif
            @endif
        </section>
        @if($post->state === 'draft')<section class="card"><h2>النشر للفصل</h2><p>احفظ أي تعديلات أولاً. النشر مباشر من غير موافقة المشرف. المشرف بيشوف سجل النشر فقط.</p><p>النسخة المنشورة ما بتتعدل من هنا. ما بتتسجل أي درجة رسمية.</p>
            <form action="{{ route('admin.teacher.learning.publish', $item) }}" method="post" class="stack">@csrf<input type="hidden" name="revision" value="{{ $post->revision }}">
                <label class="classroom-check"><input type="checkbox" name="confirm" value="1" required> راجعت النسخة المحفوظة والجمهور</label><button class="button primary" id="learning-publish">انشر للفصل الآن</button><span id="learning-dirty" role="status" hidden>احفظ التعديلات قبل النشر.</span>
            </form>
        </section>@endif
    </div>
    @if($post->state === 'draft')<script>
        const draft = document.getElementById('learning-draft');
        const publish = document.getElementById('learning-publish');
        const markDirty = () => { publish.disabled = true; document.getElementById('learning-dirty').hidden = false; };
        draft.addEventListener('input', markDirty);
        draft.addEventListener('change', markDirty);
        @if($errors->any() && old('title') !== null) markDirty(); @endif
    </script>@endif
@endsection
