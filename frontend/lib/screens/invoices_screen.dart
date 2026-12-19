import 'package:flutter/material.dart';
import 'package:madar_invoice/madar_invoice.dart';
import 'package:madar_ui/madar_ui.dart';
import '../main.dart';
import '../services/api_client.dart';
import '../theme/app_theme.dart';

class InvoicesScreen extends StatefulWidget {
  final int? branchId;
  const InvoicesScreen({super.key, this.branchId});

  @override
  State<InvoicesScreen> createState() => _InvoicesScreenState();
}

class _InvoicesScreenState extends State<InvoicesScreen> {
  List<Map<String, dynamic>> _invoices = [];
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
      final list = await ApiClient.instance.fetchInvoices(branchId: widget.branchId);
      if (mounted) setState(() => _invoices = list);
    } catch (e) {
      if (mounted) setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _showPaymentDialog(Map<String, dynamic> inv) async {
    final remaining = (num.parse(inv['net_amount'].toString()) - num.parse(inv['paid_amount'].toString())).toDouble();
    final amountCtrl = TextEditingController(text: remaining.toStringAsFixed(2));
    final refCtrl = TextEditingController();
    String channel = 'bankak';

    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text('تحصيل قسط — ${inv['invoice_number']}'),
        content: SingleChildScrollView(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              TextField(
                controller: amountCtrl,
                keyboardType: const TextInputType.numberWithOptions(decimal: true),
                decoration: InputDecoration(labelText: 'المبلغ (المتبقي: $remaining)'),
              ),
              const SizedBox(height: 10),
              DropdownButtonFormField<String>(
                initialValue: channel,
                decoration: const InputDecoration(labelText: 'قناة الدفع'),
                items: const [
                  DropdownMenuItem(value: 'bankak', child: Text('تحويل بنكك')),
                  DropdownMenuItem(value: 'cash', child: Text('نقدي بالخزينة')),
                  DropdownMenuItem(value: 'bank_transfer', child: Text('تحويل بنكي آخر')),
                  DropdownMenuItem(value: 'cheque', child: Text('شيك')),
                ],
                onChanged: (v) => channel = v ?? 'bankak',
              ),
              const SizedBox(height: 10),
              TextField(
                controller: refCtrl,
                decoration: const InputDecoration(labelText: 'رقم المرجع / الإشعار البنكي'),
              ),
            ],
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('إلغاء')),
          FilledButton(
            onPressed: () async {
              try {
                final result = await ApiClient.instance.recordPayment(
                  int.parse(inv['id'].toString()),
                  amount: amountCtrl.text.trim(),
                  channel: channel,
                  referenceNo: refCtrl.text.trim(),
                );
                if (ctx.mounted) Navigator.pop(ctx, true);
                if (mounted) {
                  ScaffoldMessenger.of(context).showSnackBar(SnackBar(
                    content: Text(result['message']?.toString() ?? 'تم إصدار سند القبض.'),
                  ));
                }
              } catch (e) {
                if (ctx.mounted) {
                  ScaffoldMessenger.of(ctx).showSnackBar(
                    SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
                  );
                }
              }
            },
            child: const Text('تسجيل السداد'),
          ),
        ],
      ),
    );
    if (ok == true) _load();
  }

  Future<void> _showStaffNoticeDialog(Map<String, dynamic> inv) async {
    final remaining = (num.parse(inv['net_amount'].toString()) - num.parse(inv['paid_amount'].toString())).toDouble();
    final amountCtrl = TextEditingController(text: remaining.toStringAsFixed(2));
    final refCtrl = TextEditingController();

    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text('رفع إشعار تحويل بنكي — ${inv['invoice_number']}'),
        content: SingleChildScrollView(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              TextField(
                controller: amountCtrl,
                keyboardType: const TextInputType.numberWithOptions(decimal: true),
                decoration: const InputDecoration(labelText: 'المبلغ المحوّل'),
              ),
              const SizedBox(height: 10),
              TextField(
                controller: refCtrl,
                decoration: const InputDecoration(labelText: 'رقم مرجع العملية (بنكك)'),
              ),
            ],
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('إلغاء')),
          FilledButton(
            onPressed: () async {
              try {
                final res = await ApiClient.instance.submitStaffPaymentNotice(
                  invoiceId: int.parse(inv['id'].toString()),
                  amount: amountCtrl.text.trim(),
                  referenceNo: refCtrl.text.trim(),
                );
                if (ctx.mounted) Navigator.pop(ctx, true);
                if (mounted) {
                  ScaffoldMessenger.of(context).showSnackBar(
                    SnackBar(content: Text(res['message']?.toString() ?? 'تم الرفع')),
                  );
                }
              } catch (e) {
                if (ctx.mounted) {
                  ScaffoldMessenger.of(ctx).showSnackBar(
                    SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
                  );
                }
              }
            },
            child: const Text('رفع للمحاسب'),
          ),
        ],
      ),
    );
    if (ok == true) _load();
  }

  Future<void> _showCreateInvoiceDialog() async {
    List<Map<String, dynamic>> students = [];
    List<Map<String, dynamic>> feeStructures = [];
    try {
      final cat = await ApiClient.instance.fetchAcademicCatalog(branchId: widget.branchId);
      students = List<Map<String, dynamic>>.from(cat['students'] as List? ?? []);
      feeStructures = List<Map<String, dynamic>>.from(cat['fee_structures'] as List? ?? []);
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
        );
      }
      return;
    }

    if (!mounted) return;
    if (students.isEmpty) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('لا يوجد طلاب مسجلون لإصدار فاتورة.')),
      );
      return;
    }

    int selectedStudentId = int.parse(students.first['id'].toString());
    int? matchingFeeId(int studentId) {
      final st = students.firstWhere((s) => int.parse(s['id'].toString()) == studentId);
      final match = feeStructures.where((f) =>
          f['branch_id'].toString() == st['branch_id'].toString() &&
          f['grade_level'].toString() == st['grade_level'].toString()).toList();
      if (match.isNotEmpty) return int.parse(match.first['id'].toString());
      return feeStructures.isNotEmpty ? int.parse(feeStructures.first['id'].toString()) : null;
    }

    int? selectedFeeId = matchingFeeId(selectedStudentId);
    bool includeTransport = false;

    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, setDialogState) {
          final currentStudent = students.firstWhere((s) => int.parse(s['id'].toString()) == selectedStudentId);
          final branchFees = feeStructures
              .where((f) => f['branch_id'].toString() == currentStudent['branch_id'].toString())
              .toList();
          if (selectedFeeId == null || !branchFees.any((f) => int.parse(f['id'].toString()) == selectedFeeId)) {
            selectedFeeId = matchingFeeId(selectedStudentId);
          }

          return AlertDialog(
            title: const Text('إصدار فاتورة رسوم جديدة'),
            content: SingleChildScrollView(
              child: Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  DropdownButtonFormField<int>(
                    initialValue: selectedStudentId,
                    decoration: const InputDecoration(labelText: 'الطالب'),
                    items: students
                        .map((s) => DropdownMenuItem<int>(
                              value: int.parse(s['id'].toString()),
                              child: Text('${s['full_name']} (${s['grade_level']})'),
                            ))
                        .toList(),
                    onChanged: (v) {
                      if (v == null) return;
                      setDialogState(() {
                        selectedStudentId = v;
                        selectedFeeId = matchingFeeId(v);
                      });
                    },
                  ),
                  const SizedBox(height: 10),
                  if (branchFees.isNotEmpty)
                    DropdownButtonFormField<int>(
                      initialValue: selectedFeeId,
                      decoration: const InputDecoration(labelText: 'هيكل الرسوم المطبق'),
                      items: branchFees
                          .map((f) => DropdownMenuItem<int>(
                                value: int.parse(f['id'].toString()),
                                child: Text('${f['grade_level']} (${f['academic_year']}) — ${f['tuition_amount']} ${f['currency_code']}'),
                              ))
                          .toList(),
                      onChanged: (v) => setDialogState(() => selectedFeeId = v),
                    )
                  else
                    Text(
                      'تنبيه: لا يوجد هيكل رسوم مضاف لهذا الفرع بعد.',
                      style: TextStyle(color: ReviewPalette.of(context).error, fontSize: 12.5),
                    ),
                  const SizedBox(height: 10),
                  CheckboxListTile(
                    contentPadding: EdgeInsets.zero,
                    title: const Text('إضافة رسوم الترحيل والباص'),
                    value: includeTransport,
                    onChanged: (v) => setDialogState(() => includeTransport = v == true),
                  ),
                ],
              ),
            ),
            actions: [
              TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('إلغاء')),
              FilledButton(
                onPressed: () async {
                  try {
                    await ApiClient.instance.createInvoice(
                      selectedStudentId,
                      feeStructureId: selectedFeeId,
                      includeTransport: includeTransport,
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
                child: const Text('إصدار الفاتورة'),
              ),
            ],
          );
        },
      ),
    );
    if (ok == true) _load();
  }

  @override
  Widget build(BuildContext context) => ReviewTheme(
    preferences: staffUiPreferences, lightTheme: AppTheme.light,
    child: Builder(builder: _buildInvoices),
  );

  Widget _buildInvoices(BuildContext context) {
    final palette = ReviewPalette.of(context);
    final canCollect = ApiClient.instance.hasPermission('invoices.manage');
    final canSubmitNotice = ApiClient.instance.hasPermission('notices.submit');

    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'الفواتير والتحصيل', 'Invoices'))),
      floatingActionButton: canCollect
          ? FloatingActionButton.extended(
              backgroundColor: palette.scheme.primary,
              foregroundColor: palette.scheme.onPrimary,
              onPressed: _showCreateInvoiceDialog,
              icon: const Icon(Icons.post_add_outlined),
              label: Text(tr(context, 'إصدار فاتورة', 'Issue invoice')),
            )
          : null,
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : _error != null
              ? Center(child: Text(_error!))
              : _invoices.isEmpty
                  ? Center(child: Text(tr(context, 'لا توجد فواتير مسجلة لهذا النطاق بعد.', 'No invoices in this scope yet.')))
                  : ListView.separated(
                      padding: const EdgeInsets.all(20),
                      itemCount: _invoices.length,
                      separatorBuilder: (_, __) => const SizedBox(height: 12),
                      itemBuilder: (context, i) {
                        final inv = _invoices[i];
                        final status = inv['status']?.toString() ?? 'unpaid';
                        final isPaid = status == 'paid';
                        return ActionCard(
                          icon: CircleAvatar(
                            backgroundColor: isPaid ? palette.academicBg : palette.financeBg,
                            child: Icon(Icons.receipt_long_outlined,
                              color: isPaid ? palette.academicFg : palette.financeFg),
                          ),
                          title: Text(inv['student_name']?.toString() ?? ''),
                          details: [
                            LtrLabel(inv['invoice_number']?.toString() ?? ''),
                            Text(tr(context,
                              'الصافي: ${inv['net_amount']} ${inv['currency_code']} • المدفوع: ${inv['paid_amount']}',
                              'Net: ${inv['net_amount']} ${inv['currency_code']} • Paid: ${inv['paid_amount']}')),
                            if ((inv['branch_name']?.toString() ?? '').isNotEmpty)
                              Text(inv['branch_name'].toString()),
                          ],
                          actions: [
                            InvoicePrintButton(invoice: InvoicePrintData.fromInvoice(inv,
                              institution: ApiClient.instance.institution?['name']?.toString(),
                              logoSource: ApiClient.instance.institution?['logo_url']?.toString())),
                            if (isPaid) Chip(label: Text(tr(context, 'مدفوعة', 'Paid'))),
                            if (!isPaid && canSubmitNotice)
                              OutlinedButton(onPressed: () => _showStaffNoticeDialog(inv),
                                child: Text(tr(context, 'رفع إشعار', 'Send notice'))),
                            if (!isPaid && canCollect)
                              FilledButton(onPressed: () => _showPaymentDialog(inv),
                                child: Text(tr(context, 'تحصيل', 'Record payment'))),
                          ],
                        );
                      },
                    ),
    );
  }
}
