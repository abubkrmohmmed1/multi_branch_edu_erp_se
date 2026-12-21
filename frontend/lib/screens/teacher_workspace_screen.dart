import 'dart:async';

import 'package:flutter/material.dart';

import '../services/api_client.dart';
import '../widgets/change_password_dialog.dart';
import 'login_screen.dart';
import 'scoped_teacher_tool_screen.dart';
import 'teacher_schedule_screen.dart';
import 'teacher_cover_screen.dart';
import 'academic_results_screen.dart';
import 'classroom_staff_screen.dart';

class TeacherWorkspaceScreen extends StatefulWidget {
  const TeacherWorkspaceScreen({super.key, this.loadWorkspace});

  final Future<Map<String, dynamic>> Function()? loadWorkspace;

  @override
  State<TeacherWorkspaceScreen> createState() => _TeacherWorkspaceScreenState();
}

class _TeacherWorkspaceScreenState extends State<TeacherWorkspaceScreen>
    with WidgetsBindingObserver {
  late Future<Map<String, dynamic>> _workspace;
  late final Timer _refreshTimer;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _workspace = _load();
    _refreshTimer = Timer.periodic(const Duration(minutes: 1), (_) {
      if (WidgetsBinding.instance.lifecycleState == AppLifecycleState.resumed) {
        unawaited(_refresh());
      }
    });
  }

  @override
  void dispose() {
    _refreshTimer.cancel();
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) unawaited(_refresh());
  }

  Future<Map<String, dynamic>> _load() =>
      (widget.loadWorkspace ?? ApiClient.instance.fetchTeacherWorkspace)();

  Future<void> _refresh() async {
    final fresh = _load();
    setState(() {
      _workspace = fresh;
    });
    try {
      await fresh;
    } catch (_) {
      // The FutureBuilder replaces previous data with the failure state.
    }
  }

  @override
  Widget build(BuildContext context) => Directionality(
        textDirection: TextDirection.rtl,
        child: Scaffold(
          appBar: AppBar(
            title: const Text('مساحة المعلم'),
            actions: [
              IconButton(
                tooltip: 'تغيير كلمة المرور',
                icon: const Icon(Icons.lock_outline),
                onPressed: () => showChangePasswordDialog(context),
              ),
              IconButton(
                tooltip: 'خروج',
                icon: const Icon(Icons.logout),
                onPressed: () {
                  ApiClient.instance.logout();
                  Navigator.of(context).pushReplacement(
                    MaterialPageRoute(builder: (_) => const LoginScreen()),
                  );
                },
              ),
            ],
          ),
          body: FutureBuilder<Map<String, dynamic>>(
            future: _workspace,
            builder: (context, snapshot) {
              if (snapshot.connectionState != ConnectionState.done) {
                return const Center(child: CircularProgressIndicator());
              }
              if (snapshot.hasError) {
                return Center(
                    child: TextButton(
                        onPressed: _refresh,
                        child:
                            const Text('تعذر جلب الإسنادات. حاول من جديد.')));
              }
              final data = snapshot.requireData;
              final sections =
                  List<Map<String, dynamic>>.from(data['sections'] as List);
              final overview = data['overview'] as Map;
              final tools = data['tools'] as Map;
              final scopes = data['attendance_duties'] as List? ?? const [];
              final rosterAllowed = tools['roster'] == true;
              return RefreshIndicator(
                onRefresh: _refresh,
                child: ListView(
                  physics: const AlwaysScrollableScrollPhysics(),
                  padding: const EdgeInsets.all(16),
                  children: [
                    Container(
                      decoration: BoxDecoration(
                          color: Theme.of(context).colorScheme.primaryContainer,
                          borderRadius: BorderRadius.circular(20)),
                      padding: const EdgeInsets.all(16),
                      child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text('نظرة عامة',
                                style:
                                    Theme.of(context).textTheme.headlineSmall),
                            const SizedBox(height: 8),
                            if (sections.isEmpty)
                              Text(scopes.isEmpty ? 'لسه ما اتسند ليك أي فصل أو مادة' : 'ما عندك إسناد تدريس حالياً.')
                            else ...[
                              const Text(
                                  'الفصول والمواد المسندة ليك في السنة النشطة.'),
                              const SizedBox(height: 8),
                              Wrap(spacing: 8, runSpacing: 4, children: [
                                Chip(
                                    label: Text(
                                        'الفصول: ${overview['section_count']}')),
                                Chip(
                                    label: Text(
                                        'إسنادات المواد: ${overview['subject_assignment_count']}')),
                              ]),
                            ],
                          ]),
                    ),
                    if (data['cover_inbox'] is int)
                      Padding(padding: const EdgeInsets.only(top: 12), child: OutlinedButton.icon(
                        icon: const Icon(Icons.swap_horiz),
                        label: Text((data['cover_inbox'] as int) > 0 ? 'تغطية وتبديل الحصص (${data['cover_inbox']})' : 'تغطية وتبديل الحصص'),
                        onPressed: () async {
                          await Navigator.of(context).push(MaterialPageRoute(builder: (_) => const TeacherCoverScreen()));
                          if (mounted) unawaited(_refresh());
                        },
                      )),
                    if (scopes.isNotEmpty) Padding(
                      padding: const EdgeInsets.only(top: 12),
                      child: FilledButton(onPressed: () => Navigator.of(context).push(MaterialPageRoute(
                        builder: (_) => const AttendanceDutiesScreen(),
                      )), child: const Text('فصول التحضير المكلّف بيها')),
                    ),
                    if (sections.isNotEmpty) ...[
                      const SizedBox(height: 20),
                      Text('فصولي وموادي',
                          style: Theme.of(context).textTheme.titleLarge),
                      const SizedBox(height: 8),
                      ...sections.map((section) => _SectionCard(
                            section: section,
                            tools: tools,
                            openTool: (subject, kind) async {
                              await Navigator.of(context).push(MaterialPageRoute(
                                builder: (_) => switch (kind) {
                                  'schedule' => TeacherScheduleScreen(section: section['id'] as int, subject: subject),
                                  'results' => TeacherResultsScreen(section: section['id'] as int, subject: subject),
                                  'learning' => ClassroomTeacherScreen(section: section['id'] as int, subject: subject),
                                  _ => ScopedTeacherToolScreen(section: section['id'] as int, subject: subject, kind: kind),
                                },
                              ));
                              if (mounted) unawaited(_refresh());
                            },
                            openRoster: rosterAllowed
                                ? (subject) async {
                                    await Navigator.of(context).push(
                                        MaterialPageRoute(
                                            builder: (_) =>
                                                _TeacherRosterScreen(
                                                    section:
                                                        section['id'] as int,
                                                    subject: subject)));
                                    if (mounted) unawaited(_refresh());
                                  }
                                : null,
                          )),
                    ],
                  ],
                ),
              );
            },
          ),
        ),
      );
}

