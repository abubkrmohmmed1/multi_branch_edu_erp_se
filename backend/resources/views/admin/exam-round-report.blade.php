@extends('admin.layout')
@push('styles')@include('admin.partials.teacher-ui')@endpush
@section('brand', 'النتائج')
@section('title', 'تقرير نتائج دورة الامتحانات')
@section('header-tools')<a href="{{ route('admin.academic-results.index', ['branch' => $round->branch_id, 'year' => $round->branch_year_id, 'round' => $round->id, 'section' => $section->id]) }}" class="button">الرجوع للدورة</a>@endsection
@section('content')
    <style>
        .result-report table{width:100%;border-collapse:collapse;margin-top:8px}.result-report th,.result-report td{padding:8px 10px;text-align:start;border-bottom:1px solid var(--line)}
        .result-report .report-row{margin-top:12px}.print-only-button{margin:0 0 14px}
        @page { size:A4; margin:11mm 12mm }
        @media print {
            .bar,.print-only-button{display:none}.wrap{width:100%}body,.hero{background:#fff}main{padding:0}
            .result-report .hero{padding:8px 12px;margin-bottom:10px}.result-report .hero h1{font-size:1.55rem}
            .result-report .report-row{break-inside:avoid;padding:6px 10px;margin-top:6px;border-radius:6px}
            .result-report .report-row h2{font-size:1.05rem}.result-report table{margin-top:2px}
            .result-report th,.result-report td{padding:3px 6px} .result-report p{color:#243746}
        }
    </style>
    <div class="result-report">
        <section class="hero"><h1>تقرير نتائج دورة الامتحانات</h1><p>{{ $round->name }} · {{ $round->period }} · <bdi>{{ $round->school_year }}</bdi></p>
            <p>{{ $round->branch }} · {{ $section->grade }} · {{ $section->name }}</p><p>درجات الامتحانات المنشورة فقط، دون مجموع أو نجاح ورسوب.</p></section>
        <button type="button" class="button primary print-only-button" onclick="window.print()">طباعة تقرير الفصل</button>
        @forelse($students as $student)
            <article class="card report-row"><h2>{{ $student['name'] }}</h2><p><bdi>{{ $student['academic_code'] }}</bdi></p>
                <table aria-label="نتائج {{ $student['name'] }}"><thead><tr><th scope="col">المادة</th><th scope="col">الدرجة</th><th scope="col">الدرجة العظمى</th></tr></thead><tbody>
                    @foreach($student['results'] as $row)
                        <tr><th scope="row">{{ $row['subject'] }}</th><td><bdi>{{ $row['status'] === 'absent' ? 'غائب' : $row['score'] }}</bdi></td><td><bdi>{{ $row['max_score'] }}</bdi></td></tr>
                    @endforeach
                </tbody></table>
            </article>
        @empty <section class="card"><p>ما في نتائج منشورة للفصل ده في الدورة المختارة.</p></section> @endforelse
    </div>
@endsection
