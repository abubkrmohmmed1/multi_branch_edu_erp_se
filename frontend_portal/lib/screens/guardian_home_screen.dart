import 'dart:convert';
import 'dart:typed_data';
import 'package:file_picker/file_picker.dart';
import 'package:flutter/material.dart';
import '../main.dart';
import '../services/portal_api_client.dart';
import '../theme/app_theme.dart';
import '../widgets/institution_logo.dart';
import 'portal_login_screen.dart';

class GuardianHomeScreen extends StatefulWidget {
  const GuardianHomeScreen({super.key});

  @override
  State<GuardianHomeScreen> createState() => _GuardianHomeScreenState();
}

class _GuardianHomeScreenState extends State<GuardianHomeScreen> {
  int _tabIndex = 0;
  int _selectedChildIdx = 0;
  List<Map<String, dynamic>> _students = [];
  List<Map<String, dynamic>> _invoices = [];
  List<Map<String, dynamic>> _attendances = [];
  List<Map<String, dynamic>> _grades = [];
  List<Map<String, dynamic>> _behaviors = [];
  List<Map<String, dynamic>> _notices = [];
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
      final data = await PortalApiClient.instance.fetchOverview();
      if (mounted) {
        setState(() {
          _students = List<Map<String, dynamic>>.from(data['students'] as List? ?? []);
          _invoices = List<Map<String, dynamic>>.from(data['invoices'] as List? ?? []);
          _attendances = List<Map<String, dynamic>>.from(data['attendances'] as List? ?? []);
          _grades = List<Map<String, dynamic>>.from(data['grades'] as List? ?? []);
          _behaviors = List<Map<String, dynamic>>.from(data['behaviors'] as List? ?? []);
          _notices = List<Map<String, dynamic>>.from(data['payment_notices'] as List? ?? []);
        });
      }
    } catch (e) {
      if (mounted) {
        setState(() {
          _error = e.toString().replaceFirst('Exception: ', '');
        });
      }
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _showBankakNoticeDialog(Map<String, dynamic> inv) async {
    final refCtrl = TextEditingController();
    final amountCtrl = TextEditingController(
      text: (num.parse(inv['net_amount'].toString()) - num.parse(inv['paid_amount'].toString())).toStringAsFixed(2),
    );
    Uint8List? receiptBytes;
    String? receiptBase64;
    String? receiptName;
    bool submitting = false;

    await showDialog(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, setDialogState) => AlertDialog(
          title: Text('إرسال إشعار تحويل بنكي — ${inv['invoice_number']}'),
          content: SingleChildScrollView(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.stretch,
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
                          if (bytes.isEmpty) {
                            if (ctx.mounted) {
                              ScaffoldMessenger.of(ctx).showSnackBar(
                                const SnackBar(content: Text('تعذر قراءة ملف الصورة المختار.')),
                              );
                            }
                            return;
                          }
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
                  label: Text(receiptName == null ? 'إرفاق صورة الإيصال (اختياري • حد أقصى 3MB)' : 'تغيير الإيصال: $receiptName'),
                ),
                if (receiptBytes != null) ...[
                  const SizedBox(height: 8),
                  ClipRRect(
                    borderRadius: BorderRadius.circular(8),
                    child: Container(
                      height: 120,
                      color: AppTheme.canvas,
                      child: Stack(
                        alignment: Alignment.topLeft,
                        children: [
                          Center(child: Image.memory(receiptBytes!, fit: BoxFit.contain)),
                          IconButton(
                            tooltip: 'إزالة الصورة',
                            icon: const Icon(Icons.close, size: 18, color: AppTheme.error),
                            onPressed: () => setDialogState(() {
                              receiptBytes = null;
                              receiptBase64 = null;
                              receiptName = null;
                            }),
                          ),
                        ],
                      ),
                    ),
                  ),
                ],
              ],
            ),
          ),
          actions: [
            TextButton(
              onPressed: submitting ? null : () => Navigator.pop(ctx),
              child: const Text('إلغاء'),
            ),
            FilledButton(
              style: FilledButton.styleFrom(backgroundColor: AppTheme.skyPrimary),
              onPressed: submitting
                  ? null
                  : () async {
                      final ref = refCtrl.text.trim();
                      final amount = double.tryParse(amountCtrl.text) ?? 0;
                      if (ref.isEmpty || amount <= 0) {
                        if (mounted) {
                          ScaffoldMessenger.of(context).showSnackBar(
                            const SnackBar(content: Text('يرجى إدخال المبلغ ورقم مرجع العملية')),
                          );
                        }
                        return;
                      }
                      setDialogState(() => submitting = true);
                      try {
                        final msg = await PortalApiClient.instance.submitPaymentNotice(
                          invoiceId: int.parse(inv['id'].toString()),
                          amount: amountCtrl.text.trim(),
                          referenceNo: ref,
                          receiptImageBase64: receiptBase64,
                        );
                        if (ctx.mounted) Navigator.pop(ctx);
                        if (mounted) {
                          ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(msg)));
                          _load();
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
                  : const Text('إرسال للمطابقة'),
            ),
          ],
        ),
      ),
    );
    refCtrl.dispose();
    amountCtrl.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final name = PortalApiClient.instance.currentUser?['name']?.toString() ?? 'ولي الأمر';
    final instName = PortalApiClient.instance.institution?['name']?.toString() ?? 'بوابة الأسرة';
    final logoUrl = PortalApiClient.instance.institution?['logo_url']?.toString();
    final selectedStudent = _students.isNotEmpty ? _students[_selectedChildIdx] : null;
    final selectedId = selectedStudent?['id'];

    final childInvoices = _invoices.where((i) => i['student_id'] == selectedId || i['student_id'] == null).toList();
    final childAttendance = _attendances.where((a) => a['student_id'] == selectedId || a['student_id'] == null).toList();
    final childGrades = _grades.where((g) => g['student_id'] == selectedId || g['student_id'] == null).toList();

    return Scaffold(
      appBar: AppBar(
        backgroundColor: AppTheme.skyPrimary,
        foregroundColor: Colors.white,
        title: Row(
          children: [
            InstitutionLogo(logoUrl: logoUrl, size: 32, borderRadius: 8),
            const SizedBox(width: 10),
            Expanded(
              child: Text(
                '$instName — $name',
                overflow: TextOverflow.ellipsis,
              ),
            ),
          ],
        ),
        actions: [
          IconButton(
            tooltip: 'AR / EN',
            onPressed: () {
              portalAppLocale.value = portalAppLocale.value.languageCode == 'ar'
                  ? const Locale('en')
                  : const Locale('ar');
            },
            icon: const Icon(Icons.language_outlined),
          ),
          IconButton(
            onPressed: () {
              PortalApiClient.instance.logout();
              Navigator.of(context).pushReplacement(
                MaterialPageRoute(builder: (_) => const PortalLoginScreen()),
              );
            },
            icon: const Icon(Icons.logout_rounded),
          ),
        ],
      ),
      bottomNavigationBar: NavigationBar(
        selectedIndex: _tabIndex,
        onDestinationSelected: (i) => setState(() => _tabIndex = i),
        destinations: const [
          NavigationDestination(icon: Icon(Icons.home_outlined), label: 'الرئيسية'),
          NavigationDestination(icon: Icon(Icons.receipt_long_outlined), label: 'الأقساط'),
          NavigationDestination(icon: Icon(Icons.school_outlined), label: 'الأكاديمية'),
          NavigationDestination(icon: Icon(Icons.notifications_outlined), label: 'الإشعارات'),
        ],
      ),
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : _error != null
              ? Center(
                  child: Padding(
                    padding: const EdgeInsets.all(24),
                    child: Column(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        Text(_error!, textAlign: TextAlign.center, style: const TextStyle(color: AppTheme.error)),
                        const SizedBox(height: 12),
                        FilledButton.icon(
                          onPressed: _load,
                          icon: const Icon(Icons.refresh),
                          label: const Text('إعادة المحاولة'),
                        ),
                      ],
                    ),
                  ),
                )
              : ListView(
              padding: const EdgeInsets.all(20),
              children: [
                if (_students.isNotEmpty) ...[
                  SingleChildScrollView(
                    scrollDirection: Axis.horizontal,
                    child: Row(
                      children: List.generate(_students.length, (idx) {
                        final st = _students[idx];
                        return Padding(
                          padding: const EdgeInsets.only(left: 8),
                          child: ChoiceChip(
                            label: Text(st['full_name']?.toString() ?? ''),
                            selected: _selectedChildIdx == idx,
                            onSelected: (_) => setState(() => _selectedChildIdx = idx),
                          ),
                        );
                      }),
                    ),
                  ),
                  const SizedBox(height: 16),
                ],
                if (_tabIndex == 0) ...[
                  Card(
                    child: ListTile(
                      leading: const CircleAvatar(
                        backgroundColor: AppTheme.academicBg,
                        child: Icon(Icons.person_outline, color: AppTheme.academicFg),
                      ),
                      title: Text(selectedStudent?['full_name']?.toString() ?? 'لا يوجد أبناء'),
                      subtitle: Text(
                        '${selectedStudent?['branch_name'] ?? ''} • ${selectedStudent?['grade_level'] ?? ''}'
                        '${selectedStudent?['transport_route_name'] != null ? ' • الباص: ${selectedStudent!['transport_route_name']}' : ''}',
                      ),
                    ),
                  ),
                  const SizedBox(height: 12),
                  Card(
                    child: ListTile(
                      leading: const CircleAvatar(
                        backgroundColor: AppTheme.financeBg,
                        child: Icon(Icons.payments_outlined, color: AppTheme.financeFg),
                      ),
                      title: Text(
                        'الفواتير النشطة: ${childInvoices.length} • إشعارات الدفع: ${selectedStudent == null ? _notices.length : _notices.where((n) => childInvoices.any((i) => i['id']?.toString() == n['invoice_id']?.toString())).length}',
                      ),
                      subtitle: const Text('يمكنك رفع إشعار تحويل بنكك من تبويب الأقساط ليطابقه المحاسب'),
                    ),
                  ),
                  if (_behaviors.where((b) => selectedStudent == null || b['student_id']?.toString() == selectedStudent['id']?.toString()).isNotEmpty) ...[
                    const SizedBox(height: 12),
                    ..._behaviors
                        .where((b) => selectedStudent == null || b['student_id']?.toString() == selectedStudent['id']?.toString())
                        .take(2)
                        .map((b) => Card(
                          child: ListTile(
                            leading: const CircleAvatar(
                              backgroundColor: AppTheme.hrBg,
                              child: Icon(Icons.star_outline, color: AppTheme.hrFg),
                            ),
                            title: Text(b['title']?.toString() ?? ''),
                            subtitle: const Text('ملاحظة سلوكية من المعلم'),
                          ),
                        )),
                  ],
                ],
                if (_tabIndex == 1)
                  ...childInvoices.map((inv) => Card(
                        child: ListTile(
                          leading: const CircleAvatar(
                            backgroundColor: AppTheme.financeBg,
                            child: Icon(Icons.receipt_long_outlined, color: AppTheme.financeFg),
                          ),
                          title: Text('فاتورة ${inv['invoice_number']}'),
                          subtitle: Text('الإجمالي: ${inv['net_amount']} ${inv['currency_code']} • المدفوع: ${inv['paid_amount']}'),
                          trailing: inv['status'] == 'paid'
                              ? const Chip(label: Text('مدفوعة'))
                              : FilledButton(
                                  style: FilledButton.styleFrom(backgroundColor: AppTheme.skyPrimary),
                                  onPressed: () => _showBankakNoticeDialog(inv),
                                  child: const Text('إشعار بنكك'),
                                ),
                        ),
                      )),
                if (_tabIndex == 2) ...[
                  Text('الدرجات (${childGrades.length})', style: Theme.of(context).textTheme.titleMedium),
                  const SizedBox(height: 8),
                  ...childGrades.map((g) => Card(
                        child: ListTile(
                          title: Text(g['subject_name']?.toString() ?? ''),
                          trailing: Text('${g['score']} / ${g['max_score']} (${g['grade_letter']})'),
                        ),
                      )),
                  const SizedBox(height: 16),
                  Text('الحضور الأخير (${childAttendance.length})', style: Theme.of(context).textTheme.titleMedium),
                  const SizedBox(height: 8),
                  ...childAttendance.map((a) => Card(
                        child: ListTile(
                          title: Text('التاريخ: ${a['attendance_date']}'),
                          trailing: Text(a['status'] == 'present' ? 'حاضر' : (a['status'] == 'absent' ? 'غائب' : a['status'].toString())),
                        ),
                      )),
                ],
                if (_tabIndex == 3) ...[
                  Text('إشعارات التحويل والحضور (${_notices.length})', style: Theme.of(context).textTheme.titleMedium),
                  const SizedBox(height: 8),
                  if (_notices.isEmpty && childAttendance.where((a) => a['status'] == 'absent' || a['status'] == 'late').isEmpty)
                    const Card(
                      child: ListTile(
                        leading: CircleAvatar(
                          backgroundColor: AppTheme.hrBg,
                          child: Icon(Icons.notifications_none_outlined, color: AppTheme.hrFg),
                        ),
                        title: Text('لا توجد إشعارات أو تنبيهات جديدة'),
                        subtitle: Text('تظهر هنا حالات مطابقة إشعارات بنكك وتنبيهات الغياب والتأخير فور صدورها.'),
                      ),
                    )
                  else ...[
                    ..._notices.map((n) {
                      final st = n['status']?.toString() ?? 'pending';
                      final statusLabel = switch (st) {
                        'approved' when n['match_confirmed'] == true => 'تم تأكيد المطابقة ✅',
                        'approved' => 'اعتماد سابق، المطابقة غير مؤكدة في النظام الجديد',
                        'rejected' => 'مرفوض من المحاسب ❌',
                        _ => 'قيد المراجعة والمطابقة ⏳',
                      };
                      return Card(
                        child: ListTile(
                          leading: CircleAvatar(
                            backgroundColor: st == 'approved' ? AppTheme.academicBg : AppTheme.financeBg,
                            child: Icon(
                              Icons.account_balance_wallet_outlined,
                              color: st == 'approved' ? AppTheme.academicFg : AppTheme.financeFg,
                            ),
                          ),
                          title: Text('إشعار بنكك — مرجع: ${n['reference_no']}'),
                          subtitle: Text('المبلغ: ${n['amount']} • ${n['bank_name'] ?? ''}'),
                          trailing: Chip(label: Text(statusLabel)),
                        ),
                      );
                    }),
                    ...childAttendance
                        .where((a) => a['status'] == 'absent' || a['status'] == 'late')
                        .map((a) => Card(
                              child: ListTile(
                                leading: const CircleAvatar(
                                  backgroundColor: AppTheme.hrBg,
                                  child: Icon(Icons.event_busy_outlined, color: AppTheme.hrFg),
                                ),
                                title: Text(a['status'] == 'absent' ? 'تنبيه غياب عن المدرسة' : 'تنبيه تأخير صباحي'),
                                subtitle: Text('التاريخ: ${a['attendance_date']}'),
                              ),
                            )),
                  ],
                ],
              ],
            ),
    );
  }
}
