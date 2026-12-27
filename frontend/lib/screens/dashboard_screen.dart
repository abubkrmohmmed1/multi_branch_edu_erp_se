import 'package:flutter/material.dart';
import 'package:madar_ui/madar_ui.dart';
import 'package:flutter/services.dart';
import '../main.dart';
import '../services/api_client.dart';
import '../theme/app_theme.dart';
import '../widgets/change_password_dialog.dart';
import '../widgets/institution_logo.dart';
import '../widgets/student_transfer_dialog.dart';
import '../widgets/task_cards.dart';
import 'admissions_screen.dart';
import 'academic_setup_screen.dart';
import 'admin_academic_schedule_screen.dart';
import 'academic_results_screen.dart';
import 'supervisor_sections_screen.dart';
import 'classroom_staff_screen.dart';
import 'teacher_cover_screen.dart';
import 'teacher_schedule_screen.dart';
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
  final _liveStudents = ValueNotifier<List<Map<String, dynamic>>>([]);
  int _studentRequest = 0;
  bool _loading = true, _openingTransfer = false;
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
    final request = ++_studentRequest;
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final api = ApiClient.instance;
      final branches = api.hasPermission('branches.view')
          ? await api.fetchBranches()
          : <Map<String, dynamic>>[];
      final branchId = _selectedBranchId;
      final students = api.hasPermission('students.view')
          ? await api.fetchStudents(branchId: branchId)
          : <Map<String, dynamic>>[];
      if (mounted && request == _studentRequest) {
        setState(() {
          _branches = branches;
          _selectedBranchId = branchId;
        });
        _liveStudents.value = students;
      }
    } catch (e) {
      if (mounted && request == _studentRequest) {
        setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
      }
    } finally {
      if (mounted && request == _studentRequest) {
        setState(() => _loading = false);
      }
    }
  }

  Future<void> _loadStudents() async {
    if (!ApiClient.instance.hasPermission('students.view')) return;
    final request = ++_studentRequest;
    try {
      final students = await ApiClient.instance.fetchStudents(
        branchId: _selectedBranchId,
      );
      if (mounted && request == _studentRequest) _liveStudents.value = students;
    } catch (_) {}
  }

  @override
  void dispose() {
    _liveStudents.dispose();
    super.dispose();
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
          final gPass =
              resetResult?['guardian']?['temporary_password']?.toString();
          final sPass =
              resetResult?['student']?['temporary_password']?.toString();

          return AlertDialog(
            title: Text('حسابات بوابة الأسرة والطالب — ${s['full_name']}'),
            content: SingleChildScrollView(
              child: Column(
                mainAxisSize: MainAxisSize.min,
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text('ولي الأمر: ${s['guardian_name'] ?? ''}'),
                  Text(
                    'إيميل الدخول (ولي الأمر): $gEmail',
                    style: const TextStyle(fontWeight: FontWeight.w600),
                  ),
                  if (gPass != null)
                    Text(
                      'كلمة المرور المؤقتة الجديدة: $gPass',
                      style: TextStyle(
                        color: ReviewPalette.of(context).academicFg,
                        fontWeight: FontWeight.bold,
                      ),
                    ),
                  const Divider(height: 20),
                  Text('الطالب: ${s['full_name']} (${s['academic_code']})'),
                  Text(
                    'إيميل الدخول (الطالب): $sEmail',
                    style: const TextStyle(fontWeight: FontWeight.w600),
                  ),
                  if (sPass != null)
                    Text(
                      'كلمة المرور المؤقتة الجديدة: $sPass',
                      style: TextStyle(
                        color: ReviewPalette.of(context).academicFg,
                        fontWeight: FontWeight.bold,
                      ),
                    ),
                  const SizedBox(height: 12),
                  Text(
                    'يسجّل ولي الأمر والطالب الدخول عبر تطبيق (بوابة الأسرة والطالب) باستخدام البريد الإلكتروني أعلاه وكلمة المرور المؤقتة.',
                    style: TextStyle(
                      fontSize: 12,
                      color: ReviewPalette.of(context).navySecondary,
                    ),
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
                    const SnackBar(
                      content: Text('تم نسخ بيانات البوابة للحافظة.'),
                    ),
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
                          final res = await ApiClient.instance
                              .resetStudentPortalAccounts(
                            int.parse(s['id'].toString()),
                            resetPasswords: true,
                          );
                          if (ctx.mounted) {
                            setDialogState(() {
                              resetResult = Map<String, dynamic>.from(
                                res['portal_accounts'] as Map? ?? {},
                              );
                              resetting = false;
                            });
                          }
                          _loadStudents();
                        } catch (e) {
                          if (ctx.mounted) {
                            setDialogState(() => resetting = false);
                            ScaffoldMessenger.of(ctx).showSnackBar(
                              SnackBar(
                                content: Text(
                                  e.toString().replaceFirst('Exception: ', ''),
                                ),
                              ),
                            );
                          }
                        }
                      },
                child: resetting
                    ? SizedBox(
                        width: 16,
                        height: 16,
                        child: CircularProgressIndicator(
                          strokeWidth: 2,
                          color: ReviewPalette.of(context).onPrimaryAction,
                        ),
                      )
                    : const Text('إصدار / إعادة ضبط كلمة المرور'),
              ),
              TextButton(
                onPressed: () => Navigator.pop(ctx),
                child: const Text('إغلاق'),
              ),
            ],
          );
        },
      ),
    );
  }

  Future<void> _openFiscalLockScreen() async {
    final assigned = ApiClient.instance.activeBranchId;
    final choices = _branches
        .where(
          (branch) =>
              assigned == null ||
              int.tryParse(branch['id'].toString()) == assigned,
        )
        .toList();
    if (choices.isEmpty) {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(
            tr(
              context,
              'تعذر التحقق من الفرع. لم يُفتح قفل الفترة.',
              'Could not verify the branch. The period lock did not open.',
            ),
          ),
        ),
      );
      return;
    }
    final branch = assigned != null
        ? choices.first
        : await showDialog<Map<String, dynamic>>(
            context: context,
            builder: (ctx) => SimpleDialog(
              title: Text(
                tr(
                  ctx,
                  'اختر الفرع المراد قفل فترته',
                  'Choose a branch for the posting lock',
                ),
              ),
              children: [
                for (final candidate in choices)
                  SimpleDialogOption(
                    onPressed: () => Navigator.pop(ctx, candidate),
                    child: Text(candidate['name'].toString()),
                  ),
              ],
            ),
          );
    if (branch == null || !mounted) return;
    final id = int.tryParse(branch['id'].toString());
    if (id == null) return;
    Navigator.of(context).push(
      MaterialPageRoute(
        builder: (_) => FiscalClosingScreen(
          branchId: id,
          branchName: branch['name'].toString(),
        ),
      ),
    );
  }

  Future<void> _openBankReconciliation() async {
    final api = ApiClient.instance;
    final assigned = api.activeBranchId;
    int? branch = assigned;
    if (branch == null &&
        api.hasAnyRole(const ['finance_manager', 'super_admin'])) {
      // Do not use the dashboard's default branch for bank work.
      branch = await showDialog<int>(
        context: context,
        builder: (ctx) => SimpleDialog(
          title: Text(
            tr(
              ctx,
              'اختر فرعاً للمطابقة البنكية',
              'Choose a branch for bank reconciliation',
            ),
          ),
          children: [
            for (final choice in _branches)
              SimpleDialogOption(
                onPressed: () =>
                    Navigator.pop(ctx, int.tryParse(choice['id'].toString())),
                child: Text(choice['name'].toString()),
              ),
          ],
        ),
      );
    } else if (branch == null) {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(
            tr(
              context,
              'حسابك غير مرتبط بفرع للمطابقة البنكية.',
              'Your account does not have a branch for bank reconciliation.',
            ),
          ),
        ),
      );
    }
    if (!mounted || branch == null) return;
    final chosenBranch = branch;
    Navigator.of(context).push(
      MaterialPageRoute(
        builder: (_) => BankReconciliationScreen(branchId: chosenBranch),
      ),
    );
  }

  static int? _id(Object? value) =>
      value == null ? null : int.tryParse('$value');

  Map<int, String> get _activeBranchChoices => {
        for (final branch in _branches)
          if (_id(branch['id']) != null &&
              branch['is_active'] != false &&
              branch['is_active'] != 0)
            _id(branch['id'])!: branch['name'].toString(),
      };

  Future<void> _openScoped(Widget Function(int branchId) build) async {
    final api = ApiClient.instance;
    final assigned = api.activeBranchId;
    final global = api.isSuperAdmin ||
        (api.hasRole('finance_manager') && assigned == null);
    final choices = _activeBranchChoices;
    int? branch = global ? _selectedBranchId : assigned;
    if (global && !choices.containsKey(branch)) {
      branch = choices.isEmpty
          ? null
          : await showDialog<int>(
              context: context,
              builder: (dialog) => SimpleDialog(
                title: Text(
                  tr(
                    dialog,
                    'اختار فرع للمهمة',
                    'Choose a branch for this task',
                  ),
                ),
                children: [
                  for (final choice in choices.entries)
                    SimpleDialogOption(
                      onPressed: () => Navigator.pop(dialog, choice.key),
                      child: Text(choice.value),
                    ),
                ],
              ),
            );
      if (!mounted || (branch == null && choices.isNotEmpty)) return;
    }
    if (branch == null) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(
              tr(
                context,
                'ما في فرع متاح للمهمة دي.',
                'No branch is available for this task.',
              ),
            ),
          ),
        );
      }
      return;
    }
    final id = branch;
    if (mounted) {
      await Navigator.of(
        context,
      ).push(MaterialPageRoute(builder: (_) => build(id)));
    }
  }

  String _roleLabel(String code) => switch (code) {
        'super_admin' => 'مدير النظام',
        'branch_director' => 'مدير الفرع',
        'vice_principal' => 'الوكيل',
        'finance_manager' => 'المدير المالي',
        'accountant' => 'المحاسب',
        'hr_officer' => 'الموارد البشرية',
        'admissions' => 'القبول والتسجيل',
        'academic_supervisor' => 'المشرف الأكاديمي',
        'teacher' => 'المعلم',
        'exam_office' => 'مكتب الامتحانات',
        'storekeeper' => 'أمين المستودع',
        _ => code,
      };

  String get _effectiveBranchName {
    if (_selectedBranchId == null) {
      final api = ApiClient.instance;
      return api.isSuperAdmin || api.hasRole('finance_manager')
          ? tr(context, 'جميع الأفرع', 'All branches')
          : tr(context, 'ما في فرع محدد', 'No branch assigned');
    }
    final found = _branches
        .where((b) => int.tryParse(b['id'].toString()) == _selectedBranchId)
        .toList();
    if (found.isNotEmpty) return found.first['name'].toString();
    return ApiClient.instance.currentUser?['branch_name']?.toString() ??
        tr(context, 'الفرع النشط', 'Current branch');
  }

  List<_DashboardSection> _sections(ApiClient api) => [
        _DashboardSection(
          title: tr(context, 'الشؤون الأكاديمية', 'Academics'),
          subtitle: tr(
            context,
            'الطلاب والحضور والجداول',
            'Students, attendance and schedules',
          ),
          icon: Icons.school_outlined,
          background: ReviewPalette.of(context).academicBg,
          foreground: ReviewPalette.of(context).academicFg,
          services: [
            if (api.hasPermission('branches.manage'))
              _DashboardService(
                icon: Icons.apartment_outlined,
                group: _AcademicGroup.tools,
                title: tr(context, 'إدارة الأفرع', 'Branches'),
                onPressed: () async {
                  await Navigator.of(context).push(
                    MaterialPageRoute(
                      builder: (_) => const BranchesScreen(),
                    ),
                  );
                  if (mounted) _loadInitial();
                },
              ),
            if (api.hasPermission('setup.manage') ||
                (api.hasRole('academic_supervisor') &&
                    api.hasPermission('courses.manage')))
              _DashboardService(
                icon: Icons.account_tree_outlined,
                group: _AcademicGroup.setup,
                title: tr(context, 'الإعداد الأكاديمي', 'Academic setup'),
                subtitle: tr(context, 'المراحل والفصول والإسناد',
                    'Stages, sections and assignments'),
                onPressed: () =>
                    _openScoped((id) => AcademicSetupScreen(branchId: id)),
              ),
            if (api.hasPermission('setup.manage') ||
                api.hasPermission('courses.manage') ||
                api.hasPermission('timetable.manage') ||
                api.hasPermission('fees.manage') ||
                api.hasPermission('students.admit'))
              _DashboardService(
                icon: Icons.class_outlined,
                group: _AcademicGroup.legacy,
                title: tr(
                  context,
                  'الصفوف والمواد الدراسية',
                  'Grades and subjects',
                ),
                onPressed: () =>
                    _openScoped((id) => GradesSubjectsScreen(branchId: id)),
              ),
            if (api.hasPermission('students.admit'))
              _DashboardService(
                icon: Icons.person_add_outlined,
                group: _AcademicGroup.admissions,
                title: tr(context, 'بوابة القبول والتسجيل', 'Admissions'),
                onPressed: () async {
                  await _openScoped(
                    (id) => AdmissionsScreen(branchId: id, branches: _branches),
                  );
                  _loadStudents();
                },
              ),
            if (api.hasRole('academic_supervisor') &&
                api.hasPermission('attendance.manage'))
              _DashboardService(
                icon: Icons.fact_check_outlined,
                group: _AcademicGroup.daily,
                title: tr(
                  context,
                  'فصول التحضير المكلّف بيها',
                  'Assigned attendance registers',
                ),
                onPressed: () => Navigator.of(context).push(
                  MaterialPageRoute(
                    builder: (_) => const AttendanceDutiesScreen(),
                  ),
                ),
              ),
            if (api.hasPermission('timetable.manage') ||
                (api.hasPermission('attendance.manage') &&
                    api.hasAnyRole(const [
                      'super_admin',
                      'branch_director',
                      'vice_principal',
                    ])))
              _DashboardService(
                icon: Icons.calendar_month_outlined,
                group: _AcademicGroup.daily,
                title: tr(
                  context,
                  'الجدول والحضور',
                  'Class timetable and attendance',
                ),
                onPressed: () => _openScoped(
                  (id) => AdminAcademicScheduleScreen(initialBranch: id),
                ),
              ),
            if (api.hasPermission('timetable.manage') &&
                api.hasAnyRole(const [
                  'super_admin',
                  'branch_director',
                  'vice_principal',
                  'academic_supervisor',
                ]))
              _DashboardService(
                icon: Icons.swap_horiz,
                group: _AcademicGroup.daily,
                title: tr(
                  context,
                  'سجل تغطية وتبديل الحصص',
                  'Cover and swap register',
                ),
                onPressed: () => _openScoped(
                  (id) => TeacherCoverScreen(staff: true, initialBranch: id),
                ),
              ),
            if (api.hasPermission('attendance.manage'))
              _DashboardService(
                icon: Icons.fact_check_outlined,
                group: _AcademicGroup.legacy,
                title: tr(
                  context,
                  'الحضور اليومي (السابق)',
                  'Daily attendance (legacy)',
                ),
                onPressed: () =>
                    _openScoped((id) => AttendanceScreen(branchId: id)),
              ),
            if (api.hasPermission('timetable.manage'))
              _DashboardService(
                icon: Icons.schedule_outlined,
                group: _AcademicGroup.legacy,
                title: tr(
                  context,
                  'جداول الصفوف القديمة',
                  'Legacy timetables',
                ),
                onPressed: () =>
                    _openScoped((id) => TimetableScreen(branchId: id)),
              ),
            if (api.hasAnyRole(const ['super_admin', 'vice_principal']))
              _DashboardService(
                icon: Icons.supervisor_account_outlined,
                group: _AcademicGroup.exams,
                title: tr(context, 'فصول المشرفين', 'Supervisor sections'),
                subtitle: tr(context, 'حدد الفصول المسندة لكل مشرف',
                    'Choose the sections each supervisor follows'),
                onPressed: () => _openScoped(
                  (id) => SupervisorSectionsScreen(initialBranch: id),
                ),
              ),
            if ((api.hasPermission('exams.manage') &&
                    api.hasAnyRole(const ['super_admin', 'branch_director', 'academic_supervisor', 'exam_office'])) ||
                (api.hasPermission('exams.results_publish') &&
                    api.hasRole('exam_office')))
              _DashboardService(
                icon: Icons.fact_check_outlined,
                group: _AcademicGroup.exams,
                title: tr(
                  context,
                  'دورات الامتحانات والنتائج',
                  'Exam rounds and results',
                ),
                onPressed: () => _openScoped(
                  (id) => ExamRoundsScreen(initialBranch: id),
                ),
              ),
            if (api.hasPermission('exams.manage') ||
                api.hasPermission('exams.print'))
              _DashboardService(
                icon: Icons.assignment_turned_in_outlined,
                group: _AcademicGroup.exams,
                title: tr(
                  context,
                  'الامتحانات والشهادات',
                  'Exams and certificates',
                ),
                onPressed: () => _openScoped((id) => ExamsScreen(branchId: id)),
              ),
            if (api.hasAddonFeature('courses') &&
                api.hasPermission('courses.manage') &&
                api.hasAnyRole(const ['super_admin', 'academic_supervisor']))
              _DashboardService(
                icon: Icons.history_edu_outlined,
                group: _AcademicGroup.learning,
                title: tr(
                  context,
                  'سجل نشر الدروس والواجبات',
                  'Classroom publication log',
                ),
                onPressed: () =>
                    _openScoped((id) => ClassroomLogScreen(branch: id)),
              ),
            if (api.hasAddonFeature('courses') &&
                api.hasPermission('courses.manage'))
              _DashboardService(
                icon: Icons.menu_book_outlined,
                group: _AcademicGroup.legacy,
                title: tr(
                  context,
                  'المواد والمقررات والواجبات',
                  'Courses and assignments',
                ),
                onPressed: () =>
                    _openScoped((id) => CoursesScreen(branchId: id)),
              ),
            if (api.hasAddonFeature('behavior') &&
                api.hasPermission('behavior.manage'))
              _DashboardService(
                icon: Icons.star_outline,
                group: _AcademicGroup.daily,
                title: tr(
                  context,
                  'السلوك والواتساب',
                  'Behavior and WhatsApp',
                ),
                onPressed: () =>
                    _openScoped((id) => BehaviorScreen(branchId: id)),
              ),
            if (api.hasAddonFeature('question_bank') &&
                api.hasPermission('questions.manage'))
              _DashboardService(
                icon: Icons.quiz_outlined,
                group: _AcademicGroup.tools,
                title: tr(context, 'بنك الأسئلة', 'Question bank'),
                onPressed: () =>
                    _openScoped((id) => QuestionBankScreen(branchId: id)),
              ),
            if (api.hasAddonFeature('ai_assistant') &&
                api.hasPermission('ai.use'))
              _DashboardService(
                icon: Icons.auto_awesome_outlined,
                group: _AcademicGroup.tools,
                title: tr(
                  context,
                  'المساعد التعليمي (AI)',
                  'Teaching assistant (AI)',
                ),
                onPressed: () =>
                    _openScoped((id) => AiAssistantScreen(branchId: id)),
              ),
          ],
          showStudents: api.hasPermission('students.view'),
          academic: true,
        ),
        _DashboardSection(
          title: tr(
            context,
            'المالية والأقساط',
            'Finance and installments',
          ),
          subtitle: tr(
            context,
            'الفواتير والمطابقة البنكية',
            'Invoices and bank reconciliation',
          ),
          icon: Icons.account_balance_outlined,
          background: ReviewPalette.of(context).financeBg,
          foreground: ReviewPalette.of(context).dark
              ? ReviewPalette.of(context).financeFg
              : const Color(0xFF674A19),
          services: [
            if (api.hasPermission('invoices.view'))
              _DashboardService(
                icon: Icons.receipt_long_outlined,
                title: tr(
                  context,
                  'الفواتير والأقساط',
                  'Invoices and installments',
                ),
                subtitle: tr(
                  context,
                  'عرض الفواتير وحالة الأقساط',
                  'View invoices and payment status',
                ),
                onPressed: () => Navigator.of(context).push(
                  MaterialPageRoute(
                    builder: (_) => InvoicesScreen(branchId: _selectedBranchId),
                  ),
                ),
              ),
            if (api.hasPermission('payments.reconcile'))
              _DashboardService(
                icon: Icons.account_balance_wallet_outlined,
                title: tr(
                  context,
                  'المطابقة البنكية',
                  'Bank reconciliation',
                ),
                subtitle: tr(
                  context,
                  'مراجعة إشعارات بنكك ومطابقتها',
                  'Review and match Bankak notices',
                ),
                onPressed: _openBankReconciliation,
              ),
            if (api.hasPermission('reports.view'))
              _DashboardService(
                icon: Icons.analytics_outlined,
                title: tr(context, 'التقارير لأصحاب الشأن', 'Reports'),
                subtitle: tr(
                  context,
                  'التحصيل والمبالغ المتبقية، والتقارير الأخرى',
                  'Collections, balances and other reports',
                ),
                onPressed: () => Navigator.of(context).push(
                  MaterialPageRoute(
                    builder: (_) => ReportsScreen(branchId: _selectedBranchId),
                  ),
                ),
              ),
            if (api.hasPermission('fees.manage'))
              _DashboardService(
                icon: Icons.payments_outlined,
                title: tr(
                  context,
                  'هياكل الرسوم والخصومات',
                  'Fee structures and discounts',
                ),
                onPressed: () =>
                    _openScoped((id) => FeeStructuresScreen(branchId: id)),
              ),
            if (api.hasPermission('fees.manage') ||
                api.hasPermission('setup.manage'))
              _DashboardService(
                icon: Icons.tune_outlined,
                title: tr(
                  context,
                  'الإعدادات المالية والرواتب',
                  'Finance and payroll settings',
                ),
                onPressed: () => Navigator.of(context).push(
                  MaterialPageRoute(
                    builder: (_) => FinancialSettingsScreen(
                      branchId: _selectedBranchId,
                    ),
                  ),
                ),
              ),
            if (api.hasPermission('fiscal.close') &&
                api.hasAnyRole(const ['finance_manager', 'super_admin']))
              _DashboardService(
                icon: Icons.lock_clock_outlined,
                title: tr(
                  context,
                  'قفل فترة الترحيل',
                  'Posting period lock',
                ),
                onPressed: _openFiscalLockScreen,
              ),
            if (api.hasPermission('reports.view') ||
                api.hasPermission('setup.manage'))
              _DashboardService(
                icon: Icons.history_edu_outlined,
                title: tr(context, 'سجل المراجعة والتدقيق', 'Audit log'),
                onPressed: () => Navigator.of(context).push(
                  MaterialPageRoute(
                    builder: (_) =>
                        AuditLogsScreen(branchId: _selectedBranchId),
                  ),
                ),
              ),
          ],
        ),
        _DashboardSection(
          title: tr(context, 'الموارد البشرية', 'Human resources'),
          subtitle: tr(context, 'الموظفون والرواتب', 'Staff and payroll'),
          icon: Icons.badge_outlined,
          background: ReviewPalette.of(context).dark
              ? ReviewPalette.of(context).financeBg
              : const Color(0xFFF5EBDD),
          foreground: ReviewPalette.of(context).dark
              ? ReviewPalette.of(context).financeFg
              : const Color(0xFF674520),
          services: [
            if (api.hasAddonFeature('hr_payroll') &&
                api.hasPermission('hr.attendance'))
              _DashboardService(
                icon: Icons.qr_code_scanner_outlined,
                title: tr(
                  context,
                  'حضور الموظفين بالباركود',
                  'Staff barcode attendance',
                ),
                onPressed: () => _openScoped(
                  (id) => StaffAttendanceScreen(branchId: id),
                ),
              ),
            if (api.hasAddonFeature('hr_payroll') &&
                api.hasPermission('hr.manage'))
              _DashboardService(
                icon: Icons.badge_outlined,
                title: tr(
                  context,
                  'الموظفون والعقود',
                  'Employees and contracts',
                ),
                onPressed: () =>
                    _openScoped((id) => EmployeesScreen(branchId: id)),
              ),
            if (api.hasAddonFeature('hr_payroll') &&
                api.hasPermission('payroll.manage'))
              _DashboardService(
                icon: Icons.calculate_outlined,
                title: tr(context, 'مسيرات الرواتب', 'Payroll runs'),
                onPressed: () =>
                    _openScoped((id) => PayrollScreen(branchId: id)),
              ),
          ],
        ),
        _DashboardSection(
          title: tr(context, 'المخازن والخدمات', 'Inventory and services'),
          subtitle: tr(
            context,
            'المخازن والعهد والترحيل',
            'Inventory, custody and transport',
          ),
          icon: Icons.inventory_2_outlined,
          background: ReviewPalette.of(context).inventoryBg,
          foreground: ReviewPalette.of(context).inventoryFg,
          services: [
            if (api.hasAddonFeature('inventory') &&
                api.hasPermission('inventory.manage'))
              _DashboardService(
                icon: Icons.inventory_2_outlined,
                title: tr(
                  context,
                  'المخازن والعهد',
                  'Inventory and custody',
                ),
                onPressed: () =>
                    _openScoped((id) => InventoryScreen(branchId: id)),
              ),
            if (api.hasAddonFeature('transport') &&
                api.hasPermission('transport.manage'))
              _DashboardService(
                icon: Icons.directions_bus_outlined,
                title: tr(context, 'خطوط الترحيل', 'Transport routes'),
                onPressed: () =>
                    _openScoped((id) => TransportScreen(branchId: id)),
              ),
          ],
        ),
      ]
          .where(
            (section) => section.services.isNotEmpty || section.showStudents,
          )
          .toList();

  Widget _studentList(BuildContext context) {
    return ValueListenableBuilder(
      valueListenable: _liveStudents,
      builder: (context, students, _) => Card(
        margin: EdgeInsets.zero,
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(
                tr(
                  context,
                  'الطلاب المسجلون (${students.length})',
                  'Registered students (${students.length})',
                ),
                style: Theme.of(context).textTheme.titleMedium,
              ),
              const SizedBox(height: 12),
              if (students.isEmpty)
                Text(
                  tr(
                    context,
                    'لا يوجد طلاب مسجلون في هذا النطاق بعد.',
                    'No students in this scope.',
                  ),
                ),
              for (final student in students.take(10)) ...[
                _studentDetails(context, student),
                Divider(color: ReviewPalette.of(context).borderPrimary),
              ],
            ],
          ),
        ),
      ),
    );
  }

  Widget _studentDetails(BuildContext context, Map<String, dynamic> student) {
    final api = ApiClient.instance;
    final palette = ReviewPalette.of(context);
    final canManagePortal = api.hasPermission('students.admit');
    final source = _id(student['branch_id']);
    final canTransfer =
        api.hasPermission('students.transfer') && source != null;
    return Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        CircleAvatar(
          backgroundColor: palette.academicBg,
          child: Icon(Icons.person_outline, color: palette.academicFg),
        ),
        const SizedBox(width: 10),
        Expanded(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(
                '${student['full_name']} (${student['academic_code']})',
                style: Theme.of(context).textTheme.titleMedium,
              ),
              Text(
                tr(
                  context,
                  '${student['branch_name'] ?? ''} • ${student['grade_level']} • خصم الإخوة: ${student['sibling_discount_percent']}%',
                  '${student['branch_name'] ?? ''} • ${student['grade_level']} • Sibling discount: ${student['sibling_discount_percent']}%',
                ),
              ),
              Text(
                tr(
                  context,
                  'بوابة الطالب: ${student['student_portal_email'] ?? 'غير مفعّل'}',
                  'Student portal: ${student['student_portal_email'] ?? 'Not active'}',
                ),
              ),
              Text(
                tr(
                  context,
                  'ولي الأمر: ${student['guardian_portal_email'] ?? 'غير مفعّل'}',
                  'Guardian portal: ${student['guardian_portal_email'] ?? 'Not active'}',
                ),
              ),
              if (canManagePortal || canTransfer)
                Wrap(
                  spacing: 4,
                  children: [
                    if (canManagePortal)
                      IconButton(
                        tooltip: tr(
                          context,
                          'حسابات بوابة الأسرة والطالب',
                          'Family and student portal accounts',
                        ),
                        icon: Icon(
                          Icons.vpn_key_outlined,
                          color: palette.academicFg,
                        ),
                        onPressed: () => _showStudentPortalDialog(student),
                      ),
                    if (canTransfer)
                      IconButton(
                        tooltip: tr(
                          context,
                          'نقل الطالب لفرع آخر',
                          'Transfer student to another branch',
                        ),
                        icon: Icon(
                          Icons.swap_horiz_rounded,
                          color: palette.skyPrimary,
                        ),
                        onPressed: _openingTransfer
                            ? null
                            : () => _transferStudent(student),
                      ),
                  ],
                ),
            ],
          ),
        ),
      ],
    );
  }

  Future<void> _transferStudent(Map<String, dynamic> student) async {
    final id = _id(student['id']);
    final source = _id(student['branch_id']);
    if (id == null || source == null) return;
    if (_openingTransfer) return;
    setState(() => _openingTransfer = true);
    final api = ApiClient.instance;
    void note(String message) => ScaffoldMessenger.of(
          context,
        ).showSnackBar(SnackBar(content: Text(message)));
    try {
      final plan = await api.fetchStudentTransferDestinations(id);
      if (!mounted) return;
      final sourceRow = plan['source'] as Map?;
      if (_id(plan['student_id']) != id || _id(sourceRow?['id']) != source) {
        note('فرع الطالب اتغيّر. حدّث قائمة الطلاب وراجع الملف من جديد.');
        await _loadStudents();
        return;
      }
      if (plan['requires_enrollment'] == true) {
        note(
          'الطالب عنده قيد سنوي. استخدم القيد والفصول في لوحة الويب عشان يفضل تاريخه محفوظ.',
        );
        return;
      }
      final options = plan['destinations'] as List? ?? const [];
      final destinations = <int, String>{
        for (final row in options.whereType<Map>())
          if (_id(row['id']) != null &&
              _id(row['id']) != source &&
              row['name'] is String)
            _id(row['id'])!: row['name'] as String,
      };
      final sourceName = sourceRow?['name'];
      if (sourceName is! String || destinations.isEmpty) {
        note('ما في فرع آخر متاح للنقل.');
        return;
      }
      final chosen = await showDialog<int>(
        context: context,
        barrierDismissible: false,
        builder: (_) => StudentTransferDialog(
          student: '${plan['full_name']} (${plan['academic_code']})',
          source: sourceName,
          destinations: destinations,
          transfer: (target) =>
              api.transferStudent(id, target, expectedSourceBranchId: source),
        ),
      );
      if (!mounted || chosen == null) return;
      note('تم نقل الطالب إلى ${destinations[chosen]} بنجاح.');
      await _loadStudents();
    } catch (error) {
      if (mounted) note(error.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _openingTransfer = false);
    }
  }

  void _openSection(_DashboardSection section) =>
      _openTasks(section, section.title);

  void _openTasks(
    _DashboardSection section,
    String title, {
    _AcademicGroup? group,
  }) {
    Navigator.of(context).push(
      MaterialPageRoute<void>(
        builder: (_) => ReviewTheme(
          preferences: staffUiPreferences,
          lightTheme: AppTheme.light,
          child: Builder(
            builder: (context) =>
                _buildDepartment(context, section, title, group),
          ),
        ),
      ),
    );
  }

  Widget _buildDepartment(
    BuildContext context,
    _DashboardSection section,
    String title,
    _AcademicGroup? group,
  ) {
    final services = [
      ...section.services,
      if (section.showStudents)
        _DashboardService(
          group: _AcademicGroup.admissions,
          icon: Icons.people_outline,
          title: tr(context, 'سجل الطلاب', 'Student register'),
          subtitle: tr(
            context,
            'الملفات وحسابات البوابة والنقل',
            'Records, portal accounts and transfer',
          ),
          onPressed: () => _openTasks(
            section,
            tr(context, 'سجل الطلاب', 'Student register'),
            group: _AcademicGroup.students,
          ),
        ),
    ];
    Widget serviceCard(_DashboardService service) => TaskCard(
          icon: service.icon,
          title: service.title,
          subtitle: service.subtitle,
          onTap: service.onPressed,
          accent: section.foreground,
          tint: section.background,
        );
    final entries = <Widget>[];
    if (section.academic && group == null) {
      for (final category in _AcademicGroup.categories) {
        final visible = services.where((s) => s.group == category).toList();
        if (visible.isEmpty) continue;
        if (category == _AcademicGroup.setup) {
          entries.add(serviceCard(visible.single));
        } else {
          final entry = category.label(context);
          entries.add(
            TaskCard(
              icon: category.icon,
              title: entry,
              subtitle: category.description(context),
              accent: section.foreground,
              tint: section.background,
              onTap: visible.length == 1 && category != _AcademicGroup.legacy
                  ? visible.single.onPressed
                  : () => _openTasks(section, entry, group: category),
            ),
          );
        }
      }
    } else if (group != _AcademicGroup.students) {
      entries.addAll(
        services
            .where((s) => group == null || s.group == group)
            .map(serviceCard),
      );
    }
    return Scaffold(
      appBar: AppBar(title: Text(title)),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          _DashboardBranch(name: _effectiveBranchName),
          const SizedBox(height: 16),
          if (group == _AcademicGroup.students)
            _studentList(context)
          else ...[
            Text(
              tr(context, 'خدمات القسم', 'Services'),
              style: _heading(context),
            ),
            const SizedBox(height: 10),
            TaskCardGrid(children: entries),
          ],
        ],
      ),
    );
  }

  TextStyle? _heading(BuildContext context) =>
      Theme.of(context).textTheme.titleLarge?.copyWith(
            color: Theme.of(context).brightness == Brightness.dark
                ? Theme.of(context).colorScheme.onSurface
                : ReviewPalette.of(context).forestPrimary,
            fontWeight: FontWeight.w800,
          );

  Future<void> _accountAction(String action) async {
    final api = ApiClient.instance;
    switch (action) {
      case 'password':
        final changed = await showChangePasswordDialog(context);
        if (changed && mounted) {
          ScaffoldMessenger.of(context).showSnackBar(
            const SnackBar(content: Text('تم تحديث كلمة المرور بنجاح.')),
          );
        }
      case 'preferences':
        await showUiPreferences(context, staffUiPreferences, AppTheme.light);
      case 'logout':
        api.logout();
        Navigator.of(context).pushReplacement(
          MaterialPageRoute(builder: (_) => const LoginScreen()),
        );
      case 'account':
        final license = api.institution?['license'];
        final roleTitle = switch (api.activeRole ??
            api.currentUser?['role']?.toString()) {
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
        await showDialog<void>(
          context: context,
          builder: (context) => AlertDialog(
            title: Text(tr(context, 'حساب الموظف', 'Staff account')),
            content: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  [
                    if (api.currentUser?['name'] case final String name) name,
                    roleTitle,
                    if (license is Map)
                      'الباقة: ${license['plan_label_ar'] ?? 'مخصصة'}',
                  ].join('\n'),
                ),
                if (api.roles.length > 1) ...[
                  const SizedBox(height: 14),
                  Text(
                    tr(context, 'بدّل الواجهة الشغّالة', 'Switch active role'),
                    style: Theme.of(context).textTheme.labelLarge,
                  ),
                  const SizedBox(height: 6),
                  Wrap(
                    spacing: 8,
                    runSpacing: 4,
                    children: [
                      for (final code in api.roles)
                        ChoiceChip(
                          label: Text(_roleLabel(code)),
                          selected: api.activeRole == code,
                          onSelected: (_) async {
                            Navigator.pop(context);
                            await api.switchRole(code);
                            if (mounted) _loadInitial();
                          },
                        ),
                    ],
                  ),
                ],
              ],
            ),
            actions: [
              TextButton(
                onPressed: () => Navigator.pop(context),
                child: const Text('إغلاق'),
              ),
            ],
          ),
        );
    }
  }

  @override
  Widget build(BuildContext context) => ReviewTheme(
        preferences: staffUiPreferences,
        lightTheme: AppTheme.light,
        child: Builder(builder: _buildDashboard),
      );

  Widget _buildDashboard(BuildContext context) {
    final api = ApiClient.instance;
    final institutionName = api.institution?['name']?.toString().trim();
    final isGlobalScope = api.isSuperAdmin ||
        (api.hasRole('finance_manager') &&
            api.activeBranchId == null);
    final sections = _sections(api);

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
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    tr(context, 'رئيسية الموظفين', 'Staff home'),
                    overflow: TextOverflow.ellipsis,
                  ),
                  if (institutionName != null && institutionName.isNotEmpty)
                    Text(
                      institutionName,
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: const TextStyle(fontSize: 12),
                    ),
                ],
              ),
            ),
          ],
        ),
        actions: [
          PopupMenuButton<String>(
            tooltip: tr(context, 'قائمة الحساب', 'Account menu'),
            icon: const Icon(Icons.menu_rounded),
            onSelected: _accountAction,
            itemBuilder: (_) => [
              PopupMenuItem(
                value: 'account',
                child: Text(tr(context, 'حساب الموظف', 'Staff account')),
              ),
              PopupMenuItem(
                value: 'password',
                child: Text(
                  tr(context, 'تغيير كلمة المرور', 'Change password'),
                ),
              ),
              PopupMenuItem(
                value: 'preferences',
                child: Text(
                  tr(context, 'اللغة والمظهر', 'Language and appearance'),
                ),
              ),
              PopupMenuItem(
                value: 'logout',
                child: Text(tr(context, 'تسجيل الخروج', 'Sign out')),
              ),
            ],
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
                          _error!,
                          textAlign: TextAlign.center,
                          style: TextStyle(
                            color: Theme.of(context).colorScheme.error,
                          ),
                        ),
                        const SizedBox(height: 12),
                        FilledButton.icon(
                          onPressed: _loadInitial,
                          icon: const Icon(Icons.refresh),
                          label: Text(tr(context, 'إعادة المحاولة', 'Retry')),
                        ),
                      ],
                    ),
                  ),
                )
              : RefreshIndicator(
                  onRefresh: _loadInitial,
                  child: ListView(
                    padding: const EdgeInsets.all(16),
                    physics: const AlwaysScrollableScrollPhysics(),
                    children: [
                      _DashboardBranch(
                        name: _effectiveBranchName,
                        selector:
                            isGlobalScope && _activeBranchChoices.isNotEmpty
                                ? DropdownButton<int>(
                                    value: _activeBranchChoices
                                            .containsKey(_selectedBranchId)
                                        ? _selectedBranchId
                                        : null,
                                    hint: Text(_effectiveBranchName),
                                    isExpanded: true,
                                    underline: const SizedBox.shrink(),
                                    icon: const Icon(Icons.expand_more_rounded),
                                    items: [
                                      DropdownMenuItem<int>(
                                        child: Text(
                                          tr(
                                            context,
                                            'جميع الأفرع (الإدارة العليا)',
                                            'All branches (administration)',
                                          ),
                                        ),
                                      ),
                                      ..._activeBranchChoices.entries.map(
                                        (branch) => DropdownMenuItem<int>(
                                          value: branch.key,
                                          child: Text(
                                            branch.value,
                                            maxLines: 2,
                                            overflow: TextOverflow.ellipsis,
                                          ),
                                        ),
                                      ),
                                    ],
                                    onChanged: (id) {
                                      if (id == _selectedBranchId) return;
                                      setState(() => _selectedBranchId = id);
                                      _liveStudents.value = [];
                                      _loadStudents();
                                    },
                                  )
                                : null,
                      ),
                      if (_branches.isEmpty &&
                          api.hasPermission('branches.manage'))
                        Padding(
                          padding: const EdgeInsets.only(top: 12),
                          child: Text(
                            tr(
                              context,
                              'الخطوة التالية: إضافة الفرع الأول للمدرسة من قسم الشؤون الأكاديمية.',
                              'Add the first branch from Academics.',
                            ),
                          ),
                        ),
                      const SizedBox(height: 20),
                      Text(
                        tr(context, 'الأقسام', 'Departments'),
                        style: _heading(context),
                      ),
                      const SizedBox(height: 12),
                      if (sections.isEmpty)
                        Text(
                          tr(
                            context,
                            'لا توجد أقسام متاحة لهذا الحساب.',
                            'No departments are available for this account.',
                          ),
                        ),
                      TaskCardGrid(
                        children: [
                          for (final section in sections)
                            TaskCard(
                              icon: section.icon,
                              title: section.title,
                              subtitle: section.subtitle,
                              accent: section.foreground,
                              tint: section.background,
                              onTap: () => _openSection(section),
                            ),
                        ],
                      ),
                    ],
                  ),
                ),
    );
  }
}

