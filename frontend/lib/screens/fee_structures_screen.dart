import 'package:madar_ui/madar_ui.dart';
import 'package:flutter/material.dart';
import '../services/api_client.dart';
import '../widgets/catalog_dialogs.dart';

class FeeStructuresScreen extends StatefulWidget {
  final int branchId;
  const FeeStructuresScreen({super.key, required this.branchId});

  @override
  State<FeeStructuresScreen> createState() => _FeeStructuresScreenState();
}

class _FeeStructuresScreenState extends State<FeeStructuresScreen> {
  List<Map<String, dynamic>> _fees = [];
  List<String> _grades = [];
  Map<String, dynamic>? _finSettings;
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
      final list = await ApiClient.instance.fetchFeeStructures(branchId: widget.branchId);
      final cat = await ApiClient.instance.fetchAcademicCatalog(branchId: widget.branchId);
      Map<String, dynamic>? fin;
      try {
        fin = await ApiClient.instance.fetchFinancialSettings(branchId: widget.branchId);
      } catch (_) {}
      final grades = List<Map<String, dynamic>>.from(cat['grades'] as List? ?? [])
          .map((g) => g['name'].toString())
          .toList();
      if (mounted) {
        setState(() {
          _fees = list;
          _grades = grades;
          _finSettings = fin;
        });
      }
    } catch (e) {
      if (mounted) setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _showAddDialog() async {
    String? selectedGrade = _grades.isNotEmpty ? _grades.first : null;
    final tuitionCtrl = TextEditingController();
    final transportCtrl = TextEditingController(text: '0');
    final discountCtrl = TextEditingController(
      text: _finSettings?['default_sibling_discount_percent']?.toString() ?? '15',
    );
    final year = _finSettings?['active_academic_year']?.toString() ?? '2026-2027';
    String currency = _finSettings?['default_currency']?.toString() ??
        ApiClient.instance.currentUser?['branch_currency']?.toString() ??
        'SDG';

    final saved = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, setDialogState) => AlertDialog(
          title: const Text('تعريف هيكل رسوم جديد'),
          content: SingleChildScrollView(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                Row(
                  children: [
                    Expanded(
                      child: DropdownButtonFormField<String>(
                        initialValue: selectedGrade,
                        decoration: const InputDecoration(labelText: 'الصف / المرحلة الدراسية'),
                        items: _grades
                            .map((g) => DropdownMenuItem<String>(value: g, child: Text(g)))
                            .toList(),
                        onChanged: (v) => setDialogState(() => selectedGrade = v),
                      ),
                    ),
                    IconButton(
                      tooltip: 'إضافة صف جديد',
                      icon: Icon(Icons.add_circle_outline, color: ReviewPalette.of(context).skyPrimary),
                      onPressed: () async {
                        final added = await showQuickAddGradeDialog(ctx, widget.branchId);
                        if (added != null) {
                          if (!_grades.contains(added)) _grades.add(added);
                          if (ctx.mounted) setDialogState(() => selectedGrade = added);
                        }
                      },
                    ),
                  ],
                ),
                const SizedBox(height: 10),
                TextField(controller: tuitionCtrl, keyboardType: TextInputType.number, decoration: const InputDecoration(labelText: 'الرسوم الدراسية')),
                const SizedBox(height: 10),
                TextField(controller: transportCtrl, keyboardType: TextInputType.number, decoration: const InputDecoration(labelText: 'رسوم الترحيل (الباص)')),
                const SizedBox(height: 10),
                TextField(controller: discountCtrl, keyboardType: TextInputType.number, decoration: const InputDecoration(labelText: 'نسبة خصم الإخوة (%)')),
                const SizedBox(height: 10),
                DropdownButtonFormField<String>(
                  initialValue: const ['SDG', 'EGP', 'SAR', 'USD'].contains(currency) ? currency : 'SDG',
                  decoration: const InputDecoration(labelText: 'العملة'),
                  items: const [
                    DropdownMenuItem(value: 'SDG', child: Text('SDG')),
                    DropdownMenuItem(value: 'EGP', child: Text('EGP')),
                    DropdownMenuItem(value: 'SAR', child: Text('SAR')),
                    DropdownMenuItem(value: 'USD', child: Text('USD')),
                  ],
                  onChanged: (v) => currency = v ?? 'SDG',
                ),
              ],
            ),
          ),
          actions: [
            TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('إلغاء')),
            FilledButton(
              onPressed: () async {
                if (selectedGrade == null || selectedGrade!.isEmpty) {
                  ScaffoldMessenger.of(ctx).showSnackBar(
                    const SnackBar(content: Text('يرجى اختيار الصف الدراسي أو إضافته.')),
                  );
                  return;
                }
                try {
                  await ApiClient.instance.createFeeStructure({
                    'branch_id': widget.branchId,
                    'grade_level': selectedGrade,
                    'academic_year': year,
                    'tuition_amount': double.tryParse(tuitionCtrl.text) ?? 0,
                    'transport_fee': double.tryParse(transportCtrl.text) ?? 0,
                    'sibling_discount_percent': double.tryParse(discountCtrl.text) ?? 15,
                    'currency_code': currency,
                  });
                  if (ctx.mounted) Navigator.pop(ctx, true);
                } catch (e) {
                  if (ctx.mounted) {
                    ScaffoldMessenger.of(ctx).showSnackBar(
                      SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
                    );
                  }
                }
              },
              child: const Text('حفظ'),
            ),
          ],
        ),
      ),
    );
    tuitionCtrl.dispose();
    transportCtrl.dispose();
    discountCtrl.dispose();
    if (saved == true) _load();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('هياكل الرسوم والخصومات')),
      floatingActionButton: FloatingActionButton.extended(
        backgroundColor: ReviewPalette.of(context).skyPrimary,
        foregroundColor: ReviewPalette.of(context).onPrimaryAction,
        onPressed: _showAddDialog,
        icon: const Icon(Icons.add),
        label: const Text('إضافة هيكل رسوم'),
      ),
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : _error != null
              ? Center(child: Text(_error!))
              : _fees.isEmpty
                  ? const Center(child: Text('لا توجد هياكل رسوم معرفة لهذا الفرع.'))
                  : ListView.separated(
                      padding: const EdgeInsets.all(20),
                      itemCount: _fees.length,
                      separatorBuilder: (_, __) => const SizedBox(height: 12),
                      itemBuilder: (context, index) {
                        final f = _fees[index];
                        return Card(
                          child: ListTile(
                            leading: CircleAvatar(
                              backgroundColor: ReviewPalette.of(context).academicBg,
                              child: Icon(Icons.payments_outlined, color: ReviewPalette.of(context).academicFg),
                            ),
                            title: Text('${f['grade_level']} (${f['academic_year']})'),
                            subtitle: Text(
                              'الرسوم: ${f['tuition_amount']} ${f['currency_code']} • الترحيل: ${f['transport_fee']} • خصم الإخوة: ${f['sibling_discount_percent']}%',
                            ),
                          ),
                        );
                      },
                    ),
    );
  }
}
