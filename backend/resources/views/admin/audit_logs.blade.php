@extends('admin.layout')

@section('title', 'سجل المراجعة والتدقيق')

@section('content')
    <div class="card">
        <div class="card-header">
            <h2 class="card-title">سجل المراجعة والتدقيق (Audit Trail)</h2>
            <span class="badge badge-gold">إجمالي السجلات: {{ $logs->total() }}</span>
        </div>
        <form method="GET" action="/admin/audit-logs" class="form-row">
            <input type="text" name="search" value="{{ $filters['search'] ?? '' }}" placeholder="بحث بالاسم أو البريد أو الإجراء..." />
            <input type="text" name="entity_type" value="{{ $filters['entity_type'] ?? '' }}" placeholder="نوع الكيان (مثل invoice, user)" />
            <input type="date" name="from_date" value="{{ $filters['from_date'] ?? '' }}" />
            <input type="date" name="to_date" value="{{ $filters['to_date'] ?? '' }}" />
            <button type="submit" class="btn btn-primary">تصفية</button>
            <a href="/admin/audit-logs" class="btn btn-outline">إعادة ضبط</a>
        </form>
    </div>

    <div class="card">
        <table>
            <thead>
                <tr>
                    <th>#</th>
                    <th>الوقت</th>
                    <th>المنفّذ (من قام بالفعل)</th>
                    <th>الدور</th>
                    <th>الفرع</th>
                    <th>الإجراء</th>
                    <th>الكيان</th>
                    <th>IP</th>
                    <th>التفاصيل</th>
                </tr>
            </thead>
            <tbody>
                @forelse($logs as $log)
                    <tr>
                        <td>{{ $log->id }}</td>
                        <td style="white-space:nowrap;">{{ $log->created_at }}</td>
                        <td>
                            <strong>{{ $log->actor_name ?? $log->user_name ?? 'النظام' }}</strong>
                            @if(!empty($log->user_email))
                                <div style="font-size:11px;color:var(--text-muted);">{{ $log->user_email }}</div>
                            @endif
                        </td>
                        <td><span class="badge badge-green">{{ $log->actor_role ?? $log->user_role ?? 'system' }}</span></td>
                        <td>{{ $log->branch_name ?? 'الإدارة العامة' }}</td>
                        <td><code>{{ $log->action }}</code></td>
                        <td>{{ $log->entity_type }} @if($log->entity_id)#{{ $log->entity_id }}@endif</td>
                        <td>{{ $log->ip_address ?? '-' }}</td>
                        <td style="max-width:260px;font-size:12px;word-break:break-word;">
                            {{ $log->payload ? \Illuminate\Support\Str::limit((string) $log->payload, 140) : '-' }}
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="9" style="text-align:center;color:var(--text-muted);">لا توجد سجلات مطابقة.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
@endsection
