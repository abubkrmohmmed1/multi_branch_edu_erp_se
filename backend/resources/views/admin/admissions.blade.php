@extends('admin.layout')
@section('title', 'تسجيل الطلاب وأولياء الأمور')
@section('content')
<style>
.admission-card{padding:18px; margin-block:14px; max-width:1050px}
.admission-card h1,.admission-card h2,.admission-card legend{margin:2px 0 8px; font-weight:800}
.admission-card p{margin-block:6px 12px}
.admission-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,280px),1fr));gap:12px}
.admission-grid label,.parent-entry label{display:block;margin-block:6px 9px}
.admission-grid > label input,.admission-grid > label select,.parent-entry input:not([type=checkbox]),.parent-entry select{display:block;width:100%;max-width:100%;margin-top:3px;min-height:42px;padding:7px 10px;border:1px solid var(--border);border-radius:8px;background:var(--surface,#fff);color:inherit;font:inherit;font-size:15px}
.parent-entry label[data-complete]{display:flex;align-items:center;gap:7px;min-height:44px}
.parent-entry [data-complete] input{width:18px;height:18px;flex:0 0 18px}
.admission-done{display:flex;flex-wrap:wrap;align-items:center;gap:8px;padding:10px 0 12px;margin-bottom:7px;border-bottom:1px solid var(--border)}
.parent-entry{min-width:0;border:1px solid var(--border);border-radius:12px;padding:12px;position:relative}
.parent-choice{display:flex;flex-wrap:wrap;gap:6px}
.parent-results{list-style:none;margin:6px 0;padding:0;display:grid;gap:4px}
.parent-results button{display:block;width:100%;text-align:start;font-weight:700;white-space:normal;min-height:44px}
.parent-results small,.parent-results span{display:block;font-weight:400}
.parent-choice button{min-height:40px;margin-block:3px}
.parent-status:not(:empty),#admission-siblings:not(:empty){display:block;padding:8px 10px;border-inline-start:3px solid var(--primary,#178374);background:var(--surface-2,#eef7f6)}
.parent-entry [hidden],#admission-section-label[hidden]{display:none!important}
.review-row{display:flex;flex-wrap:wrap;justify-content:space-between;align-items:center;gap:12px;border-top:1px solid var(--border);padding-block:10px}
</style>
<div class="section-tag">لوحة الإدارة / التسجيل</div>
<section class="card admission-card" aria-labelledby="admission-title">
    <h1 id="admission-title">تسجيل طالب وأولياء أموره</h1>
    <p>ابحث عن الأب والأم على مستوى المؤسسة. راجع الملف قبل اختياره؛ التسجيل لا يفتح حساباً في البوابة.</p>
    @if($registered = session('registered_student'))
    <aside class="admission-done" aria-label="آخر تسجيل محفوظ">
        <span>آخر تسجيل محفوظ: <bdi>{{ $registered['academic_code'] }}</bdi></span>
        <a class="btn btn-outline" href="{{ route('admin.students.profile', ['student' => $registered['student_id']]) }}">ملف الطالب</a>
        @if($registered['has_siblings'])<p><strong>يوجد إخوة مسجلون في المؤسسة.</strong></p>@endif
        @if(in_array('invoices.manage', $permissions, true) && in_array('invoices.view', $permissions, true))
            <a class="btn btn-outline" href="{{ route('admin.invoices.new', ['student' => $registered['student_id']]) }}">إنشاء مسودة الفاتورة</a>
        @endif
    </aside>
    @endif
    <form method="post" action="{{ route('admin.admissions.store') }}" id="admission-form">
        @csrf
        <input type="hidden" name="request_key" value="{{ old('request_key', (string) \Illuminate\Support\Str::uuid()) }}">
        <div class="admission-grid">
            <label>اسم الطالب <input name="full_name" required minlength="4" maxlength="180" autocomplete="off" value="{{ old('full_name') }}"></label>
            <label>الفرع <select name="branch_id" id="admission-branch" required>
                <option value="">اختر الفرع</option>
                @foreach($branchRows as $b)<option value="{{ $b->id }}" @selected((int) old('branch_id', $selectedBranchId ?? ($branchRows->count() === 1 ? $b->id : 0)) === (int) $b->id)>{{ $b->name }}</option>@endforeach
            </select></label>
            <label>الصف <input name="grade_level" id="admission-grade" list="admission-grades" required maxlength="80" value="{{ old('grade_level') }}"><datalist id="admission-grades"></datalist></label>
            @if($academicSections->isNotEmpty())
                <label id="admission-section-label" hidden>الفصل (اختياري الآن)
                    <select id="admission-section" name="academic_section_id" data-initial="{{ old('academic_section_id') }}"><option value="">أكمل القيد لاحقاً</option></select>
                </label>
            @endif
            <label>الرقم الوطني للطالب (اختياري) <input name="student_national_id" maxlength="32" autocomplete="off" value="{{ old('student_national_id') }}"></label>
        </div>
        <div class="admission-grid">
            @foreach(['father' => 'الأب', 'mother' => 'الأم'] as $role => $label)
            @php($key = 'parents.'.$role)
            <fieldset class="parent-entry" data-role="{{ $role }}">
                <legend>{{ $label }}</legend>
                <input type="hidden" data-mode name="parents[{{ $role }}][mode]" value="{{ old($key.'.mode') }}">
                <input type="hidden" data-token name="parents[{{ $role }}][token]" value="{{ old($key.'.token') }}">
                <label>البحث عن {{ $label }} <select data-kind><option value="name">الاسم</option><option value="identity">الرقم الوطني</option><option value="phone">الهاتف</option><option value="email">البريد الإلكتروني</option></select></label>
                <label>نص البحث <input data-query type="search" autocomplete="off" maxlength="180" placeholder="ابدأ بكتابة الاسم"></label>
                <label>رمز البلد (مثلاً SD للسودان) <input name="parents[{{ $role }}][country]" data-country maxlength="2" pattern="[A-Z]{2}" autocomplete="off" value="{{ old($key.'.country', 'SD') }}" dir="ltr"></label>
                <ul class="parent-results" data-results aria-label="اقتراحات الملف"></ul>
                <p class="parent-status" data-status role="status"></p>
                <div class="parent-choice">
                    <button type="button" class="btn btn-outline" data-new>تسجيل جديد</button>
                    <button type="button" class="btn btn-outline" data-unavailable>لا يوجد</button>
                </div>
                <div data-details hidden>
                    <label data-new-only>الاسم الرسمي <input data-name name="parents[{{ $role }}][name]" maxlength="180" autocomplete="off" value="{{ old($key.'.name') }}"></label>
                    <label data-new-only>الرقم الوطني (اختياري) <input name="parents[{{ $role }}][national_id]" maxlength="32" autocomplete="off" value="{{ old($key.'.national_id') }}"></label>
                    <label data-new-only>البريد الإلكتروني (اختياري) <input type="email" name="parents[{{ $role }}][email]" maxlength="150" autocomplete="off" value="{{ old($key.'.email') }}"></label>
                    <label data-complete><input type="checkbox" name="parents[{{ $role }}][complete_phone]" value="1" @checked(old($key.'.complete_phone'))> الرقم ناقص، تأكيد الرقم الكامل</label>
                    <label data-phone-label>الهاتف (اختياري) <input type="tel" data-phone name="parents[{{ $role }}][phone]" maxlength="30" autocomplete="off" value="{{ old($key.'.phone') }}"></label>
                </div>
                <label data-reason-choice-label hidden>السبب
                    <select data-reason-choice name="parents[{{ $role }}][reason_choice]">
                        <option value="">اختر السبب</option>
                        @foreach(\App\Services\Admissions\StudentRegistration::MISSING_PARENT_REASONS as $code => $reason)
                            <option value="{{ $code }}" @selected(old($key.'.reason_choice') === $code)>{{ $reason }}</option>
                        @endforeach
                    </select>
                </label>
                <label data-reason-label hidden>اكتب السبب <input data-reason name="parents[{{ $role }}][reason]" maxlength="180" autocomplete="off" value="{{ old($key.'.reason') }}"></label>
            </fieldset>
            @endforeach
        </div>
        <p id="admission-siblings" role="status"></p>
        <p id="admission-help" role="alert"></p>
        <button type="submit" class="btn">حفظ تسجيل الطالب</button>
    </form>
</section>
@if($reviews->isNotEmpty())
<section class="card admission-card" aria-labelledby="review-title">
    <h2 id="review-title">مراجعة صلة أولياء الأمور السابقين</h2>
    <p>هذا رابط قائم؛ لن يُحتسب ضمن الإخوة المؤكدين حتى تراجع بياناته وتحدد صلة القرابة. أكّد الصلة فقط إذا كانت موثّقة لديك.</p>
    @foreach($reviews as $r)
    <div class="review-row">
        <div><strong>{{ $r->student_name }}</strong><br><span>{{ $r->branch_name }} · {{ $r->guardian_name }}</span></div>
        <form method="post" action="{{ route('admin.admissions.review', ['id' => $r->id]) }}">@csrf
            <select name="relationship" aria-label="صلة ولي الأمر للطالب {{ $r->student_name }}" required>
                <option value="">حدد الصلة بعد التحقق</option><option value="father">الأب</option><option value="mother">الأم</option>
            </select>
            <button type="submit" class="btn btn-outline">تأكيد الصلة</button>
        </form>
    </div>
    @endforeach
</section>
@endif
<script>
(() => {
    const form = document.getElementById('admission-form'), branch = document.getElementById('admission-branch');
    const grades = @js($grades), gradeList = document.getElementById('admission-grades'), grade = form.elements.grade_level;
    const sibling = document.getElementById('admission-siblings'), help = document.getElementById('admission-help');
    const section = document.getElementById('admission-section'), academicSections = @js($academicSections);
    function sectionOptions(initial = '') {
        if (!section) return;
        const matches = academicSections.filter(s => String(s.branch_id) === branch.value && s.grade === grade.value.trim());
        section.replaceChildren(new Option('أكمل القيد لاحقاً', ''), ...matches.map(s => new Option(s.name, String(s.id))));
        section.value = matches.some(s => String(s.id) === initial) ? initial : '';
        section.closest('label').hidden = matches.length === 0; section.disabled = matches.length === 0;
    }
    const urls = {lookup: @js(route('admin.admissions.search')), siblings: @js(route('admin.admissions.siblings'))};
    const messages = {name_prefix: 'تطابق بالاسم، راجع الصلة قبل الاختيار', similar_name: 'احتمال ولي أمر مطابق', identity: 'مطابقة مؤكدة بالرقم الوطني', identity_legacy: 'تطابق الرقم الوطني في سجل سابق بلا بلد موثّق؛ راجع الوثيقة', identity_review: 'الرقم الوطني مطابق لأكثر من سجل ويحتاج مراجعة', phone: 'تطابق كامل في رقم الهاتف', partial_phone: 'هاتف ناقص أو تطابق جزئي، راجع الرقم الكامل', email: 'تطابق بالبريد الإلكتروني'};
    function post(url, input, signal) {
        return fetch(url, {method:'POST', credentials:'same-origin', signal, headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':form.elements._token.value}, body:JSON.stringify({branch_id:branch.value,...input})})
            .then(res => { if(!res.ok) throw Error(res.status === 429 ? 'تمهل قليلاً قبل البحث مرة أخرى.' : 'لم نتأكد من الطلب. راجع الفرع وحاول مرة أخرى.'); return res.json(); });
    }
    function gradeOptions() {
        gradeList.replaceChildren(...grades.filter(g => String(g.branch_id) === branch.value).map(g => { const node = document.createElement('option'); node.value = g.name; return node; }));
    }
    let cards = [];
    function updateSibling() {
        const states = cards.map(c => c.hasSiblings());
        sibling.textContent = states.includes(true) ? 'يوجد إخوة مسجلون في المؤسسة.' : states.includes(false) && !states.includes('pending') ? 'لم نجد إخوة بروابط مؤكدة لهذا الاختيار.' : '';
    }
    cards = [...form.querySelectorAll('.parent-entry')].map(parent => {
        const one = selector => parent.querySelector(selector);
        const mode=one('[data-mode]'), token=one('[data-token]'), input=one('[data-query]'), kind=one('[data-kind]'), results=one('[data-results]'), status=one('[data-status]'), country=one('[data-country]');
        const phone = one('[data-phone]'), correct=one('[data-complete] input');
        let timer, req, siblingReq, hasSiblings = null;
        function sync() {
            one('[data-details]').hidden = !['new','existing'].includes(mode.value);
            const noParent = mode.value === 'unavailable';
            const choice = one('[data-reason-choice]');
            one('[data-reason-choice-label]').hidden = !noParent;
            choice.required = noParent;
            choice.disabled = !noParent;
            const explain = noParent && choice.value === 'other';
            one('[data-reason-label]').hidden = !explain;
            one('[data-reason]').required = explain;
            one('[data-reason]').disabled = !explain;
            parent.querySelectorAll('[data-new-only]').forEach(node => { node.hidden = mode.value !== 'new'; node.querySelector('input').disabled = node.hidden; });
            one('[data-name]').required = mode.value === 'new';
            one('[data-complete]').hidden = mode.value !== 'existing';
            correct.disabled = mode.value !== 'existing';
            phone.disabled = !(mode.value === 'new' || mode.value === 'existing' && correct.checked);
            phone.required = mode.value === 'existing' && correct.checked;
            one('[data-phone-label]').hidden = phone.disabled;
        }
        function clearPreview() {
            if(siblingReq) siblingReq.abort(); hasSiblings=null; updateSibling();
        }
        function select(next, row) {
            mode.value=next; token.value=row?.token || ''; results.replaceChildren(); clearPreview();
            if (next === 'existing') phone.value='';
            status.textContent=row ? `تم اختيار ${row.name}. راجع الصلة قبل الحفظ.` : next === 'new' ? 'سُيسجّل ملف جديد بعد إعادة فحص الرقم الوطني.' : '';
            sync();
            if(row && token.value) {
                hasSiblings='pending'; updateSibling(); siblingReq=new AbortController();
                post(urls.siblings,{token:token.value,relationship:parent.dataset.role},siblingReq.signal).then(res=>{hasSiblings=res.has_siblings;updateSibling();})
                    .catch(error=>{if(error.name==='AbortError')return;hasSiblings=null;updateSibling();status.textContent=error.message;});
            }
        }
        function queueLookup() {
            clearTimeout(timer); if(req) req.abort(); results.replaceChildren();
            if(mode.value==='existing') select('');
            const query=input.value.trim();
            if(!branch.value) { status.textContent='اختر فرع الطالب قبل البحث.'; return; }
            if(query.length < (kind.value==='name' ? 3 : 4)) { if(!mode.value) status.textContent=''; return; }
            status.textContent='جاري البحث…';
            timer=setTimeout(()=>{
                req=new AbortController();
                post(urls.lookup,{kind:kind.value,query,country:country.value.trim() || 'SD'},req.signal).then(payload=>{
                    status.textContent=payload.data.length ? 'قارن النتائج واختر الملف المطابق.' : 'لا توجد نتيجة مناسبة. جرّب جزءاً آخر من الاسم أو معرّفاً أدق، أو اختار «تسجيل جديد».';
                    for(const row of payload.data){
                        const item=document.createElement('li'), name=document.createElement('button'), detail=document.createElement('small');
                        name.type='button'; name.className='btn btn-outline'; name.textContent=row.name; name.disabled=!row.token;
                        detail.textContent=[messages[row.reason],row.phone_end&&`هاتف ينتهي بـ ${row.phone_end}`,row.identity_end&&`هوية تنتهي بـ ${row.identity_end}`].filter(Boolean).join(' · ');
                        name.append(detail); item.append(name); results.append(item);
                        name.addEventListener('click',()=>select('existing',row));
                    }
                }).catch(error=>{if(error.name!=='AbortError') status.textContent=error.message;});
            },300);
        }
        input.addEventListener('input',queueLookup); kind.addEventListener('change',queueLookup); country.addEventListener('change',queueLookup);
        correct.addEventListener('change',sync);
        one('[data-reason-choice]').addEventListener('change',()=>{sync();if(one('[data-reason-choice]').value==='other') one('[data-reason]').focus();});
        one('[data-new]').addEventListener('click',()=>{ select('new'); if(!one('[data-name]').value && kind.value==='name') one('[data-name]').value=input.value; one('[data-name]').focus(); });
        one('[data-unavailable]').addEventListener('click',()=>{select('unavailable');one('[data-reason-choice]').focus();});
        if(mode.value==='existing') status.textContent='سيعاد التحقق من الملف المختار عند الحفظ.';
        sync();
        return {hasSiblings:()=>hasSiblings, mode:()=>mode.value, clear:()=>{ clearTimeout(timer); if(req) req.abort(); if(mode.value==='existing') select(''); results.replaceChildren(); }};
    });
    branch.addEventListener('change',()=>{gradeOptions();sectionOptions();cards.forEach(c=>c.clear());}); gradeOptions();
    grade.addEventListener('input',()=>sectionOptions(section?.value)); sectionOptions(section?.dataset.initial);
    form.addEventListener('submit',event=>{const modes=cards.map(c=>c.mode()); if(modes.includes('')||modes.every(m=>m==='unavailable')){event.preventDefault();help.textContent='اختر أو أضف ملفاً لولي واحد على الأقل، وسجّل سبب غياب الآخر عند الحاجة.';}});
})();
</script>
@endsection
