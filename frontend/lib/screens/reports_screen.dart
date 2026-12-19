import 'package:madar_ui/madar_ui.dart';
import 'package:flutter/material.dart';
import '../services/api_client.dart';
import '../utils/file_saver.dart';

class ReportsScreen extends StatefulWidget {
  final int? branchId;
  const ReportsScreen({super.key, this.branchId});

  @override
  State<ReportsScreen> createState() => _ReportsScreenState();
}

class _ReportsScreenState extends State<ReportsScreen> {
  Map<String, dynamic>? _report;
  Map<String, dynamic>? _aiInsights;
  bool _loading = true;
  bool _loadingAi = false;
  String? _aiError;
  String? _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final data = await ApiClient.instance.fetchReports(branchId: widget.branchId);
      if (mounted) setState(() => _report = data);
    } catch (e) {
      if (mounted) setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _loadAiInsights() async {
    setState(() {
      _loadingAi = true;
      _aiError = null;
    });
    try {
      final data = await ApiClient.instance.fetchReportAiInsights(branchId: widget.branchId);
      if (mounted) setState(() => _aiInsights = data);
    } catch (e) {
      if (mounted) setState(() => _aiError = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _loadingAi = false);
    }
  }

  Widget _buildAiAdvisorCard() {
    final insights = _aiInsights?['insights'] is Map<String, dynamic>
        ? Map<String, dynamic>.from(_aiInsights!['insights'] as Map)
        : _aiInsights;
    final health = insights?['health_status']?.toString() ?? '';
    final headline = insights?['headline_ar']?.toString() ?? '';
    final alerts = List<Map<String, dynamic>>.from(
      (insights?['alerts'] as List? ?? const []).map((e) => Map<String, dynamic>.from(e as Map)),
    );
    final quickWins = List<String>.from(
      (insights?['quick_wins_ar'] as List? ?? const []).map((e) => e.toString()),
    );
    final disclaimer = _aiInsights?['disclaimer']?.toString() ??
        insights?['disclaimer_ar']?.toString() ??
        'تنبيه حوكمة: هذه التوصيات استرشادية مبنية على مؤشرات مجمعة بدون بيانات شخصية، وتخضع للمراجعة الإدارية والمالية قبل اتخاذ أي إجراء.';

    final (healthLabel, healthBg, healthFg) = switch (health) {
      'good' => ('وضع مستقر وجيد', ReviewPalette.of(context).academicBg, ReviewPalette.of(context).academicFg),
      'critical' => ('يتطلب تدخلاً عاجلاً', ReviewPalette.of(context).errorBg, ReviewPalette.of(context).errorFg),
      _ => ('يحتاج متابعة وانتباهاً', ReviewPalette.of(context).hrBg, ReviewPalette.of(context).hrFg),
    };

    return Card(
      color: ReviewPalette.of(context).surface,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(14),
        side: BorderSide(color: ReviewPalette.of(context).goldAccent, width: 1.2),
      ),
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Row(
              children: [
                CircleAvatar(
                  backgroundColor: ReviewPalette.of(context).goldTint,
                  child: Icon(Icons.psychology_alt_outlined, color: ReviewPalette.of(context).forestPrimary),
                ),
                const SizedBox(width: 10),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        'تحليل واقتراحات الذكاء الاصطناعي',
                        style: TextStyle(fontSize: 15.5, fontWeight: FontWeight.w800, color: ReviewPalette.of(context).textPrimary),
                      ),
                      Text(
                        'مستشار تنفيذي للمؤشرات المجمعة (بدون بيانات شخصية)',
                        style: TextStyle(fontSize: 12, color: ReviewPalette.of(context).navySecondary),
                      ),
                    ],
                  ),
                ),
              ],
            ),
            const SizedBox(height: 8),
            Align(
              alignment: AlignmentDirectional.centerStart,
              child: FilledButton.icon(
              onPressed: _loadingAi ? null : _loadAiInsights,
              icon: _loadingAi
                  ? SizedBox(
                      width: 15,
                      height: 15,
                      child: CircularProgressIndicator(strokeWidth: 2, color: ReviewPalette.of(context).onPrimaryAction),
                    )
                  : const Icon(Icons.auto_awesome_outlined, size: 18),
              label: Text(insights == null ? 'تحليل الآن' : 'تحديث التحليل'),
            ),
            ),
            if (_aiError != null) ...[
              const SizedBox(height: 10),
              Text(_aiError!, style: TextStyle(color: ReviewPalette.of(context).error, fontSize: 12.5)),
            ],
            if (insights != null) ...[
              const SizedBox(height: 12),
              Row(
                children: [
                  Container(
                    padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                    decoration: BoxDecoration(color: healthBg, borderRadius: BorderRadius.circular(20)),
                    child: Text(healthLabel, style: TextStyle(color: healthFg, fontWeight: FontWeight.w700, fontSize: 12)),
                  ),
                ],
              ),
              if (headline.isNotEmpty) ...[
                const SizedBox(height: 8),
                Text(headline, style: TextStyle(fontSize: 14, fontWeight: FontWeight.w700, color: ReviewPalette.of(context).textPrimary)),
              ],
              if (alerts.isNotEmpty) ...[
                const SizedBox(height: 10),
                const Text('التنبيهات والملاحظات:', style: TextStyle(fontWeight: FontWeight.w700, fontSize: 13)),
                const SizedBox(height: 6),
                ...alerts.map((a) {
                  final sev = a['severity']?.toString() ?? 'medium';
                  final sevColor = sev == 'high'
                      ? ReviewPalette.of(context).error
                      : (sev == 'low' ? ReviewPalette.of(context).academicFg : ReviewPalette.of(context).hrFg);
                  return Container(
                    margin: const EdgeInsets.only(bottom: 8),
                    padding: const EdgeInsets.all(10),
                    decoration: BoxDecoration(
                      color: ReviewPalette.of(context).canvas,
                      borderRadius: BorderRadius.circular(10),
                      border: Border.all(color: ReviewPalette.of(context).borderPrimary),
                    ),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Row(
                          children: [
                            Icon(Icons.warning_amber_rounded, size: 16, color: sevColor),
                            const SizedBox(width: 6),
                            Text(
                              a['domain']?.toString() ?? 'مؤشر',
                              style: TextStyle(fontWeight: FontWeight.w700, fontSize: 12.5, color: sevColor),
                            ),
                          ],
                        ),
                        if ((a['finding_ar']?.toString() ?? '').isNotEmpty) ...[
                          const SizedBox(height: 4),
                          Text(a['finding_ar'].toString(), style: const TextStyle(fontSize: 12.5)),
                        ],
                        if ((a['action_ar']?.toString() ?? '').isNotEmpty) ...[
                          const SizedBox(height: 4),
                          Text(
                            'الإجراء المقترح: ${a['action_ar']}',
                            style: TextStyle(fontSize: 12, fontWeight: FontWeight.w600, color: ReviewPalette.of(context).forestPrimary),
                          ),
                        ],
                      ],
                    ),
                  );
                }),
              ],
              if (quickWins.isNotEmpty) ...[
                const SizedBox(height: 6),
                const Text('إجراءات سريعة مقترحة:', style: TextStyle(fontWeight: FontWeight.w700, fontSize: 13)),
                const SizedBox(height: 4),
                ...quickWins.map((w) => Padding(
                      padding: const EdgeInsets.only(bottom: 3),
                      child: Row(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text('• ', style: TextStyle(color: ReviewPalette.of(context).goldAccent, fontWeight: FontWeight.bold)),
                          Expanded(child: Text(w, style: const TextStyle(fontSize: 12.5))),
                        ],
                      ),
                    )),
              ],
              const SizedBox(height: 10),
              Container(
                padding: const EdgeInsets.all(8),
                decoration: BoxDecoration(
                  color: ReviewPalette.of(context).surfaceSecondary,
                  borderRadius: BorderRadius.circular(8),
                ),
                child: Text(
                  disclaimer,
                  style: TextStyle(fontSize: 11.5, color: ReviewPalette.of(context).navySecondary),
                ),
              ),
            ],
          ],
        ),
      ),
    );
  }

  Future<void> _exportHtml() async {
    try {
      final html = await ApiClient.instance.exportReportHtml(branchId: widget.branchId);
      final msg = await saveHtmlExamFile('stakeholder-report.html', html);
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(msg)));
      }
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
        );
      }
    }
  }

  Widget _statBox(String label, String value, Color bg, Color fg) {
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
      decoration: BoxDecoration(color: bg, borderRadius: BorderRadius.circular(12)),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(label, style: TextStyle(fontSize: 12, color: fg)),
          const SizedBox(height: 4),
          Text(value, style: TextStyle(fontSize: 18, fontWeight: FontWeight.w800, color: fg)),
        ],
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final sections = Map<String, dynamic>.from(_report?['sections'] as Map? ?? {});
    final scope = Map<String, dynamic>.from(_report?['scope'] as Map? ?? {});
    final financial = sections['financial'] as Map<String, dynamic>?;
    final academic = sections['academic'] as Map<String, dynamic>?;
    final hr = sections['hr_payroll'] as Map<String, dynamic>?;
    final ops = sections['operations'] as Map<String, dynamic>?;
    final exec = sections['executive_summary'] as Map<String, dynamic>?;

    return Scaffold(
      appBar: AppBar(
        title: const Text('نظام التقارير لأصحاب الشأن'),
        actions: [
          IconButton(
            tooltip: 'طباعة / تصدير التقرير',
            onPressed: _report == null ? null : _exportHtml,
            icon: const Icon(Icons.print_outlined),
          ),
          IconButton(
            tooltip: 'تحديث',
            onPressed: _load,
            icon: const Icon(Icons.refresh),
          ),
        ],
      ),
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : _error != null
              ? Center(child: Text(_error!))
              : ListView(
                  padding: const EdgeInsets.all(20),
                  children: [
                    Card(
                      child: ListTile(
                        leading: Icon(Icons.analytics_outlined, color: ReviewPalette.of(context).skyPrimary),
                        title: Text('النطاق: ${scope['branch_label'] ?? ''}'),
                        subtitle: Text(
                          'التقارير المصرّح بها لدورك: ${(_report?['available_sections'] as List? ?? []).length} أقسام • ${_report?['generated_at'] ?? ''}',
                        ),
                      ),
                    ),
                    const SizedBox(height: 12),
                    _buildAiAdvisorCard(),
                    if (exec != null) ...[
                      const SizedBox(height: 12),
                      Wrap(
                        spacing: 10,
                        runSpacing: 10,
                        children: [
                          _statBox('الأفرع ضمن النطاق', '${exec['branches_count'] ?? 0}', ReviewPalette.of(context).financeBg, ReviewPalette.of(context).financeFg),
                          if (exec['active_students'] != null)
                            _statBox('الطلاب النشطون', '${exec['active_students']}', ReviewPalette.of(context).academicBg, ReviewPalette.of(context).academicFg),
                          if (exec['collection_rate_percent'] != null)
                            _statBox('نسبة التحصيل المالي', '${exec['collection_rate_percent']}%', ReviewPalette.of(context).financeBg, ReviewPalette.of(context).financeFg),
                          if (exec['active_employees'] != null)
                            _statBox('الموظفون النشطون', '${exec['active_employees']}', ReviewPalette.of(context).hrBg, ReviewPalette.of(context).hrFg),
                        ],
                      ),
                    ],
                    if (financial != null) ...[
                      const SizedBox(height: 20),
                      Text('التقرير المالي والمطابقة البنكية', style: Theme.of(context).textTheme.titleMedium),
                      const SizedBox(height: 8),
                      Card(
                        child: Padding(
                          padding: const EdgeInsets.all(14),
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text('إجمالي المفوتر: ${financial['total_billed']} • المخصص للفواتير: ${financial['total_collected']} • المتبقي: ${financial['total_outstanding']}'),
                              const SizedBox(height: 6),
                              Text(
                                'حالة الفواتير — مدفوعة: ${financial['invoices_status']?['paid'] ?? 0} | جزئية: ${financial['invoices_status']?['partial'] ?? 0} | غير مدفوعة: ${financial['invoices_status']?['unpaid'] ?? 0}',
                              ),
                              Text(
                                'إشعارات بنكك — معلقة: ${financial['notices']?['pending'] ?? 0} | معتمدة: ${financial['notices']?['approved'] ?? 0} | مرفوضة: ${financial['notices']?['rejected'] ?? 0}',
                              ),
                              Text(
                                'مطابقة البنك: مؤكدة ${financial['reconciliations']?['matched'] ?? 0} | غير مطابقة: ${financial['reconciliations']?['unmatched'] ?? 0} | فرق مبلغ: ${financial['reconciliations']?['amount_mismatch'] ?? 0} | بانتظار التأكيد: ${financial['reconciliations']?['ready'] ?? 0} | للمراجعة: ${financial['reconciliations']?['review'] ?? 0}',
                              ),
                            ],
                          ),
                        ),
                      ),
                      for (final credit in financial['student_credit_available_by_currency'] as List? ?? [])
                        Text('رصيد طلاب غير مخصص: ${credit['unallocated_credit']} ${credit['currency_code']}'),
                      for (final receipt in financial['payments_by_channel'] as List? ?? [])
                        Text('إجمالي السندات (${receipt['payment_channel']}): ${receipt['total']} ${receipt['currency_code']}'),
                      if ((financial['branch_breakdown'] as List? ?? []).isNotEmpty) ...[
                        const SizedBox(height: 8),
                        ...List<Map<String, dynamic>>.from(financial['branch_breakdown'] as List).map((b) => Card(
                              child: ListTile(
                                leading: Icon(Icons.apartment_outlined, color: ReviewPalette.of(context).financeFg),
                                title: Text('${b['branch_name']} (${b['currency_code']})'),
                                subtitle: Text('مفوتر: ${b['billed']} • محصل: ${b['collected']}'),
                              ),
                            )),
                      ],
                    ],
                    if (academic != null) ...[
                      const SizedBox(height: 20),
                      Text('التقرير الأكاديمي والحضور والامتحانات', style: Theme.of(context).textTheme.titleMedium),
                      const SizedBox(height: 8),
                      Card(
                        child: Padding(
                          padding: const EdgeInsets.all(14),
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text('الطلاب النشطون: ${academic['total_students']} • عدد الامتحانات: ${academic['exams_count']} • متوسط الدرجات: ${academic['average_score_percent']}%'),
                              const SizedBox(height: 6),
                              Text(
                                'سجلات الحضور — حاضر: ${academic['attendance']?['present'] ?? 0} | غائب: ${academic['attendance']?['absent'] ?? 0} | متأخر: ${academic['attendance']?['late'] ?? 0}',
                              ),
                            ],
                          ),
                        ),
                      ),
                    ],
                    if (hr != null) ...[
                      const SizedBox(height: 20),
                      Text('تقرير الموارد البشرية والرواتب', style: Theme.of(context).textTheme.titleMedium),
                      const SizedBox(height: 8),
                      Card(
                        child: Padding(
                          padding: const EdgeInsets.all(14),
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text('الموظفون النشطون: ${hr['active_employees']} • التزام الرواتب الأساسية: ${hr['monthly_basic_payroll']}'),
                              const SizedBox(height: 6),
                              Text(
                                'مسيرات الرواتب (${hr['payroll_runs_count']}) — الإجمالي: ${hr['total_payroll_gross']} • الاستقطاعات: ${hr['total_payroll_deductions']} • الصافي: ${hr['total_payroll_net']}',
                              ),
                              Text(
                                'سجل الدوام بالباركود — حضور: ${hr['attendance']?['present'] ?? 0} | تأخير: ${hr['attendance']?['late'] ?? 0} | غياب: ${hr['attendance']?['absent'] ?? 0}',
                              ),
                            ],
                          ),
                        ),
                      ),
                    ],
                    if (ops != null) ...[
                      const SizedBox(height: 20),
                      Text('تقرير المخازن والعهد والترحيل', style: Theme.of(context).textTheme.titleMedium),
                      const SizedBox(height: 8),
                      Card(
                        child: ListTile(
                          leading: Icon(Icons.inventory_2_outlined, color: ReviewPalette.of(context).inventoryFg),
                          title: Text('أصناف منخفضة المخزون: ${ops['low_stock_count']} • العهد المفتوحة: ${ops['open_custodies_count']}'),
                          subtitle: Text('خطوط الترحيل النشطة: ${ops['transport_routes_count']}'),
                        ),
                      ),
                    ],
                  ],
                ),
    );
  }
}
