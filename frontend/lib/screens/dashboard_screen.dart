import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import '../main.dart';
import '../services/api_client.dart';
import '../theme/app_theme.dart';
import '../widgets/change_password_dialog.dart';
import '../widgets/institution_logo.dart';
import 'admissions_screen.dart';
import 'ai_assistant_screen.dart';
import 'attendance_screen.dart';
import 'audit_logs_screen.dart';
import 'bank_reconciliation_screen.dart';
import 'behavior_screen.dart';
import 'branches_screen.dart';
import 'courses_screen.dart';
import 'employees_screen.dart';
import 'exams_screen.dart';
import 'fee_structures_screen.dart';
import 'financial_settings_screen.dart';
import 'fiscal_closing_screen.dart';
import 'grades_subjects_screen.dart';
import 'inventory_screen.dart';
import 'invoices_screen.dart';
import 'login_screen.dart';
import 'payroll_screen.dart';
import 'question_bank_screen.dart';
import 'reports_screen.dart';
import 'staff_attendance_screen.dart';
import 'timetable_screen.dart';
import 'transport_screen.dart';

class DashboardScreen extends StatefulWidget {
  const DashboardScreen({super.key});

  @override
  State<DashboardScreen> createState() => _DashboardScreenState();
}

class _DashboardScreenState extends State<DashboardScreen> {
  List<Map<String, dynamic>> _branches = [];
  int? _selectedBranchId;
  String _selectedModuleKey = 'all';
  List<Map<String, dynamic>> _liveStudents = [];
  bool _loading = true;
  String? _error;

  @override
  void initState() {
    super.initState();
    _selectedBranchId = ApiClient.instance.activeBranchId;
    _loadInitial();
    if (ApiClient.instance.currentUser?['must_change_password'] == true) {
      WidgetsBinding.instance.addPostFrameCallback((_) async {
        if (!mounted) return;
        final ok = await showChangePasswordDialog(context, forced: true);
        if (!ok && mounted) {
          ApiClient.instance.logout();
          Navigator.of(context).pushReplacement(
            MaterialPageRoute(builder: (_) => const LoginScreen()),
          );
        }
      });
    }
  }

