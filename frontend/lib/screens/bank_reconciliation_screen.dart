import 'dart:convert';
import 'dart:typed_data';
import 'package:madar_ui/madar_ui.dart';
import 'package:file_picker/file_picker.dart';
import 'package:flutter/material.dart';
import '../services/api_client.dart';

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
  List<Map<String, dynamic>> _pendingPayments = [];
  Map<String, dynamic> _summary = {'matched': 0, 'unmatched': 0, 'amount_mismatch': 0};
  bool _loading = true;
  bool _saving = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    _tabCtrl = TabController(length: 3, vsync: this);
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
          _pendingPayments = List<Map<String, dynamic>>.from(recData['pending_payments'] as List? ?? []);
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

  Future<void> _confirmMatch(Map<String, dynamic> statement, {int? noticeId}) async {
    final proposedCredit = statement['candidate_student_credit']?.toString();
    final credit = proposedCredit == '0.00' ? null : proposedCredit;
    final split = credit == null ? '' : 'للفاتورة: ${_ltr(statement['candidate_applied_amount'])} • رصيد دائن للطالب: ${_ltr(credit)}\n';
    final agreed = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('تأكيد المطابقة والترحيل'),
        content: Text('${_statementDetails(statement)}\n'
            'الفاتورة: ${_ltr(statement['candidate_invoice_number'])}\n'
            '$split'
            'أكد بعد مراجعة الحساب والمرجع والمبلغ في كشف البنك.'),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('رجوع')),
          FilledButton(onPressed: () => Navigator.pop(ctx, true), child: const Text('تأكيد المطابقة')),
        ],
      ),
    );
    if (agreed != true || !mounted) return;
    try {
      final api = ApiClient.instance;
      final statementId = int.parse(statement['id'].toString());
      final res = noticeId != null
          ? await api.approvePaymentNotice(noticeId, statementId, branchId: widget.branchId, studentCredit: credit)
          : await api.confirmBankPayment(int.parse(statement['pending_payment_id'].toString()), statementId, branchId: widget.branchId, studentCredit: credit);
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text('${res['message']} (${res['receipt_number']})')),
      );
      _load();
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
        );
      }
    }
  }

  String _ltr(Object? value) => '\u2066${value ?? ''}\u2069';

  String _statementDetails(Map<String, dynamic> row) =>
      '${row['bank_name']} • الحساب: ${_ltr(row['bank_account_ref'] ?? 'غير مذكور')}\n'
      'المرجع: ${_ltr(row['reference_no'])}\n'
      'المبلغ: ${_ltr("${row['amount']} ${row['currency_code'] ?? ''}")}\n'
      'تاريخ الكشف: ${_ltr(row['transaction_date'])}';

  Map<String, dynamic>? _noticeCandidate(Map<String, dynamic> notice) {
    final evidence = notice['statement_candidate'];
    if (evidence is! Map<String, dynamic>) return null;
    return {...evidence, 'candidate_invoice_number': notice['invoice_number']};
  }

  bool _canConfirmManually(Map<String, dynamic> notice) =>
      ['finance_manager', 'super_admin'].contains(ApiClient.instance.currentUser?['role']) &&
      notice['manual_confirmation'] is Map<String, dynamic>;

  Future<void> _confirmManually(Map<String, dynamic> notice) async {
    if (_saving || !_canConfirmManually(notice)) return;
    final estimate = notice['manual_confirmation'] as Map<String, dynamic>;
    final credit = estimate['student_credit']?.toString();
    final hasImage = notice['has_receipt_image'] == true;
    final formKey = GlobalKey<FormState>();
    String? evidence;
    String account = '', reason = '';
    final agreed = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(builder: (ctx, update) => AlertDialog(
        title: const Text('تأكيد التحصيل يدوياً'),
        content: SingleChildScrollView(child: Form(
          key: formKey,
          child: Column(mainAxisSize: MainAxisSize.min, crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            Text('الفاتورة: ${_ltr(notice['invoice_number'])}\n'
                'المرجع: ${_ltr(notice['reference_no'])}\n'
                'المبلغ: ${_ltr("${notice['amount']} ${notice['currency_code']}")}'),
            if (credit != null && credit != '0.00')
              Text('للفاتورة: ${_ltr(estimate['applied_amount'])} • رصيد دائن للطالب: ${_ltr(credit)}'),
            const SizedBox(height: 8),
            const Text('أكد فقط بعد التحقق من العملية. سيصدر سند قبض الآن، ويمكن مطابقة الكشف لاحقاً.'),
            DropdownButtonFormField<String>(
              isExpanded: true,
              decoration: const InputDecoration(labelText: 'دليل التحقق'),
              items: [
                if (hasImage) const DropdownMenuItem(value: 'receipt_image', child: Text('راجعت صورة الإيصال المرفقة')),
                const DropdownMenuItem(value: 'branch_account', child: Text('تحققت من القيد في حساب الفرع')),
              ],
              onChanged: (value) => update(() => evidence = value),
              validator: (value) => value == null ? 'اختر دليل التحقق' : null,
            ),
            if (evidence == 'branch_account')
              TextFormField(
                key: const ValueKey('bankAccountRef'),
                initialValue: account,
                decoration: const InputDecoration(labelText: 'رمز حساب الفرع (كما يظهر في الكشف)'),
                maxLength: 64,
                onChanged: (value) => account = value.trim(),
                validator: (_) => account.isEmpty ? 'أدخل رمز الحساب الذي راجعته' : null,
              ),
            TextFormField(
              decoration: const InputDecoration(labelText: 'سبب التأكيد'),
              maxLength: 255,
              onChanged: (value) => reason = value.trim(),
              validator: (_) => reason.length < 5 ? 'دوّن سبب التأكيد' : null,
            ),
          ]),
        )),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('رجوع')),
          FilledButton(onPressed: () {
            if (formKey.currentState!.validate()) Navigator.pop(ctx, true);
          }, child: const Text('تأكيد وإصدار السند')),
        ],
      )),
    );
    if (agreed != true || !mounted || _saving) return;
    await _saveAction(() => ApiClient.instance.confirmPaymentNoticeManually(
      int.parse(notice['id'].toString()), branchId: widget.branchId, evidence: evidence!, reason: reason,
      accountRef: evidence == 'branch_account' ? account : null,
      studentCredit: credit == '0.00' ? null : credit,
    ));
  }

  Future<void> _linkManualPayment(Map<String, dynamic> row) async {
    final agree = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('ربط الكشف بسند القبض الحالي'),
        content: Text('${_statementDetails(row)}\nالسند: ${_ltr(row['manual_candidate_receipt'])}\nلن يتم ترحيل سداد جديد.'),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('رجوع')),
          FilledButton(onPressed: () => Navigator.pop(ctx, true), child: const Text('ربط الكشف')),
        ],
      ),
    );
    if (agree != true || !mounted || _saving) return;
    await _saveAction(() => ApiClient.instance.linkManualBankPayment(
      int.parse(row['id'].toString()), int.parse(row['manual_candidate_payment_id'].toString()), branchId: widget.branchId,
    ));
  }

  Future<void> _saveAction(Future<Map<String, dynamic>> Function() action) async {
    setState(() => _saving = true);
    try {
      final result = await action();
      if (!mounted) return;
      final receipt = result['receipt_number'] == null ? '' : ' (${_ltr(result['receipt_number'])})';
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text('${result['message']}$receipt')));
      await _load();
    } catch (error) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(error.toString().replaceFirst('Exception: ', ''))),
        );
      }
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  Future<void> _reject(int id) async {
    try {
      await ApiClient.instance.rejectPaymentNotice(id, branchId: widget.branchId);
      _load();
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(e.toString())));
      }
    }
  }

  Future<void> _showReceiptAnalysis(Map<String, dynamic> notice) async {
    final analysis = ApiClient.instance.analyzePaymentNoticeReceipt(int.parse(notice['id'].toString()), branchId: widget.branchId);
    await showDialog<void>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('قراءة بيانات الإيصال'),
        content: FutureBuilder<Map<String, dynamic>>(
          future: analysis,
          builder: (ctx, snapshot) {
            if (snapshot.connectionState != ConnectionState.done) {
              return const SizedBox(height: 64, child: Center(child: CircularProgressIndicator()));
            }
            if (snapshot.hasError) return Text(snapshot.error.toString().replaceFirst('Exception: ', ''));
            final result = snapshot.data!;
            if (result['supported'] != true) return const Text('تعذرت قراءة هذا الشكل. راجع الصورة يدوياً.');
            final fields = result['fields'] as Map<String, dynamic>;
            final declared = result['declared'] as Map<String, dynamic>;
            final uncertain = result['uncertain_fields'] as List;
            const titles = <String, String>{
              'reference_no': 'رقم العملية', 'date_time': 'التاريخ والوقت', 'from_account': 'من حساب',
              'to_account': 'إلى حساب', 'recipient': 'اسم المستلم', 'amount': 'المبلغ', 'comment': 'التعليق',
            };
            return SingleChildScrollView(child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                const Text('اقتراح قراءة فقط. لا يثبت التحويل ولا يرحّل سداداً.'),
                if (result['transaction_number_missing'] == true)
                  const Text('رقم العملية غير ظاهر. اطلب صورة الإيصال كاملة أو تحقق من الرقم يدوياً.'),
                if (result['transaction_number_unverified'] == true && result['transaction_number_missing'] != true)
                  const Text('لم يتم التحقق من قراءة رقم العملية. قارنه بالصورة الأصلية.'),
                const SizedBox(height: 8),
                for (final field in titles.entries) ...[
                  Text('${field.value}: ${_ltr(fields[field.key] ?? "غير مقروء / غير ظاهر")}'),
                  if (declared[field.key] != null) Text('المسجل: ${_ltr(declared[field.key])}'),
                  if ((field.key == 'reference_no' && result['reference_mismatch'] == true) ||
                      (field.key == 'amount' && result['amount_mismatch'] == true))
                    Text('غير مطابق. راجع الصورة.', style: TextStyle(color: Theme.of(ctx).colorScheme.error)),
                  if (uncertain.contains(field.key)) const Text('القراءة غير مؤكدة، راجع الصورة.'),
                  const SizedBox(height: 5),
                ],
              ],
            ));
          },
        ),
        actions: [TextButton(onPressed: () => Navigator.pop(ctx), child: const Text('إغلاق'))],
      ),
    );
  }

  Future<void> _showReceiptPreviewDialog(Map<String, dynamic> notice) async {
    final noticeId = int.parse(notice['id'].toString());
    final status = notice['status']?.toString() ?? 'pending';
    final candidate = _noticeCandidate(notice);
    final futureBytes = ApiClient.instance.fetchPaymentNoticeReceiptBytes(noticeId, branchId: widget.branchId);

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
                  style: TextStyle(fontSize: 12.5, color: ReviewPalette.of(context).navySecondary),
                ),
                const SizedBox(height: 12),
                Container(
                  height: 320,
                  decoration: BoxDecoration(
                    color: ReviewPalette.of(context).canvas,
                    borderRadius: BorderRadius.circular(12),
                    border: Border.all(color: ReviewPalette.of(context).borderPrimary),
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
                              style: TextStyle(color: ReviewPalette.of(context).error),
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
            if (_canConfirmManually(notice))
              OutlinedButton(
                onPressed: () { Navigator.pop(ctx); _confirmManually(notice); },
                child: const Text('تأكيد يدوي'),
              ),
            if (candidate != null)
              FilledButton.icon(
                onPressed: () async {
                  Navigator.pop(ctx);
                  await _confirmMatch(candidate, noticeId: noticeId);
                },
                icon: const Icon(Icons.check_circle_outline, size: 18),
                label: const Text('مراجعة المطابقة'),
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
    final amountCtrl = TextEditingController(text: initialRem.toStringAsFixed(2));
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
                            amountCtrl.text = rem.toStringAsFixed(2);
                          });
                        },
                ),
                const SizedBox(height: 10),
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
                          amount: amountCtrl.text.trim(),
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
                  ? SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2, color: ReviewPalette.of(context).onPrimaryAction))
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
    final accountCtrl = TextEditingController();
    final currencyCtrl = TextEditingController();
    DateTime? statementDate;
    bool submitting = false;

    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, update) => AlertDialog(
          title: const Text('استيراد بند من كشف البنك للمراجعة'),
          content: SingleChildScrollView(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                TextField(controller: bankCtrl, decoration: const InputDecoration(labelText: 'اسم البنك')),
                TextField(controller: accountCtrl, decoration: const InputDecoration(labelText: 'رمز الحساب في الكشف')),
                TextField(controller: refCtrl, decoration: const InputDecoration(labelText: 'رقم المرجع البنكي')),
                TextField(controller: amountCtrl, keyboardType: const TextInputType.numberWithOptions(decimal: true), decoration: const InputDecoration(labelText: 'المبلغ')),
                TextField(controller: currencyCtrl, textCapitalization: TextCapitalization.characters, decoration: const InputDecoration(labelText: 'رمز العملة، مثال SDG')),
                const SizedBox(height: 12),
                OutlinedButton.icon(
                  key: const Key('bank-statement-date'),
                  onPressed: submitting ? null : () async {
                    FocusScope.of(ctx).unfocus();
                    final today = DateUtils.dateOnly(DateTime.now());
                    final selected = await showDatePicker(
                      context: ctx,
                      initialDate: statementDate ?? today,
                      firstDate: DateTime(1900),
                      lastDate: DateTime(2100, 12, 31),
                      initialEntryMode: DatePickerEntryMode.calendarOnly,
                      helpText: 'اختر التاريخ المكتوب في كشف البنك',
                    );
                    if (selected != null && ctx.mounted) {
                      update(() => statementDate = selected);
                    }
                  },
                  icon: const Icon(Icons.calendar_today_outlined),
                  label: Text(statementDate == null
                      ? 'اختيار تاريخ الكشف'
                      : 'تاريخ الكشف: ${_ltr(statementDate!.toIso8601String().split('T').first)}'),
                ),
              ],
            ),
          ),
          actions: [
            TextButton(onPressed: submitting ? null : () => Navigator.pop(ctx, false), child: const Text('إلغاء')),
            FilledButton(
              onPressed: submitting || statementDate == null ? null : () async {
                final date = statementDate!.toIso8601String().split('T').first;
                update(() => submitting = true);
                try {
                  final result = await ApiClient.instance.importBankStatement({
                    'branch_id': widget.branchId,
                    'bank_name': bankCtrl.text.trim(),
                    'bank_account_ref': accountCtrl.text.trim(),
                    'currency_code': currencyCtrl.text.trim().toUpperCase(),
                    'entries': [
                      {
                        'reference_no': refCtrl.text.trim(),
                        'amount': amountCtrl.text.trim(),
                        'transaction_date': date,
                      },
                    ],
                  });
                  if (ctx.mounted) Navigator.pop(ctx, true);
                  if (mounted) {
                    ScaffoldMessenger.of(context).showSnackBar(
                      SnackBar(content: Text(result['message'].toString())),
                    );
                  }
                } catch (e) {
                  if (ctx.mounted) {
                    update(() => submitting = false);
                    ScaffoldMessenger.of(ctx).showSnackBar(SnackBar(content: Text(e.toString())));
                  }
                }
              },
              child: const Text('استيراد للمراجعة'),
            ),
          ],
        ),
      ),
    );
    for (final controller in [refCtrl, amountCtrl, bankCtrl, accountCtrl, currencyCtrl]) {
      controller.dispose();
    }
    if (ok == true && mounted) _load();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text('المطابقة البنكية'),
        actions: [
          IconButton(
            tooltip: 'رفع إشعار تحويل بنكي',
            onPressed: _showSubmitNoticeDialog,
            icon: const Icon(Icons.add_photo_alternate_outlined),
          ),
        ],
        bottom: TabBar(
          controller: _tabCtrl,
          isScrollable: true,
          labelColor: ReviewPalette.of(context).onBar,
          unselectedLabelColor: ReviewPalette.of(context).onBarMuted,
          indicatorColor: ReviewPalette.of(context).onBar,
          tabs: [
            Tab(text: 'إشعارات التحويل (${_notices.where((n) => n['status'] == 'pending').length})'),
            const Tab(text: 'كشوف البنك'),
            Tab(text: 'سداد معلّق (${_pendingPayments.length})'),
          ],
        ),
      ),
      floatingActionButton: FloatingActionButton.extended(
        backgroundColor: ReviewPalette.of(context).skyPrimary,
        foregroundColor: ReviewPalette.of(context).onPrimaryAction,
        onPressed: _showImportDialog,
        icon: const Icon(Icons.upload_file_outlined),
        label: const Text('استيراد بند للمراجعة'),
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
                              final candidate = _noticeCandidate(n);
                              return Card(
                                child: Padding(
                                  padding: const EdgeInsets.all(16),
                                  child: Column(
                                    crossAxisAlignment: CrossAxisAlignment.start,
                                    children: [
                                      Wrap(
                                        spacing: 8,
                                        crossAxisAlignment: WrapCrossAlignment.center,
                                        children: [
                                          Text('${n['student_name']} • ${n['invoice_number']}',
                                              style: Theme.of(context).textTheme.titleMedium),
                                          Chip(
                                            label: Text(switch (status) {
                                              'approved' when n['manual_payment_id'] != null && n['match_confirmed'] == true => 'تحصيل يدوي، طُوبق مع الكشف',
                                              'approved' when n['manual_payment_id'] != null => 'تحصيل مؤكد يدوياً، لم يطابق الكشف',
                                              'approved' when n['match_confirmed'] == true => 'مطابق للكشف',
                                              'approved' => 'معتمد',
                                              'rejected' => 'مرفوض',
                                              _ => 'بانتظار التحقق',
                                            }),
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
                                        TextButton.icon(
                                          onPressed: () async { await _showReceiptAnalysis(n); if (mounted) _load(); },
                                          icon: const Icon(Icons.document_scanner_outlined),
                                          label: const Text('قراءة بيانات الإيصال'),
                                        ),
                                      ],
                                      if (status == 'pending') ...[
                                        const SizedBox(height: 12),
                                        if (n['receipt_reference_missing'] == true)
                                          const Text('رقم العملية غير ظاهر في الإيصال المرفق.'),
                                        if (candidate == null) const Text('لا يوجد بند كشف مؤهل للتأكيد.'),
                                        Wrap(
                                          spacing: 10,
                                          children: [
                                            if (candidate != null)
                                              FilledButton.icon(
                                                onPressed: () => _confirmMatch(candidate, noticeId: int.parse(n['id'].toString())),
                                                icon: const Icon(Icons.check_circle_outline, size: 18),
                                                label: const Text('مراجعة المطابقة'),
                                              ),
                                            if (_canConfirmManually(n))
                                              FilledButton.tonal(
                                                onPressed: _saving ? null : () => _confirmManually(n),
                                                child: const Text('تأكيد التحصيل يدوياً'),
                                              ),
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
                              Expanded(child: _statCard('مطابق', _summary['matched'].toString(), ReviewPalette.of(context).academicBg, ReviewPalette.of(context).academicFg)),
                              const SizedBox(width: 12),
                              Expanded(child: _statCard('غير مسجل', _summary['unmatched'].toString(), ReviewPalette.of(context).hrBg, ReviewPalette.of(context).hrFg)),
                              const SizedBox(width: 12),
                              Expanded(child: _statCard('للمراجعة', ((_summary['review'] as int? ?? 0) + (_summary['ready'] as int? ?? 0) + (_summary['amount_mismatch'] as int? ?? 0) + (_summary['manual_link_ready'] as int? ?? 0)).toString(), ReviewPalette.of(context).inventoryBg, ReviewPalette.of(context).inventoryFg)),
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
                                      final label = switch (status) {
                                        'matched' => 'مطابق مؤكد',
                                        'ready' => 'بانتظار التأكيد',
                                        'manual_link_ready' => 'جاهز للربط بسند القبض الحالي',
                                        'amount_mismatch' => 'فرق مبلغ',
                                        'review' => 'للمراجعة',
                                        _ => 'غير مسجل',
                                      };
                                      return Card(
                                        child: ListTile(
                                          title: Text(label),
                                          subtitle: Text(_statementDetails(r)),
                                          trailing: status == 'manual_link_ready'
                                              ? IconButton(
                                                  tooltip: 'ربط الكشف بسند القبض الحالي',
                                                  icon: const Icon(Icons.link),
                                                  onPressed: _saving ? null : () => _linkManualPayment(r),
                                                )
                                              : status == 'ready' && r['pending_payment_id'] != null
                                              ? IconButton(
                                                  tooltip: 'مراجعة المطابقة',
                                                  icon: const Icon(Icons.fact_check_outlined),
                                                  onPressed: () => _confirmMatch(r),
                                                )
                                              : null,
                                        ),
                                      );
                                    },
                                  ),
                          ),
                        ],
                      ),
                    ),
                    _pendingPayments.isEmpty
                        ? const Center(child: Text('لا توجد دفعات مباشرة معلّقة.'))
                        : ListView.builder(
                            padding: const EdgeInsets.all(16),
                            itemCount: _pendingPayments.length,
                            itemBuilder: (context, i) {
                              final payment = _pendingPayments[i];
                              return Card(child: ListTile(
                                title: Text('فاتورة ${payment['invoice_number']} • ${payment['amount']} ${payment['currency_code']}'),
                                subtitle: Text('المرجع: ${payment['reference_no']}\nبانتظار المطابقة في تبويب كشوف البنك. لم يرحّل السداد.'),
                              ));
                            },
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
          Text(val, style: TextStyle(fontSize: 22, fontWeight: FontWeight.w700, color: ReviewPalette.of(context).navyPrimary)),
        ],
      ),
    );
  }
}
