import 'dart:math';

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
      final list =
          await ApiClient.instance.fetchInvoices(branchId: widget.branchId);
      if (mounted) setState(() => _invoices = list);
    } catch (e) {
      if (mounted)
        setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _showPaymentDialog(Map<String, dynamic> inv) async {
    final remaining = (num.parse(inv['net_amount'].toString()) -
            num.parse(inv['paid_amount'].toString()))
        .toDouble();
    final amountCtrl =
        TextEditingController(text: remaining.toStringAsFixed(2));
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
                keyboardType:
                    const TextInputType.numberWithOptions(decimal: true),
                decoration:
                    InputDecoration(labelText: 'المبلغ (المتبقي: $remaining)'),
              ),
              const SizedBox(height: 10),
              DropdownButtonFormField<String>(
                initialValue: channel,
                decoration: const InputDecoration(labelText: 'قناة الدفع'),
                items: const [
                  DropdownMenuItem(value: 'bankak', child: Text('تحويل بنكك')),
                  DropdownMenuItem(value: 'cash', child: Text('نقدي بالخزينة')),
                  DropdownMenuItem(
                      value: 'bank_transfer', child: Text('تحويل بنكي آخر')),
                  DropdownMenuItem(value: 'cheque', child: Text('شيك')),
                ],
                onChanged: (v) => channel = v ?? 'bankak',
              ),
              const SizedBox(height: 10),
              TextField(
                controller: refCtrl,
                decoration: const InputDecoration(
                    labelText: 'رقم المرجع / الإشعار البنكي'),
              ),
            ],
          ),
        ),
        actions: [
          TextButton(
              onPressed: () => Navigator.pop(ctx, false),
              child: const Text('إلغاء')),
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
                    content: Text(
                        result['message']?.toString() ?? 'تم إصدار سند القبض.'),
                  ));
                }
              } catch (e) {
                if (ctx.mounted) {
                  ScaffoldMessenger.of(ctx).showSnackBar(
                    SnackBar(
                        content:
                            Text(e.toString().replaceFirst('Exception: ', ''))),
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
    final remaining = (num.parse(inv['net_amount'].toString()) -
            num.parse(inv['paid_amount'].toString()))
        .toDouble();
    final amountCtrl =
        TextEditingController(text: remaining.toStringAsFixed(2));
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
                keyboardType:
                    const TextInputType.numberWithOptions(decimal: true),
                decoration: const InputDecoration(labelText: 'المبلغ المحوّل'),
              ),
              const SizedBox(height: 10),
              TextField(
                controller: refCtrl,
                decoration:
                    const InputDecoration(labelText: 'رقم مرجع العملية (بنكك)'),
              ),
            ],
          ),
        ),
        actions: [
          TextButton(
              onPressed: () => Navigator.pop(ctx, false),
              child: const Text('إلغاء')),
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
                    SnackBar(
                        content:
                            Text(res['message']?.toString() ?? 'تم الرفع')),
                  );
                }
              } catch (e) {
                if (ctx.mounted) {
                  ScaffoldMessenger.of(ctx).showSnackBar(
                    SnackBar(
                        content:
                            Text(e.toString().replaceFirst('Exception: ', ''))),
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
      final cat = await ApiClient.instance
          .fetchAcademicCatalog(branchId: widget.branchId);
      students =
          List<Map<String, dynamic>>.from(cat['students'] as List? ?? []);
      feeStructures =
          List<Map<String, dynamic>>.from(cat['fee_structures'] as List? ?? []);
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

    int? selectedStudentId;
    int? selectedFeeId;
    bool includeTransport = false, draft = true, busy = false;
    String requestKey = _requestKey();
    String? error;

    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, setDialogState) {
          final currentStudent = students
              .where((s) => _id(s['id']) == selectedStudentId)
              .firstOrNull;
          final branchFees = feeStructures
              .where((f) =>
                  f['branch_id'].toString() ==
                      currentStudent?['branch_id'].toString() &&
                  f['grade_level'].toString() ==
                      currentStudent?['grade_level'].toString())
              .toList();
          final selectedFee = branchFees
              .where((f) => _id(f['id']) == selectedFeeId)
              .firstOrNull;

          return AlertDialog(
            title: const Text('الفاتورة السنوية للطالب'),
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
                              child: Text(
                                  '${s['full_name']} (${s['branch_name'] ?? s['branch_id']} · ${s['grade_level']})'),
                            ))
                        .toList(),
                    onChanged: busy
                        ? null
                        : (v) {
                            if (v == null) return;
                            setDialogState(() {
                              selectedStudentId = v;
                              selectedFeeId = null;
                              requestKey = _requestKey();
                            });
                          },
                  ),
                  const SizedBox(height: 10),
                  if (branchFees.isNotEmpty)
                    DropdownButtonFormField<int>(
                      key: ValueKey(selectedStudentId),
                      isExpanded: true,
                      initialValue: selectedFeeId,
                      decoration: const InputDecoration(
                          labelText: 'هيكل الرسوم المطبق'),
                      items: branchFees
                          .map((f) => DropdownMenuItem<int>(
                                value: int.parse(f['id'].toString()),
                                child: Text(
                                    '${f['grade_level']} (${f['academic_year']}) — ${f['tuition_amount']} ${f['currency_code']}'),
                              ))
                          .toList(),
                      onChanged: busy
                          ? null
                          : (v) => setDialogState(() {
                                selectedFeeId = v;
                                requestKey = _requestKey();
                              }),
                    )
                  else
                    Text(
                      'تنبيه: لا يوجد هيكل رسوم مضاف لهذا الفرع بعد.',
                      style: TextStyle(
                          color: ReviewPalette.of(context).error,
                          fontSize: 12.5),
                    ),
                  const SizedBox(height: 10),
                  CheckboxListTile(
                    contentPadding: EdgeInsets.zero,
                    title: const Text('إضافة رسوم الترحيل والباص'),
                    value: includeTransport,
                    onChanged: busy
                        ? null
                        : (v) => setDialogState(() {
                              includeTransport = v == true;
                              requestKey = _requestKey();
                            }),
                  ),
                  CheckboxListTile(
                    title: const Text('حفظ كمسودة لتعديل البنود قبل الترحيل'),
                    value: draft,
                    onChanged: busy
                        ? null
                        : (value) => setDialogState(() {
                              draft = value == true;
                              requestKey = _requestKey();
                            }),
                  ),
                  if (error != null)
                    Text(error!,
                        style:
                            TextStyle(color: Theme.of(ctx).colorScheme.error)),
                ],
              ),
            ),
            actions: [
              TextButton(
                  onPressed: busy ? null : () => Navigator.pop(ctx, false),
                  child: const Text('إلغاء')),
              FilledButton(
                onPressed: busy || selectedFee == null
                    ? null
                    : () async {
                        setDialogState(() {
                          busy = true;
                          error = null;
                        });
                        try {
                          final invoice =
                              await ApiClient.instance.createInvoice(
                            selectedStudentId!,
                            feeStructureId: selectedFeeId,
                            academicYear:
                                selectedFee['academic_year'].toString(),
                            includeTransport: includeTransport,
                            draft: draft,
                            requestKey: requestKey,
                          );
                          if (ctx.mounted) Navigator.pop(ctx, true);
                          if (invoice['created'] == false)
                            _notify(
                                'توجد فاتورة سنوية بالفعل: ${invoice['invoice_number']}');
                        } catch (e) {
                          if (ctx.mounted)
                            setDialogState(() {
                              error = _message(e);
                              busy = false;
                            });
                        }
                      },
                child: Text(busy
                    ? 'جارٍ الحفظ…'
                    : draft
                        ? 'حفظ المسودة'
                        : 'ترحيل الفاتورة'),
              ),
            ],
          );
        },
      ),
    );
    if (ok == true && mounted) _load();
  }

  int _id(Object? value) => int.parse(value.toString());
  String _message(Object e) => e.toString().replaceFirst('Exception: ', '');
  void _notify(String message) {
    if (mounted)
      ScaffoldMessenger.of(context)
          .showSnackBar(SnackBar(content: Text(message)));
  }

  String _requestKey() {
    final random = Random.secure();
    final bytes = List.generate(16, (_) => random.nextInt(256));
    bytes[6] = (bytes[6] & 15) | 64;
    bytes[8] = (bytes[8] & 63) | 128;
    final hex = bytes.map((x) => x.toRadixString(16).padLeft(2, '0')).join();
    return '${hex.substring(0, 8)}-${hex.substring(8, 12)}-${hex.substring(12, 16)}-${hex.substring(16, 20)}-${hex.substring(20)}';
  }

  Future<void> _invoiceAction(Map inv, {required String action}) async {
    final client = ApiClient.instance;
    final id = _id(inv['id']);
    final existing = (inv['print_adjustments'] as List? ?? const [])
        .whereType<Map>()
        .where((row) => row['kind'] == 'draft');
    final rows = existing
        .map((row) => (
              TextEditingController(text: row['label'].toString()),
              TextEditingController(text: row['amount'].toString())
            ))
        .toList();
    final removed = <(TextEditingController, TextEditingController)>[];
    final label = TextEditingController(),
        amount = TextEditingController(),
        reason = TextEditingController();
    String? error, previousPayload;
    String key = _requestKey();
    bool busy = false;
    final title = switch (action) {
      'draft' => 'تعديل بنود المسودة',
      'post' => 'تأكيد ترحيل الفاتورة',
      'append' => 'ترحيل بند إضافي على نفس الفاتورة',
      'credit' => 'إصدار إشعار دائن',
      _ => 'اعتماد الفاتورة السنوية الأصلية',
    };
    final ok = await showDialog<bool>(
      context: context,
      barrierDismissible: false,
      builder: (ctx) => StatefulBuilder(
          builder: (ctx, repaint) => AlertDialog(
                title: Text(title),
                content: SizedBox(
                    width: 440,
                    child: SingleChildScrollView(
                        child:
                            Column(mainAxisSize: MainAxisSize.min, children: [
                      Text(inv['invoice_number'].toString()),
                      if (action == 'post')
                        Text(
                            'سيُرحّل القيد بالمبلغ ${inv['net_amount']} ${inv['currency_code']}. بعد الترحيل لا تُعدّل المسودة.'),
                      if (action == 'append')
                        const Text(
                            'يُرحل البند بقيد مستقل، دون تغيير السدادات السابقة.'),
                      if (action == 'resolve')
                        const Text(
                            'لا يمكن الاعتماد حتى تُصحح كل الفواتير المكررة الأخرى رسمياً.'),
                      if (action == 'credit')
                        const Text(
                            'هذا الإجراء يُصدر إشعاراً دائناً ولا يرد المال. وقد ينشأ رصيد دائن للطالب إذا سبق السداد.'),
                      if (action == 'draft') ...[
                        for (var i = 0; i < rows.length; i++) ...[
                          TextField(
                              key: ObjectKey(rows[i].$1),
                              enabled: !busy,
                              controller: rows[i].$1,
                              maxLength: 100,
                              decoration: const InputDecoration(
                                  labelText: 'اسم البند')),
                          TextField(
                              key: ObjectKey(rows[i].$2),
                              enabled: !busy,
                              controller: rows[i].$2,
                              keyboardType:
                                  const TextInputType.numberWithOptions(
                                      decimal: true),
                              decoration:
                                  const InputDecoration(labelText: 'المبلغ')),
                          TextButton(
                              onPressed: busy
                                  ? null
                                  : () => repaint(() {
                                        removed.add(rows.removeAt(i));
                                      }),
                              child: const Text('حذف البند من المسودة')),
                        ],
                        OutlinedButton(
                            onPressed: busy || rows.length >= 24
                                ? null
                                : () => repaint(() {
                                      rows.add((
                                        TextEditingController(),
                                        TextEditingController()
                                      ));
                                    }),
                            child: const Text('إضافة بند للمسودة')),
                      ],
                      if (action == 'append')
                        TextField(
                            enabled: !busy,
                            controller: label,
                            maxLength: 100,
                            decoration: const InputDecoration(
                                labelText: 'اسم البند، مثل الكتب')),
                      if (action == 'append' || action == 'credit')
                        TextField(
                            enabled: !busy,
                            controller: amount,
                            keyboardType: const TextInputType.numberWithOptions(
                                decimal: true),
                            decoration:
                                const InputDecoration(labelText: 'المبلغ')),
                      if (action == 'append' ||
                          action == 'credit' ||
                          action == 'resolve')
                        TextField(
                            enabled: !busy,
                            controller: reason,
                            maxLength: 255,
                            decoration:
                                const InputDecoration(labelText: 'السبب')),
                      if (error != null)
                        Text(error!,
                            style: TextStyle(
                                color: Theme.of(ctx).colorScheme.error)),
                    ]))),
                actions: [
                  TextButton(
                      onPressed: busy ? null : () => Navigator.pop(ctx),
                      child: const Text('إلغاء')),
                  FilledButton(
                      onPressed: busy
                          ? null
                          : () async {
                              final signature = [
                                label.text,
                                amount.text,
                                reason.text
                              ].join('\n');
                              if (previousPayload != null &&
                                  previousPayload != signature)
                                key = _requestKey();
                              previousPayload = signature;
                              repaint(() {
                                busy = true;
                                error = null;
                              });
                              try {
                                switch (action) {
                                  case 'draft':
                                    await client.replaceAnnualDraftItems(
                                        id,
                                        rows
                                            .map((row) => {
                                                  'label': row.$1.text.trim(),
                                                  'amount': row.$2.text.trim()
                                                })
                                            .toList());
                                  case 'post':
                                    await client.postAnnualDraft(id);
                                  case 'append':
                                    await client.appendAnnualInvoiceItem(id, {
                                      'request_key': key,
                                      'label': label.text.trim(),
                                      'amount': amount.text.trim(),
                                      'reason': reason.text.trim()
                                    });
                                  case 'credit':
                                    await client.creditInvoice(id, {
                                      'request_key': key,
                                      'amount': amount.text.trim(),
                                      'reason': reason.text.trim()
                                    });
                                  default:
                                    await client.resolveAnnualDuplicate(
                                        id, reason.text.trim());
                                }
                                if (ctx.mounted) Navigator.pop(ctx, true);
                              } catch (e) {
                                if (ctx.mounted)
                                  repaint(() {
                                    busy = false;
                                    error = _message(e);
                                  });
                              }
                            },
                      child: Text(busy ? 'جارٍ الحفظ…' : 'تأكيد')),
                ],
              )),
    );
    // Dialog children may still be animating out when the modal future completes.
    Future.delayed(const Duration(milliseconds: 350), () {
      for (final row in [...rows, ...removed]) {
        row.$1.dispose();
        row.$2.dispose();
      }
      label.dispose();
      amount.dispose();
      reason.dispose();
    });
    if (ok == true && mounted) {
      _notify('تم حفظ إجراء الفاتورة.');
      await _load();
    }
  }

  Future<void> _reviewDuplicates(bool canApprove) async {
    final client = ApiClient.instance;
    int? branch = widget.branchId ?? client.activeBranchId;
    if (branch == null) {
      try {
        final branches = await client.fetchBranches();
        if (!mounted) return;
        branch = await showDialog<int>(
            context: context,
            builder: (ctx) => SimpleDialog(
                  title: const Text('اختر الفرع لمراجعة التكرار'),
                  children: [
                    for (final item in branches)
                      SimpleDialogOption(
                          onPressed: () => Navigator.pop(ctx, _id(item['id'])),
                          child: Text(item['name'].toString()))
                  ],
                ));
      } catch (e) {
        _notify(_message(e));
        return;
      }
    }
    if (branch == null || !mounted) return;
    final scope = branch;
    int page = 1;
    Future<Map<String, dynamic>> result =
        client.fetchAnnualDuplicates(scope, page);
    await showDialog<void>(
        context: context,
        builder: (ctx) => StatefulBuilder(
            builder: (ctx, repaint) => AlertDialog(
                  title: const Text('مراجعة تكرار الفواتير السنوية'),
                  content: SizedBox(
                      width: 520,
                      child: FutureBuilder(
                          future: result,
                          builder: (ctx, snapshot) {
                            if (snapshot.connectionState !=
                                ConnectionState.done)
                              return const Center(
                                  child: CircularProgressIndicator());
                            if (snapshot.hasError)
                              return Text(_message(snapshot.error!));
                            final data = snapshot.data!;
                            final groups =
                                (data['data'] as List).whereType<Map>();
                            bool ready(Map group) =>
                                (group['invoices'] as List)
                                    .whereType<Map>()
                                    .where((inv) => inv['state'] != 'cancel')
                                    .length ==
                                1;
                            String money(Map inv) =>
                                '${inv['net_amount']} ${inv['currency_code']}';
                            return SingleChildScrollView(
                                child: Column(
                                    mainAxisSize: MainAxisSize.min,
                                    children: [
                                  if (groups.isEmpty)
                                    const Text(
                                        'لا توجد فواتير سنوية مكررة في هذا الفرع.'),
                                  for (final group in groups) ...[
                                    Text(
                                        '${group['student_name'] ?? group['student_id']} • ${group['academic_year']}',
                                        style:
                                            Theme.of(ctx).textTheme.titleSmall),
                                    for (final inv
                                        in (group['invoices'] as List)
                                            .whereType<Map>())
                                      ListTile(
                                        title: Text(
                                            inv['invoice_number'].toString()),
                                        subtitle: Text(
                                            '${money(inv)} • المدفوع: ${inv['paid_amount']} • ${inv['state'] == 'cancel' ? 'ملغاة' : group['selected_invoice_id'].toString() == inv['id'].toString() ? 'الأصل المعتمد' : 'للمراجعة'}'),
                                        trailing: canApprove &&
                                                group['selected_invoice_id'] ==
                                                    null &&
                                                inv['state'] != 'cancel'
                                            ? TextButton(
                                                onPressed: () async {
                                                  await _invoiceAction(inv,
                                                      action: ready(group)
                                                          ? 'resolve'
                                                          : 'credit');
                                                  if (ctx.mounted)
                                                    repaint(() {
                                                      result = client
                                                          .fetchAnnualDuplicates(
                                                              scope, page);
                                                    });
                                                },
                                                child: Text(ready(group)
                                                    ? 'اعتماد الأصل'
                                                    : 'إشعار دائن'))
                                            : null,
                                      ),
                                    const Divider(),
                                  ],
                                  Row(
                                      mainAxisAlignment:
                                          MainAxisAlignment.spaceBetween,
                                      children: [
                                        TextButton(
                                            onPressed: page <= 1
                                                ? null
                                                : () => repaint(() {
                                                      result = client
                                                          .fetchAnnualDuplicates(
                                                              scope, --page);
                                                    }),
                                            child: const Text('السابق')),
                                        Text('$page'),
                                        TextButton(
                                            onPressed: data['next_page_url'] ==
                                                    null
                                                ? null
                                                : () => repaint(() {
                                                      result = client
                                                          .fetchAnnualDuplicates(
                                                              scope, ++page);
                                                    }),
                                            child: const Text('التالي')),
                                      ]),
                                ]));
                          })),
                  actions: [
                    TextButton(
                        onPressed: () => Navigator.pop(ctx),
                        child: const Text('إغلاق'))
                  ],
                )));
  }

  @override
  Widget build(BuildContext context) => ReviewTheme(
        preferences: staffUiPreferences,
        lightTheme: AppTheme.light,
        child: Builder(builder: _buildInvoices),
      );

  Widget _buildInvoices(BuildContext context) {
    final palette = ReviewPalette.of(context);
    final canCollect = ApiClient.instance.hasPermission('invoices.manage');
    final canApprove = canCollect &&
        const {'finance_manager', 'super_admin'}
            .contains(ApiClient.instance.currentUser?['role']);
    final canSubmitNotice = ApiClient.instance.hasPermission('notices.submit');

    return Scaffold(
      appBar: AppBar(
          title: Text(tr(context, 'الفواتير والتحصيل', 'Invoices')),
          actions: [
            if (canCollect)
              IconButton(
                  tooltip: 'مراجعة الفواتير المكررة',
                  onPressed: () => _reviewDuplicates(canApprove),
                  icon: const Icon(Icons.fact_check_outlined)),
          ]),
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
                  ? Center(
                      child: Text(tr(
                          context,
                          'لا توجد فواتير مسجلة لهذا النطاق بعد.',
                          'No invoices in this scope yet.')))
                  : ListView.separated(
                      padding: const EdgeInsets.all(20),
                      itemCount: _invoices.length,
                      separatorBuilder: (_, __) => const SizedBox(height: 12),
                      itemBuilder: (context, i) {
                        final inv = _invoices[i];
                        final status = inv['status']?.toString() ?? 'unpaid';
                        final draft = inv['state'] == 'draft';
                        final canceled = inv['state'] == 'cancel';
                        final standard = inv['billing_kind'] == 'standard' ||
                            inv['billing_kind'] == null;
                        final isPaid = status == 'paid' && !draft && !canceled;
                        final isOpen = !isPaid && !draft && !canceled;
                        return ActionCard(
                          icon: CircleAvatar(
                            backgroundColor:
                                isPaid ? palette.academicBg : palette.financeBg,
                            child: Icon(Icons.receipt_long_outlined,
                                color: isPaid
                                    ? palette.academicFg
                                    : palette.financeFg),
                          ),
                          title: Text(inv['student_name']?.toString() ?? ''),
                          details: [
                            LtrLabel(inv['invoice_number']?.toString() ?? ''),
                            Text(tr(
                                context,
                                'الصافي: ${inv['net_amount']} ${inv['currency_code']} • المدفوع: ${inv['paid_amount']}',
                                'Net: ${inv['net_amount']} ${inv['currency_code']} • Paid: ${inv['paid_amount']}')),
                            if (inv['academic_year'] != null)
                              LtrLabel(inv['academic_year'].toString()),
                            if ((inv['branch_name']?.toString() ?? '')
                                .isNotEmpty)
                              Text(inv['branch_name'].toString()),
                          ],
                          actions: [
                            InvoicePrintButton(
                                invoice: InvoicePrintData.fromInvoice(inv,
                                    institution: ApiClient
                                        .instance.institution?['name']
                                        ?.toString(),
                                    logoSource: ApiClient
                                        .instance.institution?['logo_url']
                                        ?.toString())),
                            if (draft) const Chip(label: Text('مسودة')),
                            if (canceled) const Chip(label: Text('ملغاة')),
                            if (draft && canCollect) ...[
                              OutlinedButton(
                                  onPressed: () =>
                                      _invoiceAction(inv, action: 'draft'),
                                  child: const Text('تعديل البنود')),
                              FilledButton(
                                  onPressed: () =>
                                      _invoiceAction(inv, action: 'post'),
                                  child: const Text('ترحيل المسودة')),
                            ],
                            if (!draft && !canceled && canApprove && standard)
                              OutlinedButton(
                                  onPressed: () =>
                                      _invoiceAction(inv, action: 'append'),
                                  child: const Text('إضافة بند')),
                            if (!draft && !canceled && canApprove)
                              OutlinedButton(
                                  onPressed: () =>
                                      _invoiceAction(inv, action: 'credit'),
                                  child: const Text('إشعار دائن')),
                            if (isPaid)
                              Chip(label: Text(tr(context, 'مدفوعة', 'Paid'))),
                            if (isOpen && canSubmitNotice)
                              OutlinedButton(
                                  onPressed: () => _showStaffNoticeDialog(inv),
                                  child: Text(
                                      tr(context, 'رفع إشعار', 'Send notice'))),
                            if (isOpen && canCollect)
                              FilledButton(
                                  onPressed: () => _showPaymentDialog(inv),
                                  child: Text(
                                      tr(context, 'تحصيل', 'Record payment'))),
                          ],
                        );
                      },
                    ),
    );
  }
}
