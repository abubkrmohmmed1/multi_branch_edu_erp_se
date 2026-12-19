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
  final _query = TextEditingController();
  String _status = '', _submittedQuery = '';
  String? _cursor, _nextCursor, _previousCursor;
  int _requestOrder = 0;
  int? _detailId, _detailBranch;
  Map<String, dynamic>? _detail;

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    _query.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    final request = ++_requestOrder;
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final client = ApiClient.instance;
      if (_detailId case final id?) {
        final item = await client.fetchInvoiceDetail(
          id,
          branchId: _detailBranch ?? widget.branchId,
        );
        if (mounted && request == _requestOrder) setState(() => _detail = item);
      } else {
        final response = await client.fetchInvoicePage(
          branchId: widget.branchId,
          query: _submittedQuery,
          status: _status,
          cursor: _cursor,
        );
        if (mounted && request == _requestOrder) {
          setState(() {
            _invoices = List<Map<String, dynamic>>.from(
              response['data'] as List,
            );
            final meta = response['meta'] as Map?;
            _previousCursor = meta?['previous_cursor']?.toString();
            _nextCursor = meta?['next_cursor']?.toString();
          });
        }
      }
    } catch (e) {
      if (mounted && request == _requestOrder) {
        setState(() => _error = _message(e));
      }
    } finally {
      if (mounted && request == _requestOrder) setState(() => _loading = false);
    }
  }

  void _search() {
    if (_loading) return;
    final query = _query.text.trim();
    if (query.isNotEmpty && query.runes.length < 2) {
      _notify('أدخل حرفين على الأقل للبحث.');
      return;
    }
    FocusManager.instance.primaryFocus?.unfocus();
    _submittedQuery = query;
    _cursor = null;
    _load();
  }

  void _openInvoice(int id) {
    setState(() {
      _detailId = id;
      _detail = null;
      _detailBranch = null;
    });
    _load();
  }

  void _closeInvoice() {
    setState(() {
      _detailId = null;
      _detail = null;
      _detailBranch = null;
    });
    _load();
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
    int? openedInvoice;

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
                          openedInvoice = _id(invoice['id']);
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
    if (ok == true && mounted && openedInvoice != null) _openInvoice(openedInvoice!);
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

  static const _statuses = {
    '': 'كل الحالات',
    'draft': 'مسودة',
    'unpaid': 'غير مدفوعة',
    'partial': 'مدفوعة جزئياً',
    'paid': 'مدفوعة',
    'cancel': 'ملغاة',
  };

  Widget _buildInvoices(BuildContext context) {
    final palette = ReviewPalette.of(context);
    final client = ApiClient.instance;
    final canCollect = client.hasPermission('invoices.manage');
    final canApprove = canCollect &&
        const {
          'finance_manager',
          'super_admin',
        }.contains(client.currentUser?['role']);
    if (_detailId != null) {
      return PopScope(
        canPop: false,
        onPopInvokedWithResult: (didPop, _) {
          if (!didPop) _closeInvoice();
        },
        child: Scaffold(
          appBar: AppBar(
            leading: BackButton(onPressed: _closeInvoice),
            title: const Text('تفاصيل الفاتورة'),
          ),
          body: _loading
              ? const Center(child: CircularProgressIndicator())
              : _error != null
                  ? Center(
                      child: Column(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Text(_error!),
                          TextButton(
                            onPressed: _load,
                            child: const Text('إعادة المحاولة'),
                          ),
                        ],
                      ),
                    )
                  : _invoiceDetail(context, _detail!),
        ),
      );
    }
    return Scaffold(
      appBar: AppBar(
        title: Text(tr(context, 'الفواتير والتحصيل', 'Invoices')),
        actions: [
          if (canCollect)
            IconButton(
                tooltip: tr(context, 'إصدار فاتورة', 'Issue invoice'),
                onPressed: _showCreateInvoiceDialog,
                icon: const Icon(Icons.post_add_outlined)),
          if (canCollect)
            IconButton(
              tooltip: 'مراجعة الفواتير المكررة',
              onPressed: () => _reviewDuplicates(canApprove),
              icon: const Icon(Icons.fact_check_outlined),
            ),
        ],
      ),
      body: SafeArea(
        child: Column(
          children: [
            Padding(
              padding: const EdgeInsets.fromLTRB(16, 8, 16, 0),
              child: Row(
                children: [
                  Expanded(
                    child: TextField(
                      controller: _query,
                      maxLength: 100,
                      textInputAction: TextInputAction.search,
                      textDirection: RegExp(r'^\s*[A-Za-z0-9]').hasMatch(_query.text) ? TextDirection.ltr : TextDirection.rtl,
                      onChanged: (_) => setState(() {}),
                      onSubmitted: (_) => _search(),
                      decoration: const InputDecoration(
                        labelText: 'رقم الفاتورة أو الطالب',
                        counterText: '',
                      ),
                    ),
                  ),
                  IconButton(
                    tooltip: 'بحث',
                    icon: const Icon(Icons.search),
                    onPressed: _loading ? null : _search,
                  ),
                ],
              ),
            ),
            Padding(
              padding: const EdgeInsets.fromLTRB(16, 4, 16, 4),
              child: DropdownButtonFormField<String>(
                isExpanded: true,
                initialValue: _status,
                decoration: const InputDecoration(labelText: 'حالة الفاتورة'),
                items: [
                  for (final state in _statuses.entries)
                    DropdownMenuItem(
                      value: state.key,
                      child: Text(state.value),
                    ),
                ],
                onChanged: _loading ? null : (value) {
                  _status = value ?? '';
                  _cursor = null;
                  _load();
                },
              ),
            ),
            Expanded(
              child: _loading
                  ? const Center(child: CircularProgressIndicator())
                  : _error != null
                      ? Center(child: Text(_error!))
                      : _invoices.isEmpty
                          ? const Center(
                              child:
                                  Text('لا توجد فواتير مطابقة في هذا النطاق.'),
                            )
                          : ListView.separated(
                              padding:
                                  const EdgeInsets.fromLTRB(16, 12, 16, 20),
                              itemCount: _invoices.length,
                              separatorBuilder: (_, __) =>
                                  const SizedBox(height: 10),
                              itemBuilder: (context, index) {
                                final inv = _invoices[index];
                                final state =
                                    inv['display_state'] ?? inv['status'];
                                return ActionCard(
                                  icon: Icon(
                                    Icons.receipt_long_outlined,
                                    color: palette.financeFg,
                                  ),
                                  title: Text(
                                      inv['student_name']?.toString() ?? ''),
                                  details: [
                                    LtrLabel(
                                        inv['invoice_number']?.toString() ??
                                            ''),
                                    Text(
                                      '${_statuses[state] ?? state} · ${inv['branch_name'] ?? ''}',
                                    ),
                                    Text(
                                      'الصافي: ${inv['net_amount']} ${inv['currency_code']} • المدفوع: ${inv['paid_amount']}',
                                    ),
                                  ],
                                  actions: [
                                    TextButton(
                                      onPressed: () =>
                                          _openInvoice(_id(inv['id'])),
                                      child: const Text('فتح الفاتورة'),
                                    ),
                                  ],
                                );
                              },
                            ),
            ),
            if (!_loading && _error == null && (_nextCursor != null || _previousCursor != null))
              Padding(padding: const EdgeInsetsDirectional.fromSTEB(12, 0, 12, 8), child: Row(
                mainAxisAlignment: MainAxisAlignment.spaceBetween, children: [
                  TextButton(onPressed: _previousCursor == null ? null : () { _cursor = _previousCursor; _load(); }, child: const Text('النتائج الأحدث')),
                  TextButton(onPressed: _nextCursor == null ? null : () { _cursor = _nextCursor; _load(); }, child: const Text('النتائج الأقدم')),
                ],
              )),
          ],
        ),
      ),
    );
  }

  Widget _invoiceDetail(BuildContext context, Map<String, dynamic> inv) {
    final client = ApiClient.instance;
    final actions = inv['actions'] as Map? ?? const {};
    final document = InvoicePrintData.fromInvoice(
      inv,
      institution: client.institution?['name']?.toString(),
      logoSource: client.institution?['logo_url']?.toString(),
    );
    final state = inv['display_state'];
    final items =
        (inv['print_adjustments'] as List? ?? const []).whereType<Map>();
    final receipts = (inv['receipts'] as List? ?? const []).whereType<Map>();
    String money(Object? value) => '$value ${inv['currency_code']}';
    Widget withValue(String label, Object? value) => Wrap(spacing: 5, children: [Text(label), LtrLabel(value.toString())]);
    Widget total(String key, String label) => Container(
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
      decoration: BoxDecoration(color: Theme.of(context).colorScheme.surface,
        border: Border.all(color: Theme.of(context).colorScheme.outlineVariant), borderRadius: BorderRadius.circular(8)),
      child: withValue(label, money(inv[key])),
    );
    final date = inv['print_issued_on'] ??
        (state == 'draft'
            ? null
            : inv['created_at']?.toString().split('T').first.split(' ').first);
    final titles = {
      'tuition': 'الرسوم الدراسية',
      'transport': 'الترحيل',
      'vat': 'ضريبة القيمة المضافة',
      'additional_fee': 'رسوم إضافية',
    };
    return ListView(
      padding: const EdgeInsets.all(16),
      children: [
        Text(
          inv['student_name']?.toString() ?? '',
          style: Theme.of(context).textTheme.titleLarge,
        ),
        LtrLabel(inv['invoice_number'].toString()),
        Wrap(spacing: 6, children: [Text(inv['branch_name']?.toString() ?? ''), if (inv['academic_year'] != null) LtrLabel(inv['academic_year'].toString()), Text(_statuses[state] ?? state.toString())]),
        if (date != null) withValue('تاريخ الإصدار:', date),
        if (inv['due_date'] != null) withValue('الاستحقاق:', inv['due_date']),
        const Divider(),
        Wrap(spacing: 8, runSpacing: 6, children: [total('net_amount', 'الصافي:'), total('paid_amount', 'المدفوع:'), total('remaining', 'المتبقي:')]),
        const SizedBox(height: 10),
        Text(
          'الإجراءات المتاحة',
          style: Theme.of(context).textTheme.titleMedium,
        ),
        if ((inv['payment_reviews_pending'] as num? ?? 0) > 0)
          Text('عمليات سداد قيد المراجعة: ${inv['payment_reviews_pending']}. لا تُحتسب ضمن المدفوع حتى اعتمادها.'),
        if (inv['locked_through'] != null)
          Text(
            'الفترة مقفلة حتى ${inv['locked_through']}. لا يمكن ترحيل قيود فيها.',
          ),
        if (inv['duplicate_review'] == true)
          const Text(
            'تحتاج الفاتورة إلى مراجعة التكرار قبل التحصيل أو إضافة بنود.',
          ),
        if (inv['branch_required'] == true && state != 'cancel')
          OutlinedButton(
            onPressed: () {
              _detailBranch = _id(inv['branch_id']);
              _load();
            },
            child: Text('اختيار ${inv['branch_name']} لتنفيذ الإجراءات'),
          ),
        if (!actions.values.contains(true))
          const Text(
            'لا توجد إجراءات تعديل متاحة حسب الحالة وصلاحياتك الحالية.',
          ),
        Wrap(
          spacing: 8,
          runSpacing: 8,
          children: [
            InvoicePrintButton(invoice: document),
            for (final action in {
              'draft': 'تعديل البنود',
              'post': 'ترحيل المسودة',
              'append': 'إضافة بند',
              'credit': 'إشعار دائن',
            }.entries)
              if (actions[action.key] == true)
                OutlinedButton(
                  onPressed: () => _invoiceAction(inv, action: action.key),
                  child: Text(action.value),
                ),
            if (actions['notice'] == true)
              OutlinedButton(
                onPressed: () => _showStaffNoticeDialog(inv),
                child: const Text('رفع إشعار'),
              ),
            if (actions['payment'] == true)
              FilledButton(
                onPressed: () => _showPaymentDialog(inv),
                child: const Text('تحصيل'),
              ),
          ],
        ),
        const SizedBox(height: 12),
        Text(
          'البنود والتعديلات',
          style: Theme.of(context).textTheme.titleMedium,
        ),
        for (final line in document.lines)
          ListTile(
            dense: true,
            title: Text(titles[line.kind] ?? line.kind),
            trailing: LtrLabel(money((line.amount / 100).toStringAsFixed(2))),
          ),
        if (document.lines.isEmpty)
          ListTile(
            dense: true,
            title: const Text('إجمالي البنود الأساسية'),
            trailing: LtrLabel(
              money(inv['print_base_gross'] ?? inv['gross_amount']),
            ),
          ),
        for (final item in items)
          ListTile(
            dense: true,
            title: Text(
              '${item['kind'] == 'credit' ? 'إشعار دائن: ' : item['kind'] == 'addition' ? 'إضافة: ' : ''}${item['label']}',
            ),
            subtitle:
                item['date'] == null ? null : LtrLabel(item['date'].toString()),
            trailing: LtrLabel(money(item['amount'])),
          ),
        if ((document.discount ?? 0) > 0)
          ListTile(
            dense: true,
            title: const Text('الخصم'),
            trailing: LtrLabel(
              money((-(document.discount!) / 100).toStringAsFixed(2)),
            ),
          ),
        const Divider(),
        Text('سندات القبض', style: Theme.of(context).textTheme.titleMedium),
        if (receipts.isEmpty) const Text('لا توجد سندات قبض على الفاتورة.'),
        for (final receipt in receipts)
          ListTile(
            dense: true,
            title: LtrLabel(receipt['receipt_number'].toString()),
            subtitle: withValue('المخصّص:', money(receipt['applied_amount'] ?? receipt['amount'])),
            trailing: LtrLabel(money(receipt['amount'])),
          ),
        const Divider(),
      ],
    );
  }
}
