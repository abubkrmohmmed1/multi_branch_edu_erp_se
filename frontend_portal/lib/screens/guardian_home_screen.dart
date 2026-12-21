import 'classroom_portal_screen.dart';
import 'dart:convert';
import 'dart:typed_data';
import 'package:file_picker/file_picker.dart';
import 'package:flutter/material.dart';
import 'package:madar_invoice/madar_invoice.dart';
import 'package:madar_ui/madar_ui.dart';
import '../main.dart';
import '../services/portal_api_client.dart';
import '../theme/app_theme.dart';
import '../utils/invoice_amount.dart';
import '../widgets/institution_logo.dart';
import '../widgets/published_results_panel.dart';
import '../widgets/guardian_invoice_card.dart';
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
  bool _classroomLearning = false;
  List<Map<String, dynamic>> _publishedResults = [];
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
          final previousId =
              _students.isEmpty ? null : _students[_selectedChildIdx]['id'];
          _students = List<Map<String, dynamic>>.from(
            data['students'] as List? ?? [],
          );
          final previousIndex = previousId == null
              ? -1
              : _students.indexWhere((student) => student['id'] == previousId);
          _selectedChildIdx = previousIndex < 0 ? 0 : previousIndex;
          _invoices = List<Map<String, dynamic>>.from(
            data['invoices'] as List? ?? [],
          );
          _attendances = List<Map<String, dynamic>>.from(
            data['attendances'] as List? ?? [],
          );
          _grades = List<Map<String, dynamic>>.from(
            data['grades'] as List? ?? [],
          );
          _classroomLearning = data['classroom_learning'] == true;
          _publishedResults = List<Map<String, dynamic>>.from(data['published_results'] as List? ?? []);
          _behaviors = List<Map<String, dynamic>>.from(
            data['behaviors'] as List? ?? [],
          );
          _notices = List<Map<String, dynamic>>.from(
            data['payment_notices'] as List? ?? [],
          );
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

  Future<void> _showBankakNoticeDialog(BuildContext viewContext, Map<String, dynamic> inv) async {
    final refCtrl = TextEditingController();
    final amountCtrl = TextEditingController(
      text: invoiceBalancePrefill(inv['net_amount'], inv['paid_amount']),
    );
    Uint8List? receiptBytes;
    String? receiptBase64;
    String? receiptName;
    bool submitting = false;

    await showDialog(
      context: viewContext,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, setDialogState) => AlertDialog(
          title: Text(tr(ctx, 'إبلاغ المدرسة عن تحويل بنكك', 'Send bank transfer notice')),
          content: SingleChildScrollView(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                if ((inv['invoice_number']?.toString() ?? '').isNotEmpty) ...[
                  Text(tr(ctx, 'رقم الفاتورة', 'Invoice number')),
                  LtrLabel(inv['invoice_number'].toString()),
                  const SizedBox(height: 12),
                ],
                TextField(
                  controller: amountCtrl,
                  keyboardType: const TextInputType.numberWithOptions(decimal: true),
                  textDirection: TextDirection.ltr,
                  decoration: InputDecoration(labelText: tr(ctx, 'المبلغ الذي حوّلته', 'Transfer amount')),
                ),
                const SizedBox(height: 10),
                TextField(
                  controller: refCtrl,
                  textDirection: TextDirection.ltr,
                  decoration: InputDecoration(labelText: tr(ctx, 'رقم العملية في بنكك', 'Bankak reference'),
                    helperText: tr(ctx, 'أدخل رقم العملية كما يظهر في الإيصال الكامل.', 'Enter the transaction number shown on the full receipt.')),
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
                                SnackBar(content: Text(tr(ctx, 'لم نستطع فتح الصورة. جرّب صورة أخرى.', 'Could not read the selected image.'))),
                              );
                            }
                            return;
                          }
                          if (bytes.length > 3 * 1024 * 1024) {
                            if (ctx.mounted) {
                              ScaffoldMessenger.of(ctx).showSnackBar(
                                SnackBar(content: Text(tr(ctx, 'اختر صورة حجمها 3 ميجابايت أو أقل.', 'The receipt image must be 3 MB or less.'))),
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
                  label: Text(receiptName == null ? tr(ctx, 'إضافة صورة الإيصال (اختياري، حتى 3 ميجابايت)', 'Attach receipt image (optional, up to 3 MB)') : tr(ctx, 'تغيير الإيصال: $receiptName', 'Replace receipt: $receiptName')),
                ),
                if (receiptBytes != null) ...[
                  const SizedBox(height: 8),
                  ClipRRect(
                    borderRadius: BorderRadius.circular(8),
                    child: Container(
                      height: 120,
                      color: ReviewPalette.of(ctx).canvas,
                      child: Stack(
                        alignment: Alignment.topLeft,
                        children: [
                          Center(child: Image.memory(receiptBytes!, fit: BoxFit.contain)),
                          IconButton(
                            tooltip: tr(ctx, 'إزالة الصورة', 'Remove image'),
                            icon: Icon(Icons.close, size: 18, color: ReviewPalette.of(ctx).error),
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
              child: Text(tr(ctx, 'إلغاء', 'Cancel')),
            ),
            FilledButton(
              onPressed: submitting
                  ? null
                  : () async {
                      final ref = refCtrl.text.trim();
                      final amountText = amountCtrl.text.trim();
                      final amount = invoiceMinorUnits(amountText);
                      if (ref.isEmpty || amount == null || amount <= 0) {
                        if (mounted) {
                          ScaffoldMessenger.of(context).showSnackBar(
                            SnackBar(content: Text(tr(ctx, 'أدخل المبلغ ورقم العملية في بنكك.', 'Enter the amount and transfer reference.'))),
                          );
                        }
                        return;
                      }
                      setDialogState(() => submitting = true);
                      try {
                        final msg = await PortalApiClient.instance.submitPaymentNotice(
                          invoiceId: int.parse(inv['id'].toString()),
                          amount: amountText,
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
                  : Text(tr(ctx, 'إرسال للمراجعة', 'Send for review')),
            ),
          ],
        ),
      ),
    );
    refCtrl.dispose();
    amountCtrl.dispose();
  }

  void _openPreferences() => showUiPreferences(context, portalUiPreferences, AppTheme.light);

  void _signOut() {
    PortalApiClient.instance.logout();
    Navigator.of(context).pushReplacement(
      MaterialPageRoute(builder: (_) => const PortalLoginScreen()),
    );
  }

  Widget _childPicker(BuildContext context) {
    final palette = ReviewPalette.of(context);
    return Card(
        margin: EdgeInsets.zero,
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
          child: Row(
            children: [
              Container(
                padding: const EdgeInsets.all(9),
                decoration: BoxDecoration(
                  color: palette.academicBg,
                  borderRadius: BorderRadius.circular(12),
                ),
                child: Icon(Icons.person_outline,
                    color: palette.academicFg),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(tr(context, 'اختيار الطالب', 'Select a student')),
                    DropdownButton<int>(
                      value: _selectedChildIdx,
                      isExpanded: true,
                      underline: const SizedBox.shrink(),
                      icon: const Icon(Icons.expand_more_rounded),
                      items: [
                        for (var idx = 0; idx < _students.length; idx++)
                          DropdownMenuItem(
                            value: idx,
                            child: Text(
                              _students[idx]['full_name']?.toString() ??
                                  tr(context, 'الطالب', 'Student'),
                              maxLines: 2,
                              overflow: TextOverflow.ellipsis,
                            ),
                          ),
                      ],
                      onChanged: (index) {
                        if (index != null) {
                          setState(() => _selectedChildIdx = index);
                        }
                      },
                    ),
                  ],
                ),
              ),
            ],
          ),
        ),
      );
  }

  @override
  Widget build(BuildContext context) => ReviewTheme(
    preferences: portalUiPreferences, lightTheme: AppTheme.light,
    child: Builder(builder: _buildGuardian),
  );

  Widget _buildGuardian(BuildContext context) {
    final palette = ReviewPalette.of(context);
    final instName =
        PortalApiClient.instance.institution?['name']?.toString() ??
            tr(context, 'بوابة الأسرة', 'Family portal');
    final logoUrl =
        PortalApiClient.instance.institution?['logo_url']?.toString();
    final selectedStudent =
        _students.isNotEmpty ? _students[_selectedChildIdx] : null;
    final transport = selectedStudent?['transport_route_name'];
    final selectedId = selectedStudent?['id'];
    final classroomChild = int.tryParse('$selectedId');

    final childInvoices = _invoices
        .where((i) => i['student_id'] == selectedId || i['student_id'] == null)
        .toList();
    final childAttendance = _attendances
        .where((a) => a['student_id'] == selectedId || a['student_id'] == null)
        .toList();
    final childGrades = _grades
        .where((g) => g['student_id'] == selectedId || g['student_id'] == null)
        .toList();

    final installments = _tabIndex == 1;
    final currencies = childInvoices
        .map((invoice) => invoice['currency_code']?.toString().trim() ?? '')
        .toSet();
    final sharedCurrency = currencies.length == 1 ? currencies.single : '';

    return Scaffold(
      appBar: AppBar(
        backgroundColor: palette.bar,
        foregroundColor: palette.onBar,
        title: Row(
          children: [
            InstitutionLogo(logoUrl: logoUrl, size: 32, borderRadius: 8),
            const SizedBox(width: 10),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(installments ? tr(context, 'الرسوم', 'Installments') : tr(context, 'بوابة الأسرة', 'Family portal'),
                      overflow: TextOverflow.ellipsis),
                  Text(instName, maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(fontSize: 12)),
                ],
              ),
            ),
          ],
        ),
        actions: [
          if (installments)
            PopupMenuButton<String>(
              tooltip: tr(context, 'القائمة', 'Menu'),
              icon: const Icon(Icons.menu_rounded),
              onSelected: (action) =>
                  action == 'language' ? _openPreferences() : _signOut(),
              itemBuilder: (_) => [
                PopupMenuItem(
                  value: 'language',
                  child: Text(tr(context, 'اللغة والمظهر', 'Language and appearance')),
                ),
                PopupMenuItem(value: 'logout', child: Text(tr(context, 'تسجيل الخروج', 'Sign out'))),
              ],
            )
          else ...[
            if (_tabIndex == 2)
              IconButton(
                tooltip: tr(context, 'تحديث النتائج', 'Refresh results'),
                onPressed: _loading ? null : _load,
                icon: const Icon(Icons.refresh),
              ),
            IconButton(
              tooltip: tr(context, 'اللغة والمظهر', 'Language and appearance'),
              onPressed: _openPreferences,
              icon: const Icon(Icons.settings_outlined),
            ),
            IconButton(
              tooltip: tr(context, 'تسجيل الخروج', 'Sign out'),
              onPressed: _signOut,
              icon: const Icon(Icons.logout_rounded),
            ),
          ],
        ],
      ),
      bottomNavigationBar: NavigationBar(
        selectedIndex: _tabIndex,
        onDestinationSelected: (i) => setState(() => _tabIndex = i),
        destinations: [
          NavigationDestination(
            icon: const Icon(Icons.home_outlined),
            label: tr(context, 'الرئيسية', 'Home'),
          ),
          NavigationDestination(
            icon: const Icon(Icons.receipt_long_outlined),
            label: tr(context, 'الرسوم', 'Installments'),
          ),
          NavigationDestination(
            icon: const Icon(Icons.school_outlined),
            label: tr(context, 'الدراسة', 'Academics'),
          ),
          NavigationDestination(
            icon: const Icon(Icons.notifications_outlined),
            label: tr(context, 'التنبيهات', 'Notifications'),
          ),
        ],
      ),
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : _error != null
              ? Center(
                  child: SingleChildScrollView(
                    padding: const EdgeInsets.all(24),
                    child: Column(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        Text(
                          _error == 'تعذر تحميل بيانات البوابة'
                            ? tr(context, 'تعذر تحميل بيانات البوابة', 'Could not load the portal.') : _error!,
                          textAlign: TextAlign.center,
                          style: TextStyle(color: palette.error),
                        ),
                        const SizedBox(height: 12),
                        FilledButton.icon(
                          onPressed: _load,
                          icon: const Icon(Icons.refresh),
                          label: Text(tr(context, 'إعادة المحاولة', 'Retry')),
                        ),
                      ],
                    ),
                  ),
                )
              : ListView(
                  padding: const EdgeInsets.all(20),
                  children: [
                    if (_students.isNotEmpty) ...[
                      _childPicker(context),
                      const SizedBox(height: 16),
                    ],
                    if (_tabIndex == 0) ...[
                      Card(
                        child: ListTile(
                          leading: CircleAvatar(
                            backgroundColor: palette.academicBg,
                            child: Icon(
                              Icons.person_outline,
                              color: palette.academicFg,
                            ),
                          ),
                          title: Text(
                            selectedStudent?['full_name']?.toString() ??
                                tr(context, 'لا يوجد طالب مرتبط بحسابك', 'No students linked'),
                          ),
                          subtitle: Text(
                            '${selectedStudent?['branch_name'] ?? ''} • ${selectedStudent?['grade_level'] ?? ''}'
                            '${transport != null ? tr(context, ' • الباص: $transport', ' • Bus: $transport') : ''}',
                          ),
                        ),
                      ),
                      const SizedBox(height: 12),
                      Card(
                        child: ListTile(
                          leading: CircleAvatar(
                            backgroundColor: palette.financeBg,
                            child: Icon(
                              Icons.payments_outlined,
                              color: palette.financeFg,
                            ),
                          ),
                          title: Text(
                            tr(context, 'الفواتير: ${childInvoices.length} • بلاغات التحويل: ${selectedStudent == null ? _notices.length : _notices.where((n) => childInvoices.any((i) => i['id']?.toString() == n['invoice_id']?.toString())).length}', 'Invoices: ${childInvoices.length} • Payment notices: ${selectedStudent == null ? _notices.length : _notices.where((n) => childInvoices.any((i) => i['id']?.toString() == n['invoice_id']?.toString())).length}'),
                          ),
                          subtitle: Text(
                            tr(context, 'إذا دفعت ببنكك، أرسل بيانات التحويل من قسم الرسوم ليراجعها المحاسب.', 'Send a Bankak transfer notice from Installments for the accountant to review.'),
                          ),
                        ),
                      ),
                      if (_behaviors
                          .where(
                            (b) =>
                                selectedStudent == null ||
                                b['student_id']?.toString() ==
                                    selectedStudent['id']?.toString(),
                          )
                          .isNotEmpty) ...[
                        const SizedBox(height: 12),
                        ..._behaviors
                            .where(
                              (b) =>
                                  selectedStudent == null ||
                                  b['student_id']?.toString() ==
                                      selectedStudent['id']?.toString(),
                            )
                            .take(2)
                            .map(
                              (b) => Card(
                                child: ListTile(
                                  leading: CircleAvatar(
                                    backgroundColor: palette.hrBg,
                                    child: Icon(
                                      Icons.star_outline,
                                      color: palette.hrFg,
                                    ),
                                  ),
                                  title: Text(b['title']?.toString() ?? ''),
                                  subtitle:
                                      Text(tr(context, 'ملاحظة من المعلم', 'Note from the teacher')),
                                ),
                              ),
                            ),
                      ],
                    ],
                    if (installments) ...[
                      Wrap(
                        spacing: 10,
                        runSpacing: 4,
                        alignment: WrapAlignment.spaceBetween,
                        crossAxisAlignment: WrapCrossAlignment.center,
                        children: [
                          Text(
                            tr(context, 'الفواتير', 'Invoices'),
                            style: Theme.of(context)
                                .textTheme
                                .titleLarge
                                ?.copyWith(
                                  fontWeight: FontWeight.w800,
                                ),
                          ),
                          if (sharedCurrency.isNotEmpty)
                            Text(
                              sharedCurrency == 'SDG'
                                  ? tr(context, 'بالجنيه السوداني (SDG)', 'Sudanese pounds (SDG)')
                                  : sharedCurrency,
                            ),
                        ],
                      ),
                      const SizedBox(height: 10),
                      if (childInvoices.isEmpty)
                        Text(tr(context, 'لا توجد فواتير هنا.', 'No invoices available.')),
                      for (final invoice in childInvoices) ...[
                        GuardianInvoiceCard(
                          invoice: invoice,
                          showCurrency: sharedCurrency.isEmpty,
                          printAction: InvoicePrintButton(invoice: InvoicePrintData.fromInvoice(invoice,
                            institution: PortalApiClient.instance.institution?['name']?.toString(),
                              logoSource: PortalApiClient.instance.institution?['logo_url']?.toString(),
                            student: selectedId != null && invoice['student_id'] == selectedId
                                ? (selectedStudent?['full_name']?.toString()) : null,
                            branch: selectedStudent?['branch_id'] != null &&
                                selectedStudent?['branch_id'] == invoice['branch_id']
                                ? (selectedStudent?['branch_name']?.toString()) : null,
                          )),
                          onBankakNotice: () =>
                              _showBankakNoticeDialog(context, invoice),
                        ),
                        const SizedBox(height: 10),
                      ],
                    ],
                    if (_tabIndex == 2) ...[
                  if (_classroomLearning && classroomChild != null)
                    Card(child: ListTile(
                          leading: const Icon(Icons.class_outlined),
                          title: Text(tr(context, 'دروس وواجبات الفصل', 'Class lessons and homework')),
                          trailing: const Icon(Icons.chevron_right),
                          onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => ClassroomPortalScreen(child: classroomChild, childName: selectedStudent?['full_name']?.toString()))),
                        )),
                  PublishedResultsPanel(rows: _publishedResults.where((r) => selectedId != null && r['student_id'].toString() == selectedId.toString()).toList()),
                  const SizedBox(height: 16),
                  Text(tr(context, 'درجات سابقة (${childGrades.length})', 'Previous grades (${childGrades.length})'), style: Theme.of(context).textTheme.titleMedium),
                  const SizedBox(height: 8),
                  ...childGrades.map((g) => Card(
                        child: ListTile(
                          title: Text(g['subject_name']?.toString() ?? ''),
                          trailing: Text('${g['score']} / ${g['max_score']} (${g['grade_letter']})'),
                        ),
                      )),
                  const SizedBox(height: 16),
                  Text(tr(context, 'آخر أيام الحضور (${childAttendance.length})', 'Recent attendance (${childAttendance.length})'), style: Theme.of(context).textTheme.titleMedium),
                  const SizedBox(height: 8),
                  ...childAttendance.map((a) => Card(
                        child: ListTile(
                          title: Text(tr(context, 'التاريخ: ${a['attendance_date']}', 'Date: ${a['attendance_date']}')),
                          trailing: Text(switch (a['status']) { 'present' => tr(context, 'حاضر', 'Present'), 'absent' => tr(context, 'غائب', 'Absent'), 'late' => tr(context, 'متأخر', 'Late'), 'excused' => tr(context, 'بعذر', 'Excused'), _ => a['status']?.toString() ?? '', }),
                        ),
                      )),
                ],
                if (_tabIndex == 3) ...[
                  Text(tr(context, 'تنبيهات الدفع والحضور (${_notices.length})', 'Transfer and attendance notices (${_notices.length})'), style: Theme.of(context).textTheme.titleMedium),
                  const SizedBox(height: 8),
                  if (_notices.isEmpty && childAttendance.where((a) => a['status'] == 'absent' || a['status'] == 'late').isEmpty)
                    Card(
                      child: ListTile(
                        leading: CircleAvatar(
                          backgroundColor: palette.hrBg,
                          child: Icon(Icons.notifications_none_outlined, color: palette.hrFg),
                        ),
                        title: Text(tr(context, 'لا توجد تنبيهات', 'No notices or alerts')),
                        subtitle: Text(tr(context, 'هنا تتابع تحويلات بنكك وتنبيهات الغياب والتأخير.', 'Bankak transfer updates and absence or lateness alerts appear here.')),
                      ),
                    )
                  else ...[
                    ..._notices.map((n) {
                      final st = n['status']?.toString() ?? 'pending';
                      final statusLabel = switch (st) {
                        'approved' when n['match_confirmed'] == true => tr(context, 'الدفع مؤكد ومطابق لكشف البنك', 'Match confirmed'),
                        'approved' when n['manually_confirmed'] == true => tr(context, 'الدفع مؤكد، ولم يُربط بكشف البنك بعد', 'Payment confirmed; bank reconciliation pending'),
                        'approved' => tr(context, 'مقبول سابقاً، ولم تُؤكّد مطابقته مع كشف البنك', 'Previously approved; match unverified'),
                        'rejected' => tr(context, 'لم يقبل المحاسب هذا البلاغ', 'Rejected by accountant'),
                        _ => tr(context, 'بانتظار مراجعة المحاسب', 'Awaiting review'),
                      };
                      return ActionCard(
                        icon: CircleAvatar(
                          backgroundColor: st == 'approved' ? palette.academicBg : palette.financeBg,
                          child: Icon(Icons.account_balance_wallet_outlined,
                            color: st == 'approved' ? palette.academicFg : palette.financeFg),
                        ),
                        title: Text(tr(context, 'بلاغ تحويل بنكك', 'Bankak notice')),
                        details: [
                          if ((n['reference_no']?.toString() ?? '').isNotEmpty)
                            LtrLabel(n['reference_no'].toString()),
                          if (n['receipt_reference_missing'] == true && st == 'pending')
                            Text(tr(context, 'رقم العملية غير ظاهر في الصورة المرفقة. أرسل لقسم المالية إيصالاً كاملاً أو زوّده برقم العملية الصحيح.',
                              'The attached image does not show the transaction number. Give the finance team a full receipt or the correct transaction number.')),
                          Text(tr(context,
                            'المبلغ: ${n['amount']} • ${n['bank_name'] ?? ''}',
                            'Amount: ${n['amount']} • ${n['bank_name'] ?? ''}')),
                        ],
                        actions: [ReviewBadge(statusLabel)],
                      );
                    }),
                    ...childAttendance
                        .where((a) => a['status'] == 'absent' || a['status'] == 'late')
                        .map((a) => Card(
                              child: ListTile(
                                leading: CircleAvatar(
                                  backgroundColor: palette.hrBg,
                                  child: Icon(Icons.event_busy_outlined, color: palette.hrFg),
                                ),
                                title: Text(a['status'] == 'absent' ? tr(context, 'تنبيه غياب عن المدرسة', 'Absence alert') : tr(context, 'تنبيه تأخير صباحي', 'Late arrival alert')),
                                subtitle: Text(tr(context, 'التاريخ: ${a['attendance_date']}', 'Date: ${a['attendance_date']}')),
                              ),
                            )),
                  ],
                ],
              ],
            ),
    );
  }
}
