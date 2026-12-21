import 'classroom_portal_screen.dart';
import 'package:flutter/material.dart';
import 'package:madar_ui/madar_ui.dart';
import '../main.dart';
import '../services/portal_api_client.dart';
import '../theme/app_theme.dart';
import '../widgets/institution_logo.dart';
import '../widgets/published_results_panel.dart';
import 'portal_login_screen.dart';
import 'student_course_detail_screen.dart';

class StudentHomeScreen extends StatefulWidget {
  const StudentHomeScreen({super.key});

  @override
  State<StudentHomeScreen> createState() => _StudentHomeScreenState();
}

class _StudentHomeScreenState extends State<StudentHomeScreen> {
  int _tabIndex = 0;
  Map<String, dynamic>? _student;
  Map<String, dynamic>? _feeStatus;
  Map<String, dynamic> _aiQuota = {};
  List<Map<String, dynamic>> _timetable = [];
  List<Map<String, dynamic>> _attendances = [];
  List<Map<String, dynamic>> _exams = [];
  List<Map<String, dynamic>> _grades = [];
  bool _classroomLearning = false;
  List<Map<String, dynamic>> _publishedResults = [];
  List<Map<String, dynamic>> _behaviors = [];
  List<Map<String, dynamic>> _courses = [];
  bool _loading = true;
  String? _error;

  static const Map<String, String> _dayLabels = {
    'sun': 'الأحد',
    'mon': 'الإثنين',
    'tue': 'الثلاثاء',
    'wed': 'الأربعاء',
    'thu': 'الخميس',
  };

  static const _dayEnglish = {'sun': 'Sunday', 'mon': 'Monday', 'tue': 'Tuesday', 'wed': 'Wednesday', 'thu': 'Thursday'};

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
          _student = Map<String, dynamic>.from(data['student'] as Map? ?? {});
          _feeStatus = data['fee_status'] != null ? Map<String, dynamic>.from(data['fee_status'] as Map) : null;
          _aiQuota = Map<String, dynamic>.from(data['student_ai_quota'] as Map? ?? {});
          _timetable = List<Map<String, dynamic>>.from(data['timetable'] as List? ?? []);
          _attendances = List<Map<String, dynamic>>.from(data['attendances'] as List? ?? []);
          _exams = List<Map<String, dynamic>>.from(data['exams'] as List? ?? []);
          _grades = List<Map<String, dynamic>>.from(data['grades'] as List? ?? []);
          _classroomLearning = data['classroom_learning'] == true;
          _publishedResults = List<Map<String, dynamic>>.from(data['published_results'] as List? ?? []);
          _behaviors = List<Map<String, dynamic>>.from(data['behaviors'] as List? ?? []);
          _courses = List<Map<String, dynamic>>.from(data['courses'] as List? ?? []);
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

  Color _bgFor(String? token, ReviewPalette palette) => switch (token) {
        'finance' => palette.financeBg,
        'hr' => palette.hrBg,
        _ => palette.academicBg,
      };

  Color _fgFor(String? token, ReviewPalette palette) => switch (token) {
        'finance' => palette.financeFg,
        'hr' => palette.hrFg,
        _ => palette.academicFg,
      };

  @override
  Widget build(BuildContext context) => ReviewTheme(
    preferences: portalUiPreferences, lightTheme: AppTheme.light,
    child: Builder(builder: _buildStudent),
  );