class _SectionCard extends StatelessWidget {
  const _SectionCard({
    required this.section,
    required this.openRoster,
    required this.tools,
    required this.openTool,
  });

  final Map<String, dynamic> section;
  final Future<void> Function(int subject)? openRoster;
  final Map tools;
  final Future<void> Function(int subject, String kind) openTool;

  @override
  Widget build(BuildContext context) => Card(
        margin: const EdgeInsets.only(bottom: 12),
        child: Padding(
          padding: const EdgeInsets.all(14),
          child:
              Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
            Text('${section['grade']} · ${section['name']}',
                style: Theme.of(context).textTheme.titleMedium),
            Text('${section['branch']} · \u2066${section['school_year']}\u2069'),
            const SizedBox(height: 10),
            LayoutBuilder(builder: (context, constraints) {
              final width = constraints.maxWidth;
              final columns = width >= 620 ? 3 : (width >= 290 ? 2 : 1);
              return Wrap(spacing: 8, runSpacing: 8, children: [
                for (final subject in List<Map<String, dynamic>>.from(
                    section['subjects'] as List))
                  SizedBox(
                    width: (width - (columns - 1) * 8) / columns,
                    child: Card.outlined(
                      margin: EdgeInsets.zero,
                      child: Padding(
                        padding: const EdgeInsets.all(10),
                        child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text(subject['name'] as String,
                                  style:
                                      Theme.of(context).textTheme.titleSmall),
                              if (openRoster != null)
                                TextButton(
                                  onPressed: () =>
                                      openRoster!(subject['id'] as int),
                                  child: const Text('كشف الطلاب'),
                                ),
                              for (final tool in {...teacherToolLabels, 'schedule': 'الجدول ودرس الحصة', 'results':'درجات المادة', 'learning': 'الدروس والواجبات المنشورة'}.entries)
                                if (tools[tool.key] == true)
                                  TextButton(
                                    onPressed: () => openTool(subject['id'] as int, tool.key),
                                    child: Text(tool.value),
                                  ),
                            ]),
                      ),
                    ),
                  ),
              ]);
            }),
          ]),
        ),
      );
}

