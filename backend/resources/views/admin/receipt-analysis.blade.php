@extends('admin.layout')

@section('title', 'قراءة إيصال التحويل')

@section('content')
<div class="page-head">
    <div><h1>قراءة إيصال التحويل</h1><p>هذه قراءة آلية مساعدة فقط. لا تثبت التحويل ولا تغيّر بيانات الإشعار أو ترحّل قيداً.</p></div>
    <a href="/admin/finance" class="btn btn-outline">الرجوع للإشعارات</a>
</div>
<div class="card">
    <a href="/admin/payment-notices/{{ $noticeId }}/receipt" target="_blank" rel="noopener" class="btn btn-outline">فتح الصورة الأصلية</a>
    @if(isset($analysis['error']))
        <p>{{ $analysis['error'] }}</p>
    @elseif(!$analysis['supported'])
        <p>تعذرت قراءة هذا الشكل. راجع الصورة الأصلية يدوياً.</p>
    @else
        @if($analysis['transaction_number_missing'])
            <p><strong>رقم العملية غير ظاهر في الصورة.</strong> اطلب الإيصال الكامل أو تحقق يدوياً من رقم العملية الصحيح.</p>
        @elseif($analysis['transaction_number_unverified'])
            <p><strong>تعذرت قراءة رقم العملية بثقة.</strong> قارنه بالصورة الأصلية.</p>
        @endif
        <div class="table-wrap">
            <table>
                <thead><tr><th>الحقل</th><th>القراءة الآلية</th><th>المسجل في الإشعار</th><th>التحقق</th></tr></thead>
                <tbody>
                    @foreach(['reference_no'=>'رقم العملية','date_time'=>'التاريخ والوقت','from_account'=>'من حساب','to_account'=>'إلى حساب','recipient'=>'اسم المستلم','amount'=>'المبلغ','comment'=>'التعليق'] as $field=>$title)
                        @php
                            $comparison = match($field) {'reference_no' => $analysis['reference_mismatch'], 'amount' => $analysis['amount_mismatch'], default => null};
                            $uncertain = in_array($field, $analysis['uncertain_fields'], true);
                        @endphp
                        <tr>
                            <th>{{ $title }}</th>
                            <td><bdi>{{ $analysis['fields'][$field] ?? 'غير مقروء / غير ظاهر' }}</bdi></td>
                            <td><bdi>{{ $analysis['declared'][$field] ?? '—' }}</bdi></td>
                            <td>{{ $comparison === true ? 'غير مطابق، راجع الصورة' : ($uncertain ? 'راجع الصورة' : ($comparison === false ? 'نفس المدخل' : '—')) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
@endsection