  Widget _buildStudent(BuildContext context) {
    final palette = ReviewPalette.of(context);
    final name = _student?['full_name']?.toString() ?? PortalApiClient.instance.currentUser?['name']?.toString() ?? tr(context, 'الطالب', 'Student');
    final instName = PortalApiClient.instance.institution?['name']?.toString() ?? tr(context, 'بوابة الطالب', 'Student portal');
    final logoUrl = PortalApiClient.instance.institution?['logo_url']?.toString();

    return Scaffold(
      appBar: AppBar(
        backgroundColor: palette.bar,
        foregroundColor: palette.onBar,
        title: Row(
          children: [
            InstitutionLogo(logoUrl: logoUrl, size: 32, borderRadius: 8),
            const SizedBox(width: 10),
            Expanded(
              child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                Text(tr(context, 'بوابة الطالب', 'Student portal'), overflow: TextOverflow.ellipsis),
                Text(instName, maxLines: 1, overflow: TextOverflow.ellipsis, style: const TextStyle(fontSize: 12)),
              ]),
            ),
          ],
        ),
        actions: [
          IconButton(
            tooltip: tr(context, 'اللغة والمظهر', 'Language and appearance'),
            onPressed: () => showUiPreferences(context, portalUiPreferences, AppTheme.light),
            icon: const Icon(Icons.settings_outlined),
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
        destinations: [
          NavigationDestination(icon: const Icon(Icons.menu_book_outlined), label: tr(context, 'المواد', 'Courses')),
          NavigationDestination(icon: const Icon(Icons.schedule_outlined), label: tr(context, 'الحصص والحضور', 'Schedule')),
          NavigationDestination(icon: const Icon(Icons.workspace_premium_outlined), label: tr(context, 'الامتحانات والنتائج', 'Results')),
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
                        Text(_error == 'تعذر تحميل بيانات البوابة'
                            ? tr(context, 'تعذر تحميل بيانات البوابة', 'Could not load the portal.') : _error!, textAlign: TextAlign.center, style: TextStyle(color: palette.error)),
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
              : RefreshIndicator(
                  onRefresh: _load,
                  child: ListView(
                    padding: const EdgeInsets.all(20),
                    children: [
                      Card(
                        child: ListTile(
                          leading: CircleAvatar(
                            backgroundColor: palette.academicBg,
                            child: Icon(Icons.school_outlined, color: palette.academicFg),
                          ),
                          title: Text(name),
                          subtitle: Text('${_student?['branch_name'] ?? ''} • ${_student?['grade_level'] ?? ''}'),
                        ),
                      ),
                      if (_feeStatus != null) ...[
                        const SizedBox(height: 10),
                        Card(
                          child: ListTile(
                            leading: CircleAvatar(
                              backgroundColor: _feeStatus!['is_cleared'] == true
                                  ? palette.academicBg
                                  : (_feeStatus!['status'] == 'partial' ? palette.hrBg : palette.errorBg),
                              child: Icon(
                                _feeStatus!['is_cleared'] == true ? Icons.verified_outlined : Icons.info_outline,
                                color: _feeStatus!['is_cleared'] == true
                                    ? palette.academicFg
                                    : (_feeStatus!['status'] == 'partial' ? palette.hrFg : palette.errorFg),
                              ),
                            ),
                            title: Text(tr(context, 'حالة الرسوم', 'School fee status')),
                            subtitle: Text(tr(context, _feeStatus!['label_ar']?.toString() ?? '', switch (_feeStatus!['status']) {
                              'no_invoices' => 'No fees due right now.',
                              'paid' => 'Fees paid in full.',
                              'partial' => 'Partly paid. An installment is still due.',
                              'unpaid' => 'Fees unpaid.',
                              _ => _feeStatus!['label_ar']?.toString() ?? '',
                            })),
                          ),
                        ),
                      ],
                      const SizedBox(height: 16),

                      // TAB 0: Organized Courses & Lessons + Limited AI Quota
                      if (_tabIndex == 0) ...[
                        if (_classroomLearning) Card(child: ListTile(
                          leading: const Icon(Icons.class_outlined),
                          title: Text(tr(context, 'دروس وواجبات الفصل', 'Class lessons and homework')),
                          trailing: const Icon(Icons.chevron_right),
                          onTap: () => Navigator.of(context).push(MaterialPageRoute(builder: (_) => ClassroomPortalScreen())),
                        )),
                        if (_aiQuota['enabled'] == true) ...[
                          Card(
                            color: palette.financeBg,
                            child: ListTile(
                              leading: Icon(Icons.auto_awesome_outlined, color: palette.financeFg),
                              title: Text(tr(context, 'مساعد المذاكرة الذكي', 'Study assistant (lesson content only)')),
                              subtitle: Text(
                                tr(context, 'باقي لك اليوم ${_aiQuota['remaining_today'] ?? 0} من ${_aiQuota['daily_limit'] ?? 5} استخدامات. اختر مادة لفتح دروسها وبطاقاتها.', 'Daily allowance: ${_aiQuota['remaining_today'] ?? 0} of ${_aiQuota['daily_limit'] ?? 5} left. Open a course for lessons and cards.'),
                              ),
                            ),
                          ),
                          const SizedBox(height: 12),
                        ],
                        Text(tr(context, 'المواد (${_courses.length})', 'Courses (${_courses.length})'), style: Theme.of(context).textTheme.titleMedium),
                        const SizedBox(height: 10),
                        if (_courses.isEmpty)
                          Card(child: Padding(padding: const EdgeInsets.all(16), child: Text(tr(context, 'لم تُضف مواد لصفك بعد.', 'No courses are listed for your grade yet.'))))
                        else
                          ..._courses.map((c) {
                            final token = c['color_token']?.toString();
                            final lessons = List<Map<String, dynamic>>.from(c['lessons'] as List? ?? []);
                            final materials = List<Map<String, dynamic>>.from(c['materials'] as List? ?? []);
                            final flashcards = List<Map<String, dynamic>>.from(c['flashcards'] as List? ?? []);
                            final assignments = List<Map<String, dynamic>>.from(c['assignments'] as List? ?? []);
                            return Padding(
                              padding: const EdgeInsets.only(bottom: 12),
                              child: Semantics(
                                button: true,
                                label: tr(context, 'فتح المادة: ${c['subject_name'] ?? ''}', 'Open course: ${c['subject_name'] ?? ''}'),
                                child: InkWell(
                                onTap: () async {
                                  await Navigator.of(context).push(
                                    MaterialPageRoute(
                                      builder: (_) => StudentCourseDetailScreen(
                                        course: c,
                                        aiQuota: _aiQuota,
                                        onQuotaUpdated: (q) => setState(() => _aiQuota = q),
                                      ),
                                    ),
                                  );
                                },
                                borderRadius: BorderRadius.circular(16),
                                child: Container(
                                  padding: const EdgeInsets.all(16),
                                  decoration: BoxDecoration(
                                    color: _bgFor(token, palette),
                                    borderRadius: BorderRadius.circular(16),
                                  ),
                                  child: Row(
                                    children: [
                                      Expanded(
                                        child: Column(
                                          crossAxisAlignment: CrossAxisAlignment.start,
                                          children: [
                                            Text(
                                              c['subject_name']?.toString() ?? '',
                                              style: TextStyle(fontSize: 17, fontWeight: FontWeight.w700, color: _fgFor(token, palette)),
                                            ),
                                            const SizedBox(height: 4),
                                            Text('${c['teacher_name'] ?? ''}'),
                                            const SizedBox(height: 8),
                                            Wrap(
                                              spacing: 6,
                                              runSpacing: 4,
                                              children: [
                                                ReviewBadge(tr(context, '${lessons.length} دروس', '${lessons.length} ${lessons.length == 1 ? 'lesson' : 'lessons'}')),
                                                ReviewBadge('${materials.length} ${materials.length == 1 ? 'PDF' : 'PDFs'}'),
                                                ReviewBadge(tr(context, '${flashcards.length} بطاقة', '${flashcards.length} ${flashcards.length == 1 ? 'card' : 'cards'}')),
                                                ReviewBadge(tr(context, '${assignments.length} واجب', '${assignments.length} ${assignments.length == 1 ? 'assignment' : 'assignments'}')),
                                              ],
                                            ),
                                          ],
                                        ),
                                      ),
                                      Icon(Icons.arrow_forward_ios_rounded, size: 18, color: _fgFor(token, palette)),
                                    ],
                                  ),
                                ),
                              ),
                              ),
                            );
                          }),
                      ],

                      // TAB 1: Timetable by Day & Student Attendance
                      if (_tabIndex == 1) ...[
                        Text(tr(context, 'الجدول الأسبوعي (${_timetable.length} حصص)', 'Weekly schedule (${_timetable.length})'), style: Theme.of(context).textTheme.titleMedium),
                        const SizedBox(height: 8),
                        if (_timetable.isEmpty)
                          Card(child: Padding(padding: const EdgeInsets.all(16), child: Text(tr(context, 'الجدول الأسبوعي غير جاهز بعد.', 'No weekly schedule yet.'))))
                        else
                          ..._dayLabels.entries.map((dayEntry) {
                            final daySlots = _timetable.where((t) => t['day_of_week'] == dayEntry.key).toList();
                            if (daySlots.isEmpty) return const SizedBox.shrink();
                            return Card(
                              margin: const EdgeInsets.only(bottom: 10),
                              child: Padding(
                                padding: const EdgeInsets.all(12),
                                child: Column(
                                  crossAxisAlignment: CrossAxisAlignment.start,
                                  children: [
                                    Text(tr(context, dayEntry.value, _dayEnglish[dayEntry.key] ?? dayEntry.key), style: TextStyle(fontWeight: FontWeight.bold, color: palette.skyPrimary)),
                                    const Divider(),
                                    ...daySlots.map((t) => ListTile(
                                          dense: true,
                                          contentPadding: EdgeInsets.zero,
                                          leading: CircleAvatar(
                                            radius: 14,
                                            backgroundColor: palette.financeBg,
                                            child: Text('${t['period_number']}', style: TextStyle(fontSize: 12, color: palette.financeFg)),
                                          ),
                                          title: Text('${t['subject_name']}'),
                                          subtitle: Text(tr(context, '${t['teacher_name']} • القاعة: ${t['room_name']}', '${t['teacher_name']} • Room: ${t['room_name']}')),
                                        )),
                                  ],
                                ),
                              ),
                            );
                          }),
                        const SizedBox(height: 16),
                        Text(tr(context, 'آخر أيام الحضور (${_attendances.length})', 'Recent attendance (${_attendances.length})'), style: Theme.of(context).textTheme.titleMedium),
                        const SizedBox(height: 8),
                        if (_attendances.isEmpty)
                          Card(child: Padding(padding: const EdgeInsets.all(16), child: Text(tr(context, 'لم يُسجّل الحضور بعد.', 'No attendance records yet.'))))
                        else
                          ..._attendances.map((a) {
                            final st = a['status']?.toString() ?? 'present';
                            final label = switch (st) {
                              'present' => tr(context, 'حاضر ✅', 'Present'),
                              'absent' => tr(context, 'غائب ❌', 'Absent'),
                              'late' => tr(context, 'متأخر ⏰', 'Late'),
                              _ => tr(context, 'بعذر', 'Excused'),
                            };
                            return Card(
                              child: ListTile(
                                title: Text(tr(context, 'التاريخ: ${a['attendance_date']}', 'Date: ${a['attendance_date']}')),
                                trailing: ReviewBadge(label),
                              ),
                            );
                          }),
                      ],

                      // TAB 2: Exams, Results & Positive Conduct
                      if (_tabIndex == 2) ...[
                        Text(tr(context, 'الامتحانات القادمة (${_exams.length})', 'Upcoming exams (${_exams.length})'), style: Theme.of(context).textTheme.titleMedium),
                        const SizedBox(height: 8),
                        if (_exams.isEmpty)
                          Card(child: Padding(padding: const EdgeInsets.all(16), child: Text(tr(context, 'لا توجد امتحانات قادمة.', 'No exams scheduled.'))))
                        else
                          ..._exams.map((ex) => Card(
                                child: ListTile(
                                  leading: CircleAvatar(
                                    backgroundColor: palette.financeBg,
                                    child: Icon(Icons.assignment_turned_in_outlined, color: palette.financeFg),
                                  ),
                                  title: Text('${ex['title']}'),
                                  subtitle: Text(tr(context, '${ex['subject_name'] ?? ''} • أعلى درجة: ${ex['max_score']} • الزمن: ${ex['duration_minutes']} د', '${ex['subject_name'] ?? ''} • Max: ${ex['max_score']} • ${ex['duration_minutes']} min')),
                                ),
                              )),
                        const SizedBox(height: 16),
                        PublishedResultsPanel(rows: _publishedResults),
                        const SizedBox(height: 16),
                        Text(tr(context, 'درجات سابقة (${_grades.length})', 'Previous grades (${_grades.length})'), style: Theme.of(context).textTheme.titleMedium),
                        const SizedBox(height: 8),
                        if (_grades.isEmpty)
                          Card(child: Padding(padding: const EdgeInsets.all(16), child: Text(tr(context, 'لم تُضف درجات بعد.', 'No grades recorded yet.'))))
                        else
                          ..._grades.map((g) => Card(
                                child: ListTile(
                                  leading: CircleAvatar(
                                    backgroundColor: palette.hrBg,
                                    child: Icon(Icons.workspace_premium_outlined, color: palette.hrFg),
                                  ),
                                  title: Text('${g['subject_name']} (${g['exam_title'] ?? ''})'),
                                  trailing: Text('${g['score']} / ${g['max_score']} (${g['grade_letter']})'),
                                ),
                              )),
                        if (_behaviors.isNotEmpty) ...[
                          const SizedBox(height: 16),
                          Text(tr(context, 'ملاحظات المعلمين (${_behaviors.length})', 'Behavior notes (${_behaviors.length})'), style: Theme.of(context).textTheme.titleMedium),
                          const SizedBox(height: 8),
                          ..._behaviors.map((b) => Card(
                                child: ListTile(
                                  leading: Icon(Icons.star_outline, color: palette.academicFg),
                                  title: Text(b['title']?.toString() ?? ''),
                                  subtitle: Text(b['notes']?.toString() ?? ''),
                                ),
                              )),
                        ],
                      ],
                    ],
                  ),
                ),
    );
  }
}