  Future<void> _loadInitial() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final api = ApiClient.instance;
      final branches = api.hasPermission('branches.view')
          ? await api.fetchBranches()
          : <Map<String, dynamic>>[];
      final students = api.hasPermission('students.view')
          ? await api.fetchStudents(branchId: _selectedBranchId)
          : <Map<String, dynamic>>[];
      if (mounted) {
        setState(() {
          _branches = branches;
          if (_selectedBranchId == null && !api.isSuperAdmin && branches.isNotEmpty) {
            _selectedBranchId = int.tryParse(branches.first['id'].toString());
          }
          _liveStudents = students;
        });
      }
    } catch (e) {
      if (mounted) {
        setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
      }
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _loadStudents() async {
    try {
      final students = await ApiClient.instance.fetchStudents(branchId: _selectedBranchId);
      if (mounted) setState(() => _liveStudents = students);
    } catch (_) {}
  }

  Future<void> _showStudentPortalDialog(Map<String, dynamic> s) async {
    Map<String, dynamic>? resetResult;
    bool resetting = false;

    await showDialog(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, setDialogState) {
          final gEmail = resetResult?['guardian']?['email']?.toString() ??
              s['guardian_portal_email']?.toString() ??
              'غير منشأ بعد';
          final sEmail = resetResult?['student']?['email']?.toString() ??
              s['student_portal_email']?.toString() ??
              'غير منشأ بعد';
          final gPass = resetResult?['guardian']?['temporary_password']?.toString();
          final sPass = resetResult?['student']?['temporary_password']?.toString();

          return AlertDialog(
            title: Text('حسابات بوابة الأسرة والطالب — ${s['full_name']}'),
            content: SingleChildScrollView(
              child: Column(
                mainAxisSize: MainAxisSize.min,
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text('ولي الأمر: ${s['guardian_name'] ?? ''}'),
                  Text('إيميل الدخول (ولي الأمر): $gEmail', style: const TextStyle(fontWeight: FontWeight.w600)),
                  if (gPass != null)
                    Text('كلمة المرور المؤقتة الجديدة: $gPass', style: const TextStyle(color: AppTheme.academicFg, fontWeight: FontWeight.bold)),
                  const Divider(height: 20),
                  Text('الطالب: ${s['full_name']} (${s['academic_code']})'),
                  Text('إيميل الدخول (الطالب): $sEmail', style: const TextStyle(fontWeight: FontWeight.w600)),
                  if (sPass != null)
                    Text('كلمة المرور المؤقتة الجديدة: $sPass', style: const TextStyle(color: AppTheme.academicFg, fontWeight: FontWeight.bold)),
                  const SizedBox(height: 12),
                  const Text(
                    'يسجّل ولي الأمر والطالب الدخول عبر تطبيق (بوابة الأسرة والطالب) باستخدام البريد الإلكتروني أعلاه وكلمة المرور المؤقتة.',
                    style: TextStyle(fontSize: 12, color: AppTheme.navySecondary),
                  ),
                ],
              ),
            ),
            actions: [
              TextButton.icon(
                onPressed: () {
                  final text = [
                    'بوابة ولي الأمر: $gEmail${gPass != null ? ' | كلمة المرور: $gPass' : ''}',
                    'بوابة الطالب: $sEmail${sPass != null ? ' | كلمة المرور: $sPass' : ''}',
                  ].join('\n');
                  Clipboard.setData(ClipboardData(text: text));
                  ScaffoldMessenger.of(context).showSnackBar(
                    const SnackBar(content: Text('تم نسخ بيانات البوابة للحافظة.')),
                  );
                },
                icon: const Icon(Icons.copy, size: 16),
                label: const Text('نسخ'),
              ),
              FilledButton(
                onPressed: resetting
                    ? null
                    : () async {
                        setDialogState(() => resetting = true);
                        try {
                          final res = await ApiClient.instance.resetStudentPortalAccounts(
                            int.parse(s['id'].toString()),
                            resetPasswords: true,
                          );
                          if (ctx.mounted) {
                            setDialogState(() {
                              resetResult = Map<String, dynamic>.from(res['portal_accounts'] as Map? ?? {});
                              resetting = false;
                            });
                          }
                          _loadStudents();
                        } catch (e) {
                          if (ctx.mounted) {
                            setDialogState(() => resetting = false);
                            ScaffoldMessenger.of(ctx).showSnackBar(
                              SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
                            );
                          }
                        }
                      },
                child: resetting
                    ? const SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
                    : const Text('إصدار / إعادة ضبط كلمة المرور'),
              ),
              TextButton(onPressed: () => Navigator.pop(ctx), child: const Text('إغلاق')),
            ],
          );
        },
      ),
    );
  }

  Future<void> _openFiscalLockScreen() async {
    final assigned = ApiClient.instance.activeBranchId;
    final choices = _branches.where((branch) => assigned == null || int.tryParse(branch['id'].toString()) == assigned).toList();
    if (choices.isEmpty) {
      ScaffoldMessenger.of(context).showSnackBar(const SnackBar(content: Text('تعذر التحقق من الفرع. لم يُفتح قفل الفترة.')));
      return;
    }
    final branch = assigned != null
        ? choices.first
        : await showDialog<Map<String, dynamic>>(
            context: context,
            builder: (ctx) => SimpleDialog(
              title: const Text('اختر الفرع المراد قفل فترته'),
              children: [
                for (final candidate in choices)
                  SimpleDialogOption(onPressed: () => Navigator.pop(ctx, candidate), child: Text(candidate['name'].toString())),
              ],
            ),
          );
    if (branch == null || !mounted) return;
    final id = int.tryParse(branch['id'].toString());
    if (id == null) return;
    Navigator.of(context).push(MaterialPageRoute(
      builder: (_) => FiscalClosingScreen(branchId: id, branchName: branch['name'].toString()),
    ));
  }

  int get _effectiveBranchId =>
      _selectedBranchId ??
      ApiClient.instance.activeBranchId ??
      (_branches.isNotEmpty ? int.parse(_branches.first['id'].toString()) : 1);

  String get _effectiveBranchName {
    if (_selectedBranchId == null) return 'جميع الأفرع (الإدارة العليا)';
    final found = _branches.where((b) => int.tryParse(b['id'].toString()) == _selectedBranchId).toList();
    if (found.isNotEmpty) return found.first['name'].toString();
    return ApiClient.instance.currentUser?['branch_name']?.toString() ?? 'الفرع النشط';
  }

  @override
  Widget build(BuildContext context) {
    final isWide = MediaQuery.of(context).size.width >= 960;
    final api = ApiClient.instance;
    final userName = api.currentUser?['name']?.toString() ?? 'المستخدم';
    final institutionName = api.institution?['name']?.toString() ?? 'مدار الأفرع';
    final isGlobalScope = api.isSuperAdmin || api.activeBranchId == null;

    final hasFinanceModule = api.hasPermission('invoices.view') ||
        api.hasPermission('invoices.manage') ||
        api.hasPermission('payments.reconcile') ||
        api.hasPermission('fees.manage') ||
        (api.hasPermission('fiscal.close') && ['finance_manager', 'super_admin'].contains(api.currentUser?['role']));

    final hasAcademicModule = api.hasPermission('students.view') ||
        api.hasPermission('students.admit') ||
        api.hasPermission('attendance.manage') ||
        api.hasPermission('timetable.manage') ||
        api.hasPermission('exams.manage') ||
        api.hasPermission('exams.print') ||
        (api.hasAddonFeature('courses') && api.hasPermission('courses.manage'));

    final hasHrModule = api.hasAddonFeature('hr_payroll') &&
        (api.hasPermission('hr.manage') || api.hasPermission('hr.attendance') || api.hasPermission('payroll.manage'));

    final hasInventoryModule = (api.hasAddonFeature('inventory') && api.hasPermission('inventory.manage')) ||
        (api.hasAddonFeature('transport') && api.hasPermission('transport.manage'));

    final modules = [
      if (hasFinanceModule)
        {
          'key': 'finance',
          'title': 'المالية والأقساط',
          'sub': 'الفواتير والمطابقة البنكية',
          'bg': AppTheme.financeBg,
          'fg': AppTheme.financeFg,
          'icon': Icons.account_balance_outlined,
        },
      if (hasAcademicModule)
        {
          'key': 'academic',
          'title': 'الشؤون الأكاديمية',
          'sub': 'الطلاب، الحضور، والجداول',
          'bg': AppTheme.academicBg,
          'fg': AppTheme.academicFg,
          'icon': Icons.school_outlined,
        },
      if (hasHrModule)
        {
          'key': 'hr',
          'title': 'الموارد البشرية',
          'sub': 'الكوادر، الباركود، والرواتب',
          'bg': AppTheme.hrBg,
          'fg': AppTheme.hrFg,
          'icon': Icons.badge_outlined,
        },
      if (hasInventoryModule)
        {
          'key': 'inventory',
          'title': 'المخازن والخدمات',
          'sub': 'المستودعات، العهد، والترحيل',
          'bg': AppTheme.inventoryBg,
          'fg': AppTheme.inventoryFg,
          'icon': Icons.inventory_2_outlined,
        },
    ];

    bool showCategory(String cat) => _selectedModuleKey == 'all' || _selectedModuleKey == cat;
    final roleTitle = switch (api.currentUser?['role']?.toString()) {
      'super_admin' => 'لوحة الإدارة التنفيذية الشاملة',
      'branch_director' => 'مساحة عمل مدير الفرع',
      'vice_principal' => 'مساحة عمل الوكيل الإداري',
      'finance_manager' => 'مساحة عمل المدير المالي',
      'accountant' => 'مساحة عمل المحاسبة والمصادقة',
      'hr_officer' => 'مساحة عمل الموارد البشرية والباركود',
      'admissions' => 'مساحة عمل القبول والتسجيل',
      'academic_supervisor' => 'مساحة عمل الإشراف الأكاديمي',
      'teacher' => 'مساحة عمل المعلم والمناهج',
      'exam_office' => 'مساحة عمل مكتب الامتحانات',
      'storekeeper' => 'مساحة عمل أمين المخزن',
      _ => 'مساحة العمل',
    };

    return Scaffold(
      appBar: AppBar(
        title: Row(
          children: [
            InstitutionLogo(
              logoUrl: api.institution?['logo_url']?.toString(),
              size: 32,
              borderRadius: 8,
            ),
            const SizedBox(width: 10),
            Expanded(
              child: Text(
                '$institutionName — $userName',
                overflow: TextOverflow.ellipsis,
              ),
            ),
          ],
        ),
        actions: [
          IconButton(
            tooltip: 'تغيير كلمة المرور',
            onPressed: () async {
              final changed = await showChangePasswordDialog(context);
              if (changed && context.mounted) {
                ScaffoldMessenger.of(context).showSnackBar(
                  const SnackBar(content: Text('تم تحديث كلمة المرور بنجاح.')),
                );
              }
            },
            icon: const Icon(Icons.lock_reset_outlined),
          ),
          IconButton(
            tooltip: 'تبديل اللغة (AR / EN)',
            onPressed: () {
              staffAppLocale.value = staffAppLocale.value.languageCode == 'ar'
                  ? const Locale('en')
                  : const Locale('ar');
            },
            icon: const Icon(Icons.language_outlined),
          ),
          if (api.hasPermission('students.admit'))
            Padding(
              padding: const EdgeInsets.symmetric(horizontal: 8),
              child: TextButton.icon(
                onPressed: () async {
                  await Navigator.of(context).push(
                    MaterialPageRoute(builder: (_) => AdmissionsScreen(branchId: _effectiveBranchId, branches: _branches)),
                  );
                  _loadStudents();
                },
                style: TextButton.styleFrom(
                  backgroundColor: Colors.white,
                  foregroundColor: AppTheme.navyPrimary,
                ),
                icon: const Icon(Icons.person_add_alt_1_outlined, size: 18),
                label: const Text('تسجيل طالب'),
              ),
            ),
          IconButton(
            tooltip: 'تسجيل الخروج',
            onPressed: () {
              api.logout();
              Navigator.of(context).pushReplacement(
                MaterialPageRoute(builder: (_) => const LoginScreen()),
              );
            },
            icon: const Icon(Icons.logout_rounded),
          ),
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
                          onPressed: _loadInitial,
                          icon: const Icon(Icons.refresh),
                          label: const Text('إعادة المحاولة'),
                        ),
                      ],
                    ),
                  ),
                )
              : RefreshIndicator(
              onRefresh: _loadInitial,
              child: SingleChildScrollView(
                physics: const AlwaysScrollableScrollPhysics(),
                padding: const EdgeInsets.all(20),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    // Strict Branch Lock / Selector
                    if (_branches.isEmpty && api.hasPermission('branches.manage'))
                      Padding(
                        padding: const EdgeInsets.only(bottom: 16),
                        child: Card(
                          color: AppTheme.academicBg,
                          child: ListTile(
                            leading: const Icon(Icons.add_business_outlined, color: AppTheme.academicFg),
                            title: const Text('الخطوة التالية: إضافة الفرع الأول للمدرسة'),
                            subtitle: const Text('قاعدة البيانات مهيأة ونظيفة. أنشئ الفرع الأول للبدء بإضافة الرسوم والموظفين والطلاب.'),
                            trailing: FilledButton(
                              onPressed: () async {
                                await Navigator.of(context).push(
                                  MaterialPageRoute(builder: (_) => const BranchesScreen()),
                                );
                                _loadInitial();
                              },
                              child: const Text('إضافة فرع'),
                            ),
                          ),
                        ),
                      ),
                    Card(
                      child: Padding(
                        padding: const EdgeInsets.all(16),
                        child: Wrap(
                          spacing: 16,
                          runSpacing: 12,
                          crossAxisAlignment: WrapCrossAlignment.center,
                          alignment: WrapAlignment.spaceBetween,
                          children: [
                            Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(
                                  roleTitle,
                                  style: Theme.of(context).textTheme.titleMedium?.copyWith(color: AppTheme.forestPrimary),
                                ),
                                Text(
                                  '${isGlobalScope ? 'النطاق النشط (إدارة عليا)' : 'الفرع المخصص'} • $_effectiveBranchName',
                                ),
                                if (ApiClient.instance.institution?['license'] is Map)
                                  Padding(
                                    padding: const EdgeInsets.only(top: 6),
                                    child: Wrap(
                                      spacing: 8,
                                      children: [
                                        Chip(
                                          visualDensity: VisualDensity.compact,
                                          avatar: const Icon(Icons.workspace_premium_outlined, size: 16, color: AppTheme.goldAccent),
                                          label: Text(
                                            'الباقة: ${(ApiClient.instance.institution!['license'] as Map)['plan_label_ar'] ?? 'مخصصة'}',
                                            style: const TextStyle(fontSize: 12),
                                          ),
                                        ),
                                      ],
                                    ),
                                  ),
                              ],
                            ),
                            if (isGlobalScope && _branches.isNotEmpty)
                              SizedBox(
                                width: 280,
                                child: DropdownButtonFormField<int?>(
                                  initialValue: _selectedBranchId,
                                  items: [
                                    const DropdownMenuItem<int?>(value: null, child: Text('جميع الأفرع (الإدارة العليا)')),
                                    ..._branches.map((b) => DropdownMenuItem<int?>(
                                          value: int.parse(b['id'].toString()),
                                          child: Text('${b['name']} (${b['currency_code']})'),
                                        )),
                                  ],
                                  onChanged: (v) {
                                    setState(() => _selectedBranchId = v);
                                    _loadStudents();
                                  },
                                ),
                              )
                            else
                              Chip(
                                avatar: const Icon(Icons.lock_outline, size: 16, color: AppTheme.skyPrimary),
                                label: Text(_effectiveBranchName),
                              ),
                          ],
                        ),
                      ),
                    ),
                    const SizedBox(height: 16),

                    // Dynamic Permission & Feature-Gated Actions
                    if (_selectedModuleKey != 'all')
                      Padding(
                        padding: const EdgeInsets.only(bottom: 8),
                        child: ActionChip(
                          avatar: const Icon(Icons.clear_all, size: 18),
                          label: const Text('إظهار كل الأدوات المتاحة'),
                          onPressed: () => setState(() => _selectedModuleKey = 'all'),
                        ),
                      ),
                    Wrap(
                      spacing: 10,
                      runSpacing: 10,
                      children: [
                        if (showCategory('academic') && api.hasPermission('branches.manage'))
                          ActionChip(
                            avatar: const Icon(Icons.apartment_outlined, size: 18, color: AppTheme.financeFg),
                            label: const Text('إدارة الأفرع'),
                            onPressed: () async {
                              await Navigator.of(context).push(
                                MaterialPageRoute(builder: (_) => const BranchesScreen()),
                              );
                              _loadInitial();
                            },
                          ),
                        if (api.hasPermission('setup.manage') ||
                            api.hasPermission('courses.manage') ||
                            api.hasPermission('timetable.manage') ||
                            api.hasPermission('fees.manage') ||
                            api.hasPermission('students.admit'))
                          ActionChip(
                            avatar: const Icon(Icons.class_outlined, size: 18, color: AppTheme.academicFg),
                            label: const Text('الصفوف والمواد الدراسية'),
                            onPressed: () => Navigator.of(context).push(
                              MaterialPageRoute(builder: (_) => GradesSubjectsScreen(branchId: _effectiveBranchId)),
                            ),
                          ),
                        if (api.hasPermission('students.admit'))
                          ActionChip(
                            avatar: const Icon(Icons.person_add_outlined, size: 18, color: AppTheme.academicFg),
                            label: const Text('بوابة القبول والتسجيل'),
                            onPressed: () async {
                              await Navigator.of(context).push(
                                MaterialPageRoute(
                                  builder: (_) => AdmissionsScreen(branchId: _effectiveBranchId, branches: _branches),
                                ),
                              );
                              _loadStudents();
                            },
                          ),
                        if (api.hasPermission('fees.manage'))
                          ActionChip(
                            avatar: const Icon(Icons.payments_outlined, size: 18, color: AppTheme.hrFg),
                            label: const Text('هياكل الرسوم والخصومات'),
                            onPressed: () => Navigator.of(context).push(
                              MaterialPageRoute(builder: (_) => FeeStructuresScreen(branchId: _effectiveBranchId)),
                            ),
                          ),
                        if (api.hasPermission('fees.manage') || api.hasPermission('setup.manage'))
                          ActionChip(
                            avatar: const Icon(Icons.tune_outlined, size: 18, color: AppTheme.financeFg),
                            label: const Text('الإعدادات المالية والرواتب'),
                            onPressed: () => Navigator.of(context).push(
                              MaterialPageRoute(builder: (_) => FinancialSettingsScreen(branchId: _selectedBranchId)),
                            ),
                          ),
                        if (api.hasPermission('reports.view'))
                          ActionChip(
                            avatar: const Icon(Icons.analytics_outlined, size: 18, color: AppTheme.skyPrimary),
                            label: const Text('التقارير لأصحاب الشأن'),
                            onPressed: () => Navigator.of(context).push(
                              MaterialPageRoute(builder: (_) => ReportsScreen(branchId: _selectedBranchId)),
                            ),
                          ),
                        if (api.hasPermission('invoices.view'))
                          ActionChip(
                            avatar: const Icon(Icons.receipt_long_outlined, size: 18, color: AppTheme.financeFg),
                            label: const Text('الفواتير والأقساط'),
                            onPressed: () => Navigator.of(context).push(
                              MaterialPageRoute(builder: (_) => InvoicesScreen(branchId: _selectedBranchId)),
                            ),
                          ),
                        if (api.hasPermission('payments.reconcile'))
                          ActionChip(
                            avatar: const Icon(Icons.account_balance_wallet_outlined, size: 18, color: AppTheme.financeFg),
                            label: const Text('المطابقة البنكية وإشعارات بنكك'),
                            onPressed: () => Navigator.of(context).push(
                              MaterialPageRoute(builder: (_) => BankReconciliationScreen(branchId: _effectiveBranchId)),
                            ),
                          ),
                        if ((api.hasPermission('fiscal.close') && ['finance_manager', 'super_admin'].contains(api.currentUser?['role'])))
                          ActionChip(
                            avatar: const Icon(Icons.lock_clock_outlined, size: 18, color: AppTheme.financeFg),
                            label: const Text('قفل فترة الترحيل'),
                            onPressed: _openFiscalLockScreen,
                          ),
                        if (api.hasPermission('attendance.manage'))
                          ActionChip(
                            avatar: const Icon(Icons.fact_check_outlined, size: 18, color: AppTheme.academicFg),
                            label: const Text('حضور الطلاب'),
                            onPressed: () => Navigator.of(context).push(
                              MaterialPageRoute(builder: (_) => AttendanceScreen(branchId: _selectedBranchId)),
                            ),
                          ),
                        if (api.hasAddonFeature('hr_payroll') && api.hasPermission('hr.attendance'))
                          ActionChip(
                            avatar: const Icon(Icons.qr_code_scanner_outlined, size: 18, color: AppTheme.hrFg),
                            label: const Text('حضور الموظفين بالباركود'),
                            onPressed: () => Navigator.of(context).push(
                              MaterialPageRoute(builder: (_) => StaffAttendanceScreen(branchId: _selectedBranchId)),
                            ),
                          ),
                        if (api.hasPermission('timetable.manage'))
                          ActionChip(
                            avatar: const Icon(Icons.schedule_outlined, size: 18, color: AppTheme.inventoryFg),
                            label: const Text('الجداول الدراسية'),
                            onPressed: () => Navigator.of(context).push(
                              MaterialPageRoute(builder: (_) => TimetableScreen(branchId: _effectiveBranchId)),
                            ),
                          ),
                        if (api.hasPermission('exams.manage') || api.hasPermission('exams.print'))
                          ActionChip(
                            avatar: const Icon(Icons.assignment_turned_in_outlined, size: 18, color: AppTheme.academicFg),
                            label: const Text('الامتحانات والشهادات'),
                            onPressed: () => Navigator.of(context).push(
                              MaterialPageRoute(builder: (_) => ExamsScreen(branchId: _effectiveBranchId)),
                            ),
                          ),
                        if (api.hasAddonFeature('courses') && api.hasPermission('courses.manage'))
                          ActionChip(
                            avatar: const Icon(Icons.menu_book_outlined, size: 18, color: AppTheme.financeFg),
                            label: const Text('المواد والمقررات والواجبات'),
                            onPressed: () => Navigator.of(context).push(
                              MaterialPageRoute(builder: (_) => CoursesScreen(branchId: _effectiveBranchId)),
                            ),
                          ),
                        if (api.hasAddonFeature('behavior') && api.hasPermission('behavior.manage'))
                          ActionChip(
                            avatar: const Icon(Icons.star_outline, size: 18, color: AppTheme.academicFg),
                            label: const Text('السلوك والواتساب'),
                            onPressed: () => Navigator.of(context).push(
                              MaterialPageRoute(builder: (_) => BehaviorScreen(branchId: _selectedBranchId)),
                            ),
                          ),
                        if (api.hasAddonFeature('question_bank') && api.hasPermission('questions.manage'))
                          ActionChip(
                            avatar: const Icon(Icons.quiz_outlined, size: 18, color: AppTheme.inventoryFg),
                            label: const Text('بنك الأسئلة'),
                            onPressed: () => Navigator.of(context).push(
                              MaterialPageRoute(builder: (_) => QuestionBankScreen(branchId: _effectiveBranchId)),
                            ),
                          ),
                        if (api.hasAddonFeature('hr_payroll') && api.hasPermission('hr.manage'))
                          ActionChip(
                            avatar: const Icon(Icons.badge_outlined, size: 18, color: AppTheme.hrFg),
                            label: const Text('الموظفون والعقود'),
                            onPressed: () => Navigator.of(context).push(
                              MaterialPageRoute(builder: (_) => EmployeesScreen(branchId: _effectiveBranchId)),
                            ),
                          ),
                        if (api.hasAddonFeature('hr_payroll') && api.hasPermission('payroll.manage'))
                          ActionChip(
                            avatar: const Icon(Icons.calculate_outlined, size: 18, color: AppTheme.hrFg),
                            label: const Text('مسيرات الرواتب'),
                            onPressed: () => Navigator.of(context).push(
                              MaterialPageRoute(builder: (_) => PayrollScreen(branchId: _effectiveBranchId)),
                            ),
                          ),
                        if (api.hasAddonFeature('inventory') && api.hasPermission('inventory.manage'))
                          ActionChip(
                            avatar: const Icon(Icons.inventory_2_outlined, size: 18, color: AppTheme.inventoryFg),
                            label: const Text('المخازن والعهد'),
                            onPressed: () => Navigator.of(context).push(
                              MaterialPageRoute(builder: (_) => InventoryScreen(branchId: _selectedBranchId)),
                            ),
                          ),
                        if (api.hasAddonFeature('transport') && api.hasPermission('transport.manage'))
                          ActionChip(
                            avatar: const Icon(Icons.directions_bus_outlined, size: 18, color: AppTheme.hrFg),
                            label: const Text('خطوط الترحيل'),
                            onPressed: () => Navigator.of(context).push(
                              MaterialPageRoute(builder: (_) => TransportScreen(branchId: _effectiveBranchId)),
                            ),
                          ),
                        if (api.hasAddonFeature('ai_assistant') && api.hasPermission('ai.use'))
                          ActionChip(
                            avatar: const Icon(Icons.auto_awesome_outlined, size: 18, color: AppTheme.academicFg),
                            label: const Text('المساعد التعليمي (AI)'),
                            onPressed: () => Navigator.of(context).push(
                              MaterialPageRoute(builder: (_) => AiAssistantScreen(branchId: _effectiveBranchId)),
                            ),
                          ),
                        if (api.hasPermission('reports.view') || api.hasPermission('setup.manage'))
                          ActionChip(
                            avatar: const Icon(Icons.history_edu_outlined, size: 18, color: AppTheme.navyPrimary),
                            label: const Text('سجل المراجعة والتدقيق'),
                            onPressed: () => Navigator.of(context).push(
                              MaterialPageRoute(builder: (_) => AuditLogsScreen(branchId: _selectedBranchId)),
                            ),
                          ),
                      ],
                    ),
                    const SizedBox(height: 16),

                    // 4 Module Overview Cards
                    GridView.builder(
                      shrinkWrap: true,
                      physics: const NeverScrollableScrollPhysics(),
                      gridDelegate: SliverGridDelegateWithFixedCrossAxisCount(
                        crossAxisCount: isWide ? 4 : 2,
                        mainAxisSpacing: 12,
                        crossAxisSpacing: 12,
                        childAspectRatio: isWide ? 1.85 : 1.45,
                      ),
                      itemCount: modules.length,
                      itemBuilder: (context, index) {
                        final m = modules[index];
                        final key = m['key'] as String;
                        final isSelected = _selectedModuleKey == key;
                        return InkWell(
                          onTap: () => setState(() {
                            _selectedModuleKey = isSelected ? 'all' : key;
                          }),
                          borderRadius: BorderRadius.circular(16),
                          child: Container(
                            padding: const EdgeInsets.all(16),
                            decoration: BoxDecoration(
                              color: m['bg'] as Color,
                              borderRadius: BorderRadius.circular(16),
                              border: Border.all(
                                color: isSelected ? (m['fg'] as Color) : Colors.transparent,
                                width: 1.5,
                              ),
                            ),
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              mainAxisAlignment: MainAxisAlignment.spaceBetween,
                              children: [
                                Row(
                                  mainAxisAlignment: MainAxisAlignment.spaceBetween,
                                  children: [
                                    Text(
                                      m['title'] as String,
                                      style: TextStyle(color: m['fg'] as Color, fontWeight: FontWeight.w700, fontSize: 14),
                                    ),
                                    Icon(m['icon'] as IconData, color: m['fg'] as Color, size: 20),
                                  ],
                                ),
                                Text(
                                  m['sub'] as String,
                                  style: const TextStyle(fontSize: 12, color: AppTheme.navySecondary),
                                ),
                              ],
                            ),
                          ),
                        );
                      },
                    ),
                    const SizedBox(height: 16),

                    // Live Students Card
                    if (api.hasPermission('students.view'))
                      Card(
                        child: Padding(
                          padding: const EdgeInsets.all(20),
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text('الطلاب المسجلون (${_liveStudents.length})', style: Theme.of(context).textTheme.titleMedium),
                              const SizedBox(height: 12),
                              if (_liveStudents.isEmpty)
                                const Text('لا يوجد طلاب مسجلون في هذا النطاق بعد.')
                              else
                                ..._liveStudents.take(10).map((s) => Column(
                                      children: [
                                        ListTile(
                                          contentPadding: EdgeInsets.zero,
                                          leading: const CircleAvatar(
                                            backgroundColor: AppTheme.academicBg,
                                            child: Icon(Icons.person_outline, color: AppTheme.academicFg),
                                          ),
                                          title: Text('${s['full_name']} (${s['academic_code']})'),
                                          subtitle: Text(
                                            '${s['branch_name'] ?? ''} • ${s['grade_level']} • خصم الإخوة: ${s['sibling_discount_percent']}%\n'
                                            'بوابة الطالب: ${s['student_portal_email'] ?? 'غير مفعّل'} • ولي الأمر: ${s['guardian_portal_email'] ?? 'غير مفعّل'}',
                                          ),
                                          isThreeLine: true,
                                          trailing: Wrap(
                                            spacing: 4,
                                            children: [
                                              if (api.hasPermission('students.admit'))
                                                IconButton(
                                                  tooltip: 'حسابات بوابة الأسرة والطالب',
                                                  icon: const Icon(Icons.vpn_key_outlined, color: AppTheme.academicFg),
                                                  onPressed: () => _showStudentPortalDialog(s),
                                                ),
                                              if (api.hasPermission('students.transfer') && _branches.length > 1)
                                                IconButton(
                                                  tooltip: 'نقل الطالب لفرع آخر',
                                                  icon: const Icon(Icons.swap_horiz_rounded, color: AppTheme.skyPrimary),
                                                  onPressed: () async {
                                                    final messenger = ScaffoldMessenger.of(context);
                                                    final currentId = int.parse(s['branch_id'].toString());
                                                    final other = _branches.firstWhere(
                                                      (b) => int.parse(b['id'].toString()) != currentId,
                                                      orElse: () => _branches.first,
                                                    );
                                                    final targetId = int.parse(other['id'].toString());
                                                    if (targetId == currentId) return;
                                                    try {
                                                      await api.transferStudent(int.parse(s['id'].toString()), targetId);
                                                      messenger.showSnackBar(
                                                        SnackBar(content: Text('تم نقل الطالب إلى ${other['name']} بنجاح.')),
                                                      );
                                                      _loadStudents();
                                                    } catch (e) {
                                                      messenger.showSnackBar(SnackBar(content: Text(e.toString())));
                                                    }
                                                  },
                                                ),
                                            ],
                                          ),
                                        ),
                                        const Divider(color: AppTheme.borderPrimary),
                                      ],
                                    )),
                            ],
                          ),
                        ),
                      ),
                  ],
                ),
              ),
            ),
    );
  }
}