class _DashboardBranch extends StatelessWidget {
  const _DashboardBranch({required this.name, this.selector});
  final String name;
  final Widget? selector;

  @override
  Widget build(BuildContext context) => Card(
        margin: EdgeInsets.zero,
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 8),
          child: Row(
            children: [
              _DashboardIcon(
                icon: Icons.apartment_outlined,
                foreground: ReviewPalette.of(context).forestPrimary,
                background: ReviewPalette.of(context).forestTint,
              ),
              const SizedBox(width: 10),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(tr(context, 'نطاق العمل', 'Working scope')),
                    if (selector != null)
                      selector!
                    else
                      Text(name,
                          style: Theme.of(context).textTheme.titleMedium),
                  ],
                ),
              ),
            ],
          ),
        ),
      );
}

class _DashboardIcon extends StatelessWidget {
  const _DashboardIcon({
    required this.icon,
    required this.foreground,
    required this.background,
  });
  final IconData icon;
  final Color foreground;
  final Color background;

  @override
  Widget build(BuildContext context) => Container(
        padding: const EdgeInsets.all(9),
        decoration: BoxDecoration(
          color: background,
          borderRadius: BorderRadius.circular(12),
        ),
        child: Icon(icon, color: foreground, size: 21),
      );
}

class _DashboardSection {
  const _DashboardSection({
    required this.title,
    required this.subtitle,
    required this.icon,
    required this.background,
    required this.foreground,
    required this.services,
    this.showStudents = false,
    this.academic = false,
  });
  final String title;
  final String subtitle;
  final IconData icon;
  final Color background;
  final Color foreground;
  final List<_DashboardService> services;
  final bool showStudents, academic;
}

