import 'package:madar_ui/madar_ui.dart';
import 'package:flutter/material.dart';
import '../services/api_client.dart';
import '../widgets/catalog_dialogs.dart';
import 'exam_paper_builder_screen.dart';

class ExamsScreen extends StatefulWidget {
  final int branchId;
  const ExamsScreen({super.key, required this.branchId});

  @override
  State<ExamsScreen> createState() => _ExamsScreenState();
}

class _ExamsScreenState extends State<ExamsScreen> {
  List<Map<String, dynamic>> _exams = [];
  List<Map<String, dynamic>> _students = [];
  List<String> _grades = [];
  List<String> _subjects = [];
  List<Map<String, dynamic>> _teachers = [];
  bool _loading = true;
  String? _error;

  bool get _canManage => ApiClient.instance.hasPermission('exams.manage');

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
      final list = await ApiClient.instance.fetchExams(branchId: widget.branchId);
      final cat = await ApiClient.instance.fetchAcademicCatalog(branchId: widget.branchId);
      final students = ApiClient.instance.hasPermission('students.view')
          ? await ApiClient.instance.fetchStudents(branchId: widget.branchId)
          : List<Map<String, dynamic>>.from(cat['students'] as List? ?? []);
      final grades = List<Map<String, dynamic>>.from(cat['grades'] as List? ?? [])
          .map((g) => g['name'].toString())
          .toList();
      final subjects = List<String>.from(cat['subjects'] as List? ?? []);
      final teachers = List<Map<String, dynamic>>.from(cat['teachers'] as List? ?? []);
      if (mounted) {
        setState(() {
          _exams = list;
          _students = students;
          _grades = grades;
          _subjects = subjects;
          _teachers = teachers;
        });
      }
    } catch (e) {
      if (mounted) setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _showCreateExamDialog() async {
    final titleCtrl = TextEditingController();
    final manualSubjectCtrl = TextEditingController();
    final durationCtrl = TextEditingController(text: '90');
    final maxScoreCtrl = TextEditingController(text: '100');
    final notesCtrl = TextEditingController();
    String? selectedGrade = _grades.isNotEmpty ? _grades.first : null;
    String? selectedSubject = _subjects.isNotEmpty ? _subjects.first : null;
    bool allowOfficePrint = false;

    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, setDialogState) => AlertDialog(
          title: const Text('إنشاء امتحان جديد'),
          content: SingleChildScrollView(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                TextField(controller: titleCtrl, decoration: const InputDecoration(labelText: 'عنوان الامتحان')),
                const SizedBox(height: 10),
                Row(
                  children: [
                    Expanded(
                      child: DropdownButtonFormField<String>(
                        initialValue: selectedGrade,
                        decoration: const InputDecoration(labelText: 'الصف الدراسي'),
                        items: _grades.map((g) => DropdownMenuItem<String>(value: g, child: Text(g))).toList(),
                        onChanged: (v) => setDialogState(() => selectedGrade = v),
                      ),
                    ),
                    IconButton(
                      tooltip: 'إضافة صف جديد',
                      icon: Icon(Icons.add_circle_outline, color: ReviewPalette.of(context).skyPrimary),
                      onPressed: () async {
                        final added = await showQuickAddGradeDialog(ctx, widget.branchId);
                        if (added != null) {
                          if (!_grades.contains(added)) _grades.add(added);
                          if (ctx.mounted) setDialogState(() => selectedGrade = added);
                        }
                      },
                    ),
                  ],
                ),
                const SizedBox(height: 10),
                Row(
                  children: [
                    Expanded(
                      child: _subjects.isNotEmpty
                          ? DropdownButtonFormField<String>(
                              initialValue: selectedSubject,
                              decoration: const InputDecoration(labelText: 'المادة الدراسية'),
                              items: _subjects.map((s) => DropdownMenuItem<String>(value: s, child: Text(s))).toList(),
                              onChanged: (v) => setDialogState(() => selectedSubject = v),
                            )
                          : TextField(controller: manualSubjectCtrl, decoration: const InputDecoration(labelText: 'المادة الدراسية')),
                    ),
                    if (selectedGrade != null)
                      IconButton(
                        tooltip: 'إضافة مادة جديدة',
                        icon: Icon(Icons.add_circle_outline, color: ReviewPalette.of(context).skyPrimary),
                        onPressed: () async {
                          final added = await showQuickAddSubjectDialog(
                            ctx,
                            widget.branchId,
                            gradeLevel: selectedGrade!,
                            teachers: _teachers,
                          );
                          if (added != null) {
                            if (!_subjects.contains(added)) _subjects.add(added);
                            if (ctx.mounted) setDialogState(() => selectedSubject = added);
                          }
                        },
                      ),
                  ],
                ),
                const SizedBox(height: 10),
                Row(
                  children: [
                    Expanded(
                      child: TextField(
                        controller: durationCtrl,
                        keyboardType: TextInputType.number,
                        decoration: const InputDecoration(labelText: 'الزمن (دقيقة)'),
                      ),
                    ),
                    const SizedBox(width: 8),
                    Expanded(
                      child: TextField(
                        controller: maxScoreCtrl,
                        keyboardType: TextInputType.number,
                        decoration: const InputDecoration(labelText: 'الدرجة العظمى'),
                      ),
                    ),
                  ],
                ),
                const SizedBox(height: 10),
                TextField(controller: notesCtrl, decoration: const InputDecoration(labelText: 'تعليمات الترويسة للمتقدمين (اختياري)')),
                const SizedBox(height: 8),
                CheckboxListTile(
                  contentPadding: EdgeInsets.zero,
                  title: const Text('تمكين مكتب الامتحانات من الطباعة والحفظ'),
                  value: allowOfficePrint,
                  onChanged: (v) => setDialogState(() => allowOfficePrint = v == true),
                ),
              ],
            ),
          ),
          actions: [
            TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('إلغاء')),
            FilledButton(
              onPressed: () async {
                final sub = _subjects.isNotEmpty ? (selectedSubject ?? '') : manualSubjectCtrl.text.trim();
                if (selectedGrade == null || sub.isEmpty) {
                  ScaffoldMessenger.of(ctx).showSnackBar(
                    const SnackBar(content: Text('يرجى اختيار الصف والمادة الدراسية.')),
                  );
                  return;
                }
                try {
                  await ApiClient.instance.createExam({
                    'branch_id': widget.branchId,
                    'title': titleCtrl.text.trim(),
                    'subject_name': sub,
                    'grade_level': selectedGrade,
                    'duration_minutes': int.tryParse(durationCtrl.text) ?? 90,
                    'max_score': double.tryParse(maxScoreCtrl.text) ?? 100,
                    'allow_exam_office_print': allowOfficePrint,
                    if (notesCtrl.text.trim().isNotEmpty) 'teacher_notes': notesCtrl.text.trim(),
                  });
                  if (ctx.mounted) Navigator.pop(ctx, true);
                } catch (e) {
                  if (ctx.mounted) {
                    ScaffoldMessenger.of(ctx).showSnackBar(
                      SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
                    );
                  }
                }
              },
              child: const Text('حفظ الامتحان'),
            ),
          ],
        ),
      ),
    );
    titleCtrl.dispose();
    manualSubjectCtrl.dispose();
    durationCtrl.dispose();
    maxScoreCtrl.dispose();
    notesCtrl.dispose();
    if (ok == true) _load();
  }

  Future<void> _showRecordGradeDialog(Map<String, dynamic> exam) async {
    if (_students.isEmpty) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('لا يوجد طلاب مسجلون لرصد الدرجات.')),
      );
      return;
    }

    int selectedStudentId = int.parse(_students.first['id'].toString());
    final subjectOptions = {
      if ((exam['subject_name']?.toString() ?? '').trim().isNotEmpty) exam['subject_name'].toString().trim(),
      ..._subjects,
    }.toList();
    String? selectedSubject = subjectOptions.isNotEmpty ? subjectOptions.first : null;
    final manualSubjectCtrl = TextEditingController(text: exam['subject_name']?.toString() ?? '');
    final scoreCtrl = TextEditingController();

    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, setDialogState) => AlertDialog(
          title: Text('رصد درجة — ${exam['title']}'),
          content: SingleChildScrollView(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                DropdownButtonFormField<int>(
                  initialValue: selectedStudentId,
                  decoration: const InputDecoration(labelText: 'الطالب'),
                  items: _students
                      .map((s) => DropdownMenuItem<int>(
                            value: int.parse(s['id'].toString()),
                            child: Text('${s['full_name']} (${s['grade_level']})'),
                          ))
                      .toList(),
                  onChanged: (v) => selectedStudentId = v ?? selectedStudentId,
                ),
                const SizedBox(height: 10),
                if (subjectOptions.isNotEmpty)
                  DropdownButtonFormField<String>(
                    initialValue: selectedSubject,
                    decoration: const InputDecoration(labelText: 'المادة'),
                    items: subjectOptions.map((s) => DropdownMenuItem<String>(value: s, child: Text(s))).toList(),
                    onChanged: (v) => setDialogState(() => selectedSubject = v),
                  )
                else
                  TextField(controller: manualSubjectCtrl, decoration: const InputDecoration(labelText: 'المادة')),
                const SizedBox(height: 10),
                TextField(
                  controller: scoreCtrl,
                  keyboardType: TextInputType.number,
                  decoration: InputDecoration(labelText: 'الدرجة (من ${exam['max_score']})'),
                ),
              ],
            ),
          ),
          actions: [
            TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('إلغاء')),
            FilledButton(
              onPressed: () async {
                final sub = subjectOptions.isNotEmpty ? (selectedSubject ?? '') : manualSubjectCtrl.text.trim();
                try {
                  final res = await ApiClient.instance.recordExamGrade(
                    int.parse(exam['id'].toString()),
                    studentId: selectedStudentId,
                    subjectName: sub,
                    score: double.tryParse(scoreCtrl.text) ?? 0,
                  );
                  if (ctx.mounted) Navigator.pop(ctx, true);
                  if (mounted) {
                    ScaffoldMessenger.of(context).showSnackBar(
                      SnackBar(content: Text('تم الرصد: ${res['grade_letter']}')),
                    );
                  }
                } catch (e) {
                  if (ctx.mounted) {
                    ScaffoldMessenger.of(ctx).showSnackBar(
                      SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
                    );
                  }
                }
              },
              child: const Text('حفظ الدرجة'),
            ),
          ],
        ),
      ),
    );
    manualSubjectCtrl.dispose();
    scoreCtrl.dispose();
    if (ok == true) _load();
  }

  Future<void> _showCertificate() async {
    if (_students.isEmpty) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('لا يوجد طلاب مسجلون لإصدار شهادة.')),
      );
      return;
    }

    int selectedStudentId = int.parse(_students.first['id'].toString());
    if (_students.length > 1) {
      final picked = await showDialog<int>(
        context: context,
        builder: (ctx) => SimpleDialog(
          title: const Text('اختر الطالب لعرض الشهادة'),
          children: _students
              .map((s) => SimpleDialogOption(
                    onPressed: () => Navigator.pop(ctx, int.parse(s['id'].toString())),
                    child: Text('${s['full_name']} (${s['academic_code']})'),
                  ))
              .toList(),
        ),
      );
      if (picked == null) return;
      selectedStudentId = picked;
    }

    try {
      final cert = await ApiClient.instance.fetchStudentCertificate(selectedStudentId);
      if (!mounted) return;
      final student = cert['student'] as Map<String, dynamic>;
      final summary = cert['summary'] as Map<String, dynamic>;
      final subjects = List<Map<String, dynamic>>.from(cert['subjects'] as List);

      showDialog(
        context: context,
        builder: (ctx) => AlertDialog(
          title: const Text('كشف الدرجات والشهادة الأكاديمية'),
          content: SingleChildScrollView(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text('${student['full_name']} (${student['academic_code']})', style: const TextStyle(fontWeight: FontWeight.bold)),
                Text('الصف: ${student['grade_level']}'),
                const Divider(),
                if (subjects.isEmpty)
                  const Text('لم ترصد درجات لهذا الطالب بعد.')
                else
                  ...subjects.map((s) => ListTile(
                        contentPadding: EdgeInsets.zero,
                        title: Text(s['subject_name'].toString()),
                        trailing: Text('${s['score']} / ${s['max_score']} (${s['grade_letter']})'),
                      )),
                const Divider(),
                Text(
                  'المعدل العام: ${summary['average_percent']}% • النتيجة: ${summary['standing']}',
                  style: TextStyle(fontWeight: FontWeight.bold, color: ReviewPalette.of(context).academicFg),
                ),
              ],
            ),
          ),
          actions: [
            TextButton(onPressed: () => Navigator.pop(ctx), child: const Text('إغلاق')),
          ],
        ),
      );
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
        );
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text('الامتحانات وأوراق الأسئلة والشهادات'),
        actions: [
          if (ApiClient.instance.hasPermission('students.view'))
            IconButton(
              tooltip: 'عرض شهادة طالب',
              onPressed: _showCertificate,
              icon: const Icon(Icons.workspace_premium_outlined),
            ),
        ],
      ),
      floatingActionButton: _canManage
          ? FloatingActionButton.extended(
              backgroundColor: ReviewPalette.of(context).skyPrimary,
              foregroundColor: ReviewPalette.of(context).onPrimaryAction,
              onPressed: _showCreateExamDialog,
              icon: const Icon(Icons.note_add_outlined),
              label: const Text('إنشاء امتحان'),
            )
          : null,
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : _error != null
              ? Center(child: Text(_error!))
              : _exams.isEmpty
                  ? const Center(child: Text('لا توجد امتحانات مسجلة لهذا الفرع بعد.'))
                  : ListView.separated(
                      padding: const EdgeInsets.all(20),
                      itemCount: _exams.length,
                      separatorBuilder: (_, __) => const SizedBox(height: 12),
                      itemBuilder: (context, i) {
                        final e = _exams[i];
                        final allowPrint = e['allow_exam_office_print'] == true || e['allow_exam_office_print'] == 1;
                        return Card(
                          child: Padding(
                            padding: const EdgeInsets.all(14),
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                ListTile(
                                  contentPadding: EdgeInsets.zero,
                                  leading: CircleAvatar(
                                    backgroundColor: ReviewPalette.of(context).academicBg,
                                    child: Icon(Icons.assignment_turned_in_outlined, color: ReviewPalette.of(context).academicFg),
                                  ),
                                  title: Text('${e['title']}'),
                                  subtitle: Text(
                                    '${e['subject_name'] ?? 'عام'} • ${e['grade_level']} • أسئلة: ${e['questions_count'] ?? 0} • الدرجة: ${e['max_score']}',
                                  ),
                                  trailing: Chip(
                                    backgroundColor: allowPrint ? ReviewPalette.of(context).academicBg : ReviewPalette.of(context).hrBg,
                                    label: Text(
                                      allowPrint ? 'مسموح لمكتب الامتحانات' : 'مسودة المعلم',
                                      style: TextStyle(fontSize: 12, color: allowPrint ? ReviewPalette.of(context).academicFg : ReviewPalette.of(context).hrFg),
                                    ),
                                  ),
                                ),
                                Wrap(
                                  spacing: 8,
                                  runSpacing: 8,
                                  children: [
                                    FilledButton.tonalIcon(
                                      onPressed: () async {
                                        await Navigator.of(context).push(
                                          MaterialPageRoute(
                                            builder: (_) => ExamPaperBuilderScreen(
                                              examId: int.parse(e['id'].toString()),
                                              examTitle: e['title']?.toString() ?? '',
                                            ),
                                          ),
                                        );
                                        _load();
                                      },
                                      icon: const Icon(Icons.description_outlined, size: 18),
                                      label: Text(_canManage ? 'الأسئلة والطباعة' : 'طباعة / حفظ الامتحان'),
                                    ),
                                    if (_canManage)
                                      OutlinedButton.icon(
                                        onPressed: () => _showRecordGradeDialog(e),
                                        icon: const Icon(Icons.grading_outlined, size: 18),
                                        label: const Text('رصد درجة'),
                                      ),
                                  ],
                                ),
                              ],
                            ),
                          ),
                        );
                      },
                    ),
    );
  }
}
