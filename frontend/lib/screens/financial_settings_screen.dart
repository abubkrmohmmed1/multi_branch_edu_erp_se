import 'package:madar_ui/madar_ui.dart';
import 'package:flutter/material.dart';
import '../services/api_client.dart';

class FinancialSettingsScreen extends StatefulWidget {
  final int? branchId;
  const FinancialSettingsScreen({super.key, this.branchId});

  @override
  State<FinancialSettingsScreen> createState() => _FinancialSettingsScreenState();
}

class _FinancialSettingsScreenState extends State<FinancialSettingsScreen> {
  final _currencyCtrl = TextEditingController();
  final _yearCtrl = TextEditingController();
  final _dueDaysCtrl = TextEditingController();
  final _siblingPctCtrl = TextEditingController();
  final _vatPctCtrl = TextEditingController();
  final _latePctCtrl = TextEditingController();
  final _housingPctCtrl = TextEditingController();
  final _transportFixedCtrl = TextEditingController();
  final _socialPctCtrl = TextEditingController();
  final _taxPctCtrl = TextEditingController();
  final _workingDaysCtrl = TextEditingController();
  final _absencePctCtrl = TextEditingController();
  final _bankInfoCtrl = TextEditingController();

  bool _autoDeductAbsence = true;
  Set<String> _channels = {'cash', 'bankak', 'bank_transfer', 'cheque'};
  bool _hasBranchOverride = false;
  bool _loading = true;
  bool _saving = false;
  String? _error;