class _DashboardService {
  const _DashboardService({
    required this.icon,
    required this.title,
    this.subtitle,
    this.group,
    required this.onPressed,
  });
  final IconData icon;
  final String title;
  final String? subtitle;
  final VoidCallback onPressed;
  final _AcademicGroup? group;
}

enum _AcademicGroup {
  setup,
  daily,
  admissions,
  learning,
  exams,
  tools,
  legacy,
  students;

  static const categories = [
    daily,
    setup,
    admissions,
    learning,
    exams,
    tools,
    legacy,
  ];

  IconData get icon => switch (this) {
        setup => Icons.account_tree_outlined,
        daily => Icons.calendar_month_outlined,
        admissions => Icons.person_add_outlined,
        learning => Icons.menu_book_outlined,
        exams => Icons.fact_check_outlined,
        tools => Icons.tune_outlined,
        legacy => Icons.history_outlined,
        students => Icons.people_outline,
      };

  String label(BuildContext context) => switch (this) {
        setup => tr(context, 'الإعداد الأكاديمي', 'Academic setup'),
        daily => tr(context, 'الجدول والحضور', 'Timetable and attendance'),
        admissions => tr(context, 'القبول والقيد', 'Admissions and enrollment'),
        learning => tr(context, 'الدروس والواجبات', 'Lessons and homework'),
        exams => tr(context, 'الامتحانات والنتائج', 'Exams and results'),
        tools => tr(context, 'المراجع والأدوات', 'Reference and tools'),
        legacy => tr(context, 'السجلات السابقة', 'Legacy records'),
        students => tr(context, 'سجل الطلاب', 'Student register'),
      };

  String description(BuildContext context) => switch (this) {
        setup => tr(
            context,
            'المراحل والفصول والإسناد',
            'Stages, sections and assignments',
          ),
        daily => tr(
            context,
            'جدول الحصص والتحضير والتغطية',
            'Timetables, attendance and cover',
          ),
        admissions => tr(
            context,
            'التسجيل وملفات الطلاب والنقل',
            'Admissions, student records and transfer',
          ),
        learning => tr(
            context,
            'سجل نشر المعلّمين للإشراف',
            'Teacher publication log',
          ),
        exams => tr(
            context,
            'الدورات والرصد والشهادات',
            'Rounds, results, and certificates',
          ),
        tools => tr(
            context,
            'الأفرع وبنك الأسئلة والأدوات',
            'Branches, question bank and tools',
          ),
        legacy => tr(
            context,
            'الشاشات القديمة منفصلة عن المسار الحالي',
            'Older tools, separate from current workflows',
          ),
        students => tr(
            context,
            'ملفات الطلاب والنقل',
            'Student records and transfer',
          ),
      };
}
