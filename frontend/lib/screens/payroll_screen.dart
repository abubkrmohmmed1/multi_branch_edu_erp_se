import 'package:madar_ui/madar_ui.dart';
import 'package:flutter/material.dart';
import '../services/api_client.dart';
import 'financial_settings_screen.dart';

class PayrollScreen extends StatefulWidget {
  final int branchId;
  const PayrollScreen({super.key, required this.branchId});

  @override
  State<PayrollScreen> createState() => _PayrollScreenState();
}

class _PayrollScreenState extends State<PayrollScreen> {
  List<Map<String, dynamic>> _payrolls = [];
  Map<String, dynamic>? _policy;
  bool _loading = true;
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
      final list = await ApiClient.instance.fetchPayrolls(branchId: widget.branchId);
      Map<String, dynamic>? policy;
      try {
        policy = await ApiClient.instance.fetchFinancialSettings(branchId: widget.branchId);
      } catch (_) {}
      if (mounted) {
        setState(() {
          _payrolls = list;
          _policy = policy;
        });
      }
    } catch (e) {
      if (mounted) setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _generateDialog() async {
    final now = DateTime.now();
    final defaultMonth = '${now.year}-${now.month.toString().padLeft(2, '0')}';
    final monthCtrl = TextEditingController(text: defaultMonth);
    final extraAllowCtrl = TextEditingController(text: '0');
    final extraDedCtrl = TextEditingController(text: '0');

    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('إصدار مسير رواتب شهري'),
        content: SingleChildScrollView(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Text(
                'تُحسب البدلات والاستقطاعات وخصم الغياب تلقائياً من الإعدادات المالية للمؤسسة/الفرع.',
                style: TextStyle(fontSize: 12.5, color: ReviewPalette.of(context).navySecondary),
              ),
              const SizedBox(height: 10),
              TextField(
                controller: monthCtrl,
                decoration: const InputDecoration(labelText: 'الشهر (YYYY-MM)'),
              ),
              const SizedBox(height: 10),
              TextField(
                controller: extraAllowCtrl,
                keyboardType: TextInputType.number,
                decoration: const InputDecoration(labelText: 'حافز/بدل إضافي اختياري للموظف (افتراضياً: 0)'),
              ),
              const SizedBox(height: 10),
              TextField(
                controller: extraDedCtrl,
                keyboardType: TextInputType.number,
                decoration: const InputDecoration(labelText: 'استقطاع إضافي اختياري (افتراضياً: 0)'),
              ),
            ],
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('إلغاء')),
          FilledButton(
            onPressed: () async {
              try {
                await ApiClient.instance.generatePayroll(
                  widget.branchId,
                  monthCtrl.text.trim(),
                  extraAllowance: double.tryParse(extraAllowCtrl.text) ?? 0,
                  extraDeduction: double.tryParse(extraDedCtrl.text) ?? 0,
                );
                if (ctx.mounted) Navigator.pop(ctx, true);
              } catch (e) {
                if (ctx.mounted) {
                  ScaffoldMessenger.of(ctx).showSnackBar(
                    SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
                  );
                }
              }
            },
            child: const Text('إصدار المسير'),
          ),
        ],
      ),
    );
    monthCtrl.dispose();
    extraAllowCtrl.dispose();
    extraDedCtrl.dispose();
    if (ok == true) _load();
  }

  Future<void> _showDetails(int runId) async {
    try {
      final data = await ApiClient.instance.fetchPayrollDetails(runId);
      if (!mounted) return;
      final run = Map<String, dynamic>.from(data['run'] as Map? ?? {});
      final items = List<Map<String, dynamic>>.from(data['items'] as List? ?? []);

      showModalBottomSheet(
        context: context,
        showDragHandle: true,
        builder: (ctx) => ListView(
          padding: const EdgeInsets.all(20),
          children: [
            Text('تفاصيل مسير ${run['payroll_month']} (${run['branch_name']})', style: Theme.of(context).textTheme.titleMedium),
            Text('الصافي الإجمالي: ${run['total_net']} ${run['currency_code']}'),
            const Divider(height: 20),
            ...items.map((item) => Card(
                  child: ListTile(
                    title: Text('${item['full_name']} (${item['employee_code']})'),
                    subtitle: Text(
                      'الأساسي: ${item['basic_salary']} • سكن: ${item['housing_allowance']} • ترحيل: ${item['transport_allowance']}\n'
                      'تأمين: ${item['social_insurance_deduction']} • ضريبة: ${item['tax_deduction']} • غياب (${item['absence_days']} يوم): ${item['absence_deduction']}',
                    ),
                    trailing: Text(
                      '${item['net_salary']}',
                      style: TextStyle(fontWeight: FontWeight.bold, color: ReviewPalette.of(context).academicFg),
                    ),
                    isThreeLine: true,
                  ),
                )),
          ],
        ),
      );
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
        );
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text('مسيرات الرواتب الشهرية'),
        actions: [
          if (ApiClient.instance.hasPermission('fees.manage') || ApiClient.instance.hasPermission('setup.manage'))
            IconButton(
              tooltip: 'الإعدادات المالية للرواتب',
              onPressed: () async {
                await Navigator.of(context).push(
                  MaterialPageRoute(builder: (_) => FinancialSettingsScreen(branchId: widget.branchId)),
                );
                _load();
              },
              icon: const Icon(Icons.settings_outlined),
            ),
        ],
      ),
      floatingActionButton: FloatingActionButton.extended(
        backgroundColor: ReviewPalette.of(context).skyPrimary,
        foregroundColor: ReviewPalette.of(context).onPrimaryAction,
        onPressed: _generateDialog,
        icon: const Icon(Icons.calculate_outlined),
        label: const Text('إصدار مسير شهر'),
      ),
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : _error != null
              ? Center(child: Text(_error!))
              : ListView(
                  padding: const EdgeInsets.all(20),
                  children: [
                    if (_policy != null)
                      Card(
                        color: ReviewPalette.of(context).hrBg,
                        child: ListTile(
                          leading: Icon(Icons.tune_outlined, color: ReviewPalette.of(context).hrFg),
                          title: const Text('سياسة احتساب الرواتب المفعّلة'),
                          subtitle: Text(
                            'بدل السكن: ${_policy!['payroll_housing_allowance_percent']}% • الترحيل: ${_policy!['payroll_transport_allowance_fixed']} • '
                            'التأمين: ${_policy!['payroll_social_insurance_percent']}% • الضريبة: ${_policy!['payroll_income_tax_percent']}%',
                          ),
                        ),
                      ),
                    const SizedBox(height: 12),
                    if (_payrolls.isEmpty)
                      const Center(child: Padding(padding: EdgeInsets.all(24), child: Text('لا توجد مسيرات رواتب صادرة لهذا الفرع بعد.')))
                    else
                      ..._payrolls.map((p) => Padding(
                            padding: const EdgeInsets.only(bottom: 12),
                            child: Card(
                              child: ListTile(
                                onTap: () => _showDetails(int.parse(p['id'].toString())),
                                leading: CircleAvatar(
                                  backgroundColor: ReviewPalette.of(context).hrBg,
                                  child: Icon(Icons.payments_outlined, color: ReviewPalette.of(context).hrFg),
                                ),
                                title: Text('${p['branch_name']} — شهر ${p['payroll_month']}'),
                                subtitle: Text(
                                  'الإجمالي: ${p['total_gross']} • الاستقطاعات: ${p['total_deductions']} • الصافي: ${p['total_net']} ${p['currency_code']}\nاضغط لعرض كشف تفاصيل الموظفين',
                                ),
                                isThreeLine: true,
                                trailing: const Chip(label: Text('معتمد')),
                              ),
                            ),
                          )),
                  ],
                ),
    );
  }
}