  bool get _canEdit => ApiClient.instance.hasPermission('fees.manage') || ApiClient.instance.hasPermission('setup.manage');

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    _currencyCtrl.dispose();
    _yearCtrl.dispose();
    _dueDaysCtrl.dispose();
    _siblingPctCtrl.dispose();
    _vatPctCtrl.dispose();
    _latePctCtrl.dispose();
    _housingPctCtrl.dispose();
    _transportFixedCtrl.dispose();
    _socialPctCtrl.dispose();
    _taxPctCtrl.dispose();
    _workingDaysCtrl.dispose();
    _absencePctCtrl.dispose();
    _bankInfoCtrl.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final s = await ApiClient.instance.fetchFinancialSettings(branchId: widget.branchId);
      if (!mounted) return;
      setState(() {
        _currencyCtrl.text = s['default_currency']?.toString() ?? 'SDG';
        _yearCtrl.text = s['active_academic_year']?.toString() ?? '2026-2027';
        _dueDaysCtrl.text = s['default_invoice_due_days']?.toString() ?? '30';
        _siblingPctCtrl.text = s['default_sibling_discount_percent']?.toString() ?? '15';
        _vatPctCtrl.text = s['tax_vat_percent']?.toString() ?? '0';
        _latePctCtrl.text = s['late_fee_penalty_percent']?.toString() ?? '0';
        _housingPctCtrl.text = s['payroll_housing_allowance_percent']?.toString() ?? '0';
        _transportFixedCtrl.text = s['payroll_transport_allowance_fixed']?.toString() ?? '0';
        _socialPctCtrl.text = s['payroll_social_insurance_percent']?.toString() ?? '0';
        _taxPctCtrl.text = s['payroll_income_tax_percent']?.toString() ?? '0';
        _workingDaysCtrl.text = s['payroll_working_days_per_month']?.toString() ?? '30';
        _absencePctCtrl.text = s['payroll_absence_day_deduction_percent']?.toString() ?? '100';
        _bankInfoCtrl.text = s['bank_account_instructions']?.toString() ?? '';
        _autoDeductAbsence = s['auto_deduct_absences_in_payroll'] == true;
        _hasBranchOverride = s['has_branch_override'] == true;
        final rawCh = List<String>.from(s['accepted_payment_channels'] as List? ?? const ['cash', 'bankak']);
        _channels = rawCh.toSet();
      });
    } catch (e) {
      if (mounted) setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _save() async {
    setState(() => _saving = true);
    try {
      await ApiClient.instance.updateFinancialSettings({
        if (widget.branchId != null) 'branch_id': widget.branchId,
        'default_currency': _currencyCtrl.text.trim().toUpperCase(),
        'active_academic_year': _yearCtrl.text.trim(),
        'default_invoice_due_days': int.tryParse(_dueDaysCtrl.text) ?? 30,
        'default_sibling_discount_percent': double.tryParse(_siblingPctCtrl.text) ?? 15,
        'tax_vat_percent': double.tryParse(_vatPctCtrl.text) ?? 0,
        'late_fee_penalty_percent': double.tryParse(_latePctCtrl.text) ?? 0,
        'payroll_housing_allowance_percent': double.tryParse(_housingPctCtrl.text) ?? 0,
        'payroll_transport_allowance_fixed': double.tryParse(_transportFixedCtrl.text) ?? 0,
        'payroll_social_insurance_percent': double.tryParse(_socialPctCtrl.text) ?? 0,
        'payroll_income_tax_percent': double.tryParse(_taxPctCtrl.text) ?? 0,
        'payroll_working_days_per_month': int.tryParse(_workingDaysCtrl.text) ?? 30,
        'payroll_absence_day_deduction_percent': double.tryParse(_absencePctCtrl.text) ?? 100,
        'auto_deduct_absences_in_payroll': _autoDeductAbsence,
        'accepted_payment_channels': _channels.isEmpty ? ['cash'] : _channels.toList(),
        'bank_account_instructions': _bankInfoCtrl.text.trim(),
      });
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(content: Text('تم حفظ الإعدادات المالية وسياسة احتساب الرواتب بنجاح.')),
        );
        _load();
      }
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
        );
      }
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    const channelLabels = {
      'cash': 'نقدي (الخزينة)',
      'bankak': 'بنكك (Bankak)',
      'bank_transfer': 'تحويل بنكي',
      'cheque': 'شيك مصدق',
    };

    return Scaffold(
      appBar: AppBar(title: const Text('الإعدادات المالية وسياسة الرواتب')),
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : _error != null
              ? Center(child: Text(_error!))
              : ListView(
                  padding: const EdgeInsets.all(20),
                  children: [
                    Card(
                      color: ReviewPalette.of(context).financeBg,
                      child: ListTile(
                        leading: Icon(Icons.account_balance_outlined, color: ReviewPalette.of(context).financeFg),
                        title: Text(widget.branchId == null ? 'الإعدادات المالية الافتراضية للمؤسسة' : 'إعدادات الفرع رقم #${widget.branchId}'),
                        subtitle: Text(
                          _hasBranchOverride
                              ? 'مفعّلة كسياسة مخصصة لهذا الفرع'
                              : 'تُطبّق السياسة العامة الموحدة على الفواتير ومسيرات الرواتب',
                        ),
                      ),
                    ),
                    const SizedBox(height: 16),
                    Text('1) إعدادات الفواتير والرسوم والضرائب', style: Theme.of(context).textTheme.titleMedium),
                    const SizedBox(height: 10),
                    Row(
                      children: [
                        Expanded(
                          child: TextField(
                            controller: _currencyCtrl,
                            decoration: const InputDecoration(labelText: 'العملة الافتراضية (SDG / SAR / EGP)'),
                          ),
                        ),
                        const SizedBox(width: 10),
                        Expanded(
                          child: TextField(
                            controller: _yearCtrl,
                            decoration: const InputDecoration(labelText: 'العام الدراسي النشط'),
                          ),
                        ),
                      ],
                    ),
                    const SizedBox(height: 10),
                    Row(
                      children: [
                        Expanded(
                          child: TextField(
                            controller: _dueDaysCtrl,
                            keyboardType: TextInputType.number,
                            decoration: const InputDecoration(labelText: 'مهلة سداد الفاتورة (أيام)'),
                          ),
                        ),
                        const SizedBox(width: 10),
                        Expanded(
                          child: TextField(
                            controller: _siblingPctCtrl,
                            keyboardType: TextInputType.number,
                            decoration: const InputDecoration(labelText: 'خصم الإخوة الافتراضي (%)'),
                          ),
                        ),
                      ],
                    ),
                    const SizedBox(height: 10),
                    Row(
                      children: [
                        Expanded(
                          child: TextField(
                            controller: _vatPctCtrl,
                            keyboardType: TextInputType.number,
                            decoration: const InputDecoration(labelText: 'نسبة الضريبة / الرسوم الإضافية (%)'),
                          ),
                        ),
                        const SizedBox(width: 10),
                        Expanded(
                          child: TextField(
                            controller: _latePctCtrl,
                            keyboardType: TextInputType.number,
                            decoration: const InputDecoration(labelText: 'غرامة التأخير (%)'),
                          ),
                        ),
                      ],
                    ),
                    const SizedBox(height: 12),
                    const Text('قنوات التحصيل المقبولة:', style: TextStyle(fontWeight: FontWeight.w600)),
                    const SizedBox(height: 6),
                    Wrap(
                      spacing: 8,
                      children: channelLabels.entries.map((e) {
                        final selected = _channels.contains(e.key);
                        return FilterChip(
                          label: Text(e.value),
                          selected: selected,
                          onSelected: _canEdit
                              ? (v) => setState(() {
                                    if (v) {
                                      _channels.add(e.key);
                                    } else if (_channels.length > 1) {
                                      _channels.remove(e.key);
                                    }
                                  })
                              : null,
                        );
                      }).toList(),
                    ),
                    const SizedBox(height: 10),
                    TextField(
                      controller: _bankInfoCtrl,
                      maxLines: 2,
                      decoration: const InputDecoration(
                        labelText: 'تعليمات وأرقام الحسابات البنكية / بنكك للتحويل',
                        hintText: 'مثال: بنك الخرطوم - حساب رقم 1234567 باسم المدرسة',
                      ),
                    ),
                    const Divider(height: 28),
                    Text('2) سياسة حسبة الرواتب والبدلات والاستقطاعات', style: Theme.of(context).textTheme.titleMedium),
                    const SizedBox(height: 10),
                    Row(
                      children: [
                        Expanded(
                          child: TextField(
                            controller: _housingPctCtrl,
                            keyboardType: TextInputType.number,
                            decoration: const InputDecoration(labelText: 'بدل السكن (% من الأساسي)'),
                          ),
                        ),
                        const SizedBox(width: 10),
                        Expanded(
                          child: TextField(
                            controller: _transportFixedCtrl,
                            keyboardType: TextInputType.number,
                            decoration: const InputDecoration(labelText: 'بدل الترحيل الثابت للموظف'),
                          ),
                        ),
                      ],
                    ),
                    const SizedBox(height: 10),
                    Row(
                      children: [
                        Expanded(
                          child: TextField(
                            controller: _socialPctCtrl,
                            keyboardType: TextInputType.number,
                            decoration: const InputDecoration(labelText: 'استقطاع التأمين الاجتماعي (%)'),
                          ),
                        ),
                        const SizedBox(width: 10),
                        Expanded(
                          child: TextField(
                            controller: _taxPctCtrl,
                            keyboardType: TextInputType.number,
                            decoration: const InputDecoration(labelText: 'ضريبة الدخل (%)'),
                          ),
                        ),
                      ],
                    ),
                    const SizedBox(height: 10),
                    Row(
                      children: [
                        Expanded(
                          child: TextField(
                            controller: _workingDaysCtrl,
                            keyboardType: TextInputType.number,
                            decoration: const InputDecoration(labelText: 'أيام العمل الشهرية لاحتساب اليومية'),
                          ),
                        ),
                        const SizedBox(width: 10),
                        Expanded(
                          child: TextField(
                            controller: _absencePctCtrl,
                            keyboardType: TextInputType.number,
                            decoration: const InputDecoration(labelText: 'نسبة خصم يوم الغياب (% من الأجر اليومي)'),
                          ),
                        ),
                      ],
                    ),
                    SwitchListTile(
                      contentPadding: EdgeInsets.zero,
                      title: const Text('ربط خصم الغياب تلقائياً بسجل حضور الموظفين (الباركود)'),
                      value: _autoDeductAbsence,
                      onChanged: _canEdit ? (v) => setState(() => _autoDeductAbsence = v) : null,
                    ),
                    const SizedBox(height: 16),
                    if (_canEdit)
                      FilledButton.icon(
                        onPressed: _saving ? null : _save,
                        icon: _saving
                            ? SizedBox(
                                width: 16,
                                height: 16,
                                child: CircularProgressIndicator(strokeWidth: 2, color: ReviewPalette.of(context).onPrimaryAction),
                              )
                            : const Icon(Icons.save_outlined),
                        label: const Text('حفظ الإعدادات المالية'),
                      ),
                  ],
                ),
    );
  }
}
