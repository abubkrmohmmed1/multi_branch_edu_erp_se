import 'dart:convert';
import 'dart:typed_data';
import 'package:file_picker/file_picker.dart';
import 'package:flutter/material.dart';
import '../services/api_client.dart';
import '../theme/app_theme.dart';

class BankReconciliationScreen extends StatefulWidget {
  final int branchId;
  const BankReconciliationScreen({super.key, required this.branchId});

  @override
  State<BankReconciliationScreen> createState() => _BankReconciliationScreenState();
}

class _BankReconciliationScreenState extends State<BankReconciliationScreen> with SingleTickerProviderStateMixin {
  late final TabController _tabCtrl;
  List<Map<String, dynamic>> _notices = [];
  List<Map<String, dynamic>> _rows = [];
  Map<String, dynamic> _summary = {'matched': 0, 'unmatched': 0, 'amount_mismatch': 0};
  bool _loading = true;
  String? _error;

  @override
  void initState() {
    super.initState();
    _tabCtrl = TabController(length: 2, vsync: this);
    _load();
  }

  @override
  void dispose() {
    _tabCtrl.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final recData = await ApiClient.instance.fetchBankReconciliations(branchId: widget.branchId);
      final notices = await ApiClient.instance.fetchPaymentNotices(branchId: widget.branchId);
      if (mounted) {
        setState(() {
          _rows = List<Map<String, dynamic>>.from(recData['data'] as List);
          _summary = Map<String, dynamic>.from(recData['summary'] as Map);
          _notices = notices;
        });
      }
    } catch (e) {
      if (mounted) setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _approve(int id) async {
    try {
      final res = await ApiClient.instance.approvePaymentNotice(id);
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text('${res['message']} (${res['receipt_number']})')),
        );
      }
      _load();
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
        );
      }
    }
  }

  Future<void> _reject(int id) async {
    try {
      await ApiClient.instance.rejectPaymentNotice(id);
      _load();
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(e.toString())));
      }
    }
  }

  Future<void> _showReceiptPreviewDialog(Map<String, dynamic> notice) async {
    final noticeId = int.parse(notice['id'].toString());
    final status = notice['status']?.toString() ?? 'pending';
    final futureBytes = ApiClient.instance.fetchPaymentNoticeReceiptBytes(noticeId);

    await showDialog(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text('إيصال التحويل — ${notice['invoice_number'] ?? ''}'),
        content: SizedBox(
          width: 480,
          child: SingleChildScrollView(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Text(
                  '${notice['student_name'] ?? ''} • المبلغ: ${notice['amount']} ${notice['currency_code'] ?? ''}',
                  style: const TextStyle(fontWeight: FontWeight.w700),
                ),
                Text(
                  '${notice['bank_name'] ?? ''} • مرجع: ${notice['reference_no'] ?? ''}',
                  style: const TextStyle(fontSize: 12.5, color: AppTheme.navySecondary),
                ),
                const SizedBox(height: 12),
                Container(
                  height: 320,
                  decoration: BoxDecoration(
                    color: AppTheme.canvas,
                    borderRadius: BorderRadius.circular(12),
                    border: Border.all(color: AppTheme.borderPrimary),
                  ),
                  child: FutureBuilder<Uint8List>(
                    future: futureBytes,
                    builder: (context, snapshot) {
                      if (snapshot.connectionState == ConnectionState.waiting) {
                        return const Center(child: CircularProgressIndicator());
                      }
                      if (snapshot.hasError) {
                        return Center(
                          child: Padding(
                            padding: const EdgeInsets.all(16),
                            child: Text(
                              snapshot.error.toString().replaceFirst('Exception: ', ''),
                              style: const TextStyle(color: AppTheme.error),
                            ),
                          ),
                        );
                      }
                      final bytes = snapshot.data;
                      if (bytes == null || bytes.isEmpty) {
                        return const Center(child: Text('لا توجد بيانات صورة صالحة.'));
                      }
                      return ClipRRect(
                        borderRadius: BorderRadius.circular(12),
                        child: InteractiveViewer(
                          minScale: 0.7,
                          maxScale: 4.0,
                          child: Image.memory(bytes, fit: BoxFit.contain),
                        ),
                      );
                    },
                  ),
                ),
              ],
            ),
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx), child: const Text('إغلاق')),
          if (status == 'pending') ...[
            OutlinedButton(
              onPressed: () async {
                Navigator.pop(ctx);
                await _reject(noticeId);
              },
              child: const Text('رفض'),
            ),
            FilledButton.icon(
              onPressed: () async {
                Navigator.pop(ctx);
                await _approve(noticeId);
              },
              icon: const Icon(Icons.check_circle_outline, size: 18),
              label: const Text('اعتماد وإصدار سند قبض'),
            ),
          ],
        ],
      ),
    );
  }

  Future<void> _showSubmitNoticeDialog() async {
    List<Map<String, dynamic>> invoices = [];
    try {
      invoices = await ApiClient.instance.fetchInvoices(branchId: widget.branchId);
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
        );
      }
      return;
    }
    if (!mounted) return;
    final openInvoices = invoices.where((inv) => inv['status'] != 'paid').toList();
    if (openInvoices.isEmpty) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('لا توجد فواتير غير مدفوعة حالياً لرفع إشعار لها.')),
      );
      return;
    }

    int selectedInvoiceId = int.parse(openInvoices.first['id'].toString());
    final firstInv = openInvoices.first;
    final initialRem = (num.parse(firstInv['net_amount'].toString()) - num.parse(firstInv['paid_amount'].toString())).toDouble();
    final amountCtrl = TextEditingController(text: initialRem.toStringAsFixed(0));
    final refCtrl = TextEditingController();
    Uint8List? receiptBytes;
    String? receiptBase64;
    String? receiptName;
    bool submitting = false;

    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, setDialogState) => AlertDialog(
          title: const Text('رفع إشعار تحويل بنكي (بنكك)'),
          content: SingleChildScrollView(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                DropdownButtonFormField<int>(
                  initialValue: selectedInvoiceId,
                  decoration: const InputDecoration(labelText: 'الفاتورة'),
                  items: openInvoices
                      .map((inv) => DropdownMenuItem<int>(
                            value: int.parse(inv['id'].toString()),
                            child: Text('${inv['invoice_number']} — ${inv['student_name'] ?? ''}'),
                          ))
                      .toList(),
                  onChanged: submitting
                      ? null
                      : (v) {
                          if (v == null) return;
                          final inv = openInvoices.firstWhere((e) => int.parse(e['id'].toString()) == v);
                          final rem = (num.parse(inv['net_amount'].toString()) - num.parse(inv['paid_amount'].toString())).toDouble();
                          setDialogState(() {
                            selectedInvoiceId = v;
                            amountCtrl.text = rem.toStringAsFixed(0);
                          });
                        },
                ),
                const SizedBox(height: 10),
                TextField(
                  controller: amountCtrl,
                  keyboardType: TextInputType.number,
                  decoration: const InputDecoration(labelText: 'المبلغ المحوّل'),
                ),
                const SizedBox(height: 10),
                TextField(
                  controller: refCtrl,
                  decoration: const InputDecoration(labelText: 'رقم مرجع العملية (بنكك)'),
                ),
                const SizedBox(height: 12),
                OutlinedButton.icon(
                  onPressed: submitting
                      ? null
                      : () async {
                          final file = await FilePicker.pickFile(
                            type: FileType.custom,
                            allowedExtensions: ['png', 'jpg', 'jpeg', 'webp'],
                          );
                          if (file == null) return;
                          final bytes = await file.readAsBytes();
                          if (bytes.isEmpty) return;
                          if (bytes.length > 3 * 1024 * 1024) {
                            if (ctx.mounted) {
                              ScaffoldMessenger.of(ctx).showSnackBar(
                                const SnackBar(content: Text('حجم صورة الإيصال يجب ألا يتجاوز 3 ميجابايت.')),
                              );
                            }
                            return;
                          }
                          final ext = (file.extension ?? 'png').toLowerCase();
                          final mime = switch (ext) {
                            'jpg' || 'jpeg' => 'image/jpeg',
                            'webp' => 'image/webp',
                            _ => 'image/png',
                          };
                          setDialogState(() {
                            receiptBytes = bytes;
                            receiptName = file.name;
                            receiptBase64 = 'data:$mime;base64,${base64Encode(bytes)}';
                          });
                        },
                  icon: const Icon(Icons.receipt_long_outlined),
                  label: Text(receiptName == null ? 'إرفاق صورة الإيصال (اختياري)' : 'تغيير الإيصال: $receiptName'),
                ),
                if (receiptBytes != null) ...[
                  const SizedBox(height: 8),
                  SizedBox(
                    height: 110,
                    child: Image.memory(receiptBytes!, fit: BoxFit.contain),
                  ),
                ],
              ],
            ),
          ),
          actions: [
            TextButton(onPressed: submitting ? null : () => Navigator.pop(ctx, false), child: const Text('إلغاء')),
            FilledButton(
              onPressed: submitting
                  ? null
                  : () async {
                      setDialogState(() => submitting = true);
                      try {
                        final res = await ApiClient.instance.submitStaffPaymentNotice(
                          invoiceId: selectedInvoiceId,
                          amount: double.tryParse(amountCtrl.text) ?? 0,
                          referenceNo: refCtrl.text.trim(),
                          receiptImageBase64: receiptBase64,
                        );
                        if (ctx.mounted) Navigator.pop(ctx, true);
                        if (mounted) {
                          ScaffoldMessenger.of(context).showSnackBar(
                            SnackBar(content: Text(res['message']?.toString() ?? 'تم رفع الإشعار')),
                          );
                        }
                      } catch (e) {
                        if (ctx.mounted) setDialogState(() => submitting = false);
                        if (mounted) {
                          ScaffoldMessenger.of(context).showSnackBar(
                            SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
                          );
                        }
                      }
                    },
              child: submitting
                  ? const SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
                  : const Text('رفع للمطابقة'),
            ),
          ],
        ),
      ),
    );
    amountCtrl.dispose();
    refCtrl.dispose();
    if (ok == true) _load();
  }

  Future<void> _showImportDialog() async {
    final refCtrl = TextEditingController();
    final amountCtrl = TextEditingController();
    final bankCtrl = TextEditingController(text: 'بنك الخرطوم - بنكك');

    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('استيراد بند كشف حساب بنكي للمطابقة'),
        content: SingleChildScrollView(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              TextField(controller: bankCtrl, decoration: const InputDecoration(labelText: 'اسم البنك')),
              const SizedBox(height: 10),
              TextField(controller: refCtrl, decoration: const InputDecoration(labelText: 'رقم المرجع البنكي')),
              const SizedBox(height: 10),
              TextField(controller: amountCtrl, keyboardType: TextInputType.number, decoration: const InputDecoration(labelText: 'المبلغ')),
            ],
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('إلغاء')),
          FilledButton(
            onPressed: () async {
              try {
                await ApiClient.instance.importBankStatement({
                  'branch_id': widget.branchId,
                  'bank_name': bankCtrl.text.trim(),
                  'entries': [
                    {
                      'reference_no': refCtrl.text.trim(),
                      'amount': double.tryParse(amountCtrl.text) ?? 0,
                      'transaction_date': DateTime.now().toIso8601String().split('T').first,
                    },
                  ],
                });
                if (ctx.mounted) Navigator.pop(ctx, true);
              } catch (e) {
                if (ctx.mounted) {
                  ScaffoldMessenger.of(ctx).showSnackBar(SnackBar(content: Text(e.toString())));
                }
              }
            },
            child: const Text('مطابقة الآن'),
          ),
        ],
      ),
    );
    if (ok == true) _load();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text('المطابقة البنكية واعتماد التحويلات'),
        actions: [
          IconButton(
            tooltip: 'رفع إشعار تحويل بنكي',
            onPressed: _showSubmitNoticeDialog,
            icon: const Icon(Icons.add_photo_alternate_outlined),
          ),
        ],
        bottom: TabBar(
          controller: _tabCtrl,
          labelColor: Colors.white,
          unselectedLabelColor: Colors.white70,
          indicatorColor: Colors.white,
          tabs: [
            Tab(text: 'إشعارات التحويل (${_notices.where((n) => n['status'] == 'pending').length})'),
            const Tab(text: 'مطابقة كشوف البنك'),
          ],
        ),
      ),
      floatingActionButton: FloatingActionButton.extended(
        backgroundColor: AppTheme.skyPrimary,
        foregroundColor: Colors.white,
        onPressed: _showImportDialog,
        icon: const Icon(Icons.upload_file_outlined),
        label: const Text('استيراد ومطابقة بند'),
      ),
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : _error != null
              ? Center(child: Text(_error!))
              : TabBarView(
                  controller: _tabCtrl,
                  children: [
                    _notices.isEmpty
                        ? const Center(child: Text('لا توجد إشعارات تحويل مرفوعة حالياً.'))
                        : ListView.separated(
                            padding: const EdgeInsets.all(20),
                            itemCount: _notices.length,
                            separatorBuilder: (_, __) => const SizedBox(height: 12),
                            itemBuilder: (context, i) {
                              final n = _notices[i];
                              final status = n['status']?.toString() ?? 'pending';
                              return Card(
                                child: Padding(
                                  padding: const EdgeInsets.all(16),
                                  child: Column(
                                    crossAxisAlignment: CrossAxisAlignment.start,
                                    children: [
                                      Row(
                                        mainAxisAlignment: MainAxisAlignment.spaceBetween,
                                        children: [
                                          Text('${n['student_name']} • ${n['invoice_number']}',
                                              style: Theme.of(context).textTheme.titleMedium),
                                          Chip(
                                            label: Text(status == 'approved'
                                                ? 'معتمد'
                                                : (status == 'rejected' ? 'مرفوض' : 'بانتظار المطابقة')),
                                          ),
                                        ],
                                      ),
                                      const SizedBox(height: 6),
                                      Text('ولي الأمر: ${n['guardian_name']} • المبلغ: ${n['amount']} ${n['currency_code']}'),
                                      Text('${n['bank_name']} • مرجع العملية: ${n['reference_no']}'),
                                      if (n['has_receipt_image'] == true) ...[
                                        const SizedBox(height: 8),
                                        OutlinedButton.icon(
                                          onPressed: () => _showReceiptPreviewDialog(n),
                                          icon: const Icon(Icons.receipt_long_outlined, size: 18),
                                          label: const Text('عرض الإيصال'),
                                        ),
                                      ],
                                      if (status == 'pending') ...[
                                        const SizedBox(height: 12),
                                        Row(
                                          children: [
                                            FilledButton.icon(
                                              onPressed: () => _approve(int.parse(n['id'].toString())),
                                              icon: const Icon(Icons.check_circle_outline, size: 18),
                                              label: const Text('اعتماد وإصدار سند قبض'),
                                            ),
                                            const SizedBox(width: 10),
                                            OutlinedButton(
                                              onPressed: () => _reject(int.parse(n['id'].toString())),
                                              child: const Text('رفض'),
                                            ),
                                          ],
                                        ),
                                      ],
                                    ],
                                  ),
                                ),
                              );
                            },
                          ),
                    Padding(
                      padding: const EdgeInsets.all(20),
                      child: Column(
                        children: [
                          Row(
                            children: [
                              Expanded(child: _statCard('مطابق', _summary['matched'].toString(), AppTheme.academicBg, AppTheme.academicFg)),
                              const SizedBox(width: 12),
                              Expanded(child: _statCard('غير مسجل', _summary['unmatched'].toString(), AppTheme.hrBg, AppTheme.hrFg)),
                              const SizedBox(width: 12),
                              Expanded(child: _statCard('فرق مبلغ', _summary['amount_mismatch'].toString(), AppTheme.inventoryBg, AppTheme.inventoryFg)),
                            ],
                          ),
                          const SizedBox(height: 16),
                          Expanded(
                            child: _rows.isEmpty
                                ? const Center(child: Text('لا توجد كشوف بنكية مستوردة بعد.'))
                                : ListView.separated(
                                    itemCount: _rows.length,
                                    separatorBuilder: (_, __) => const SizedBox(height: 10),
                                    itemBuilder: (context, i) {
                                      final r = _rows[i];
                                      final status = r['match_status']?.toString() ?? 'unmatched';
                                      return Card(
                                        child: ListTile(
                                          title: Text('${r['bank_name']} • مرجع: ${r['reference_no']}'),
                                          subtitle: Text('المبلغ: ${r['amount']} • التاريخ: ${r['transaction_date']}'),
                                          trailing: Chip(
                                            label: Text(status == 'matched' ? 'مطابق' : (status == 'amount_mismatch' ? 'فرق مبلغ' : 'غير مسجل')),
                                          ),
                                        ),
                                      );
                                    },
                                  ),
                          ),
                        ],
                      ),
                    ),
                  ],
                ),
    );
  }

  Widget _statCard(String label, String val, Color bg, Color fg) {
    return Container(
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(color: bg, borderRadius: BorderRadius.circular(12)),
      child: Column(
        children: [
          Text(label, style: TextStyle(color: fg, fontWeight: FontWeight.w600)),
          const SizedBox(height: 4),
          Text(val, style: const TextStyle(fontSize: 22, fontWeight: FontWeight.w700, color: AppTheme.navyPrimary)),
        ],
      ),
    );
  }
}