class _TeacherRosterScreen extends StatefulWidget {
  const _TeacherRosterScreen({required this.section, required this.subject});

  final int section;
  final int subject;

  @override
  State<_TeacherRosterScreen> createState() => _TeacherRosterScreenState();
}

class _TeacherRosterScreenState extends State<_TeacherRosterScreen>
    with WidgetsBindingObserver {
  late final Timer _refreshTimer;
  int _page = 1;
  late Future<Map<String, dynamic>> _data = _load(_page);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _refreshTimer = Timer.periodic(const Duration(minutes: 1), (_) {
      if (WidgetsBinding.instance.lifecycleState == AppLifecycleState.resumed)
        _go(_page);
    });
  }

  @override
  void dispose() {
    _refreshTimer.cancel();
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) _go(_page);
  }

  Future<Map<String, dynamic>> _load(int page) => ApiClient.instance
      .fetchTeacherRoster(widget.section, widget.subject, page: page);

  void _go(int page) => setState(() {
        _page = page;
        _data = _load(page);
      });

  @override
  Widget build(BuildContext context) => Directionality(
        textDirection: TextDirection.rtl,
        child: Scaffold(
          appBar: AppBar(title: const Text('كشف الطلاب')),
          body: FutureBuilder<Map<String, dynamic>>(
            future: _data,
            builder: (context, snapshot) {
              if (snapshot.connectionState != ConnectionState.done) {
                return const Center(child: CircularProgressIndicator());
              }
              if (snapshot.hasError) {
                return Center(
                    child: TextButton(
                        onPressed: () => _go(_page),
                        child: const Text('الكشف غير متاح. حاول من جديد.')));
              }
              final data = snapshot.requireData;
              final pages = data['students'] as Map;
              final students =
                  List<Map<String, dynamic>>.from(pages['data'] as List);
              return RefreshIndicator(
                onRefresh: () async {
                  _go(_page);
                  try {
                    await _data;
                  } catch (_) {}
                },
                child: ListView(
                    physics: const AlwaysScrollableScrollPhysics(),
                    children: [
                      ListTile(
                          title: Text('${data['grade']} · ${data['section']}'),
                          subtitle: Text(data['subject'] as String)),
                      if (students.isEmpty)
                        const ListTile(
                            title: Text('ما في طلاب مقيدين في الفصل هسع.')),
                      for (final student in students)
                        ListTile(
                            title: Text(student['full_name'] as String),
                            subtitle: Text(
                                student['academic_code'] as String? ?? '',
                                textDirection: TextDirection.ltr)),
                      Wrap(alignment: WrapAlignment.center, children: [
                        if (_page > 1)
                          TextButton(
                              onPressed: () => _go(_page - 1),
                              child: const Text('السابق')),
                        if (pages['next_page_url'] != null)
                          TextButton(
                              onPressed: () => _go(_page + 1),
                              child: const Text('التالي')),
                      ]),
                    ]),
              );
            },
          ),
        ),
      );
}
