import 'package:madar_ui/madar_ui.dart';
import 'package:flutter/material.dart';
import '../services/api_client.dart';
import '../widgets/catalog_dialogs.dart';

class TimetableScreen extends StatefulWidget {
  final int branchId;
  const TimetableScreen({super.key, required this.branchId});

  @override
  State<TimetableScreen> createState() => _TimetableScreenState();
}

class _TimetableScreenState extends State<TimetableScreen> {
  List<Map<String, dynamic>> _slots = [];
  List<String> _grades = [];
  List<String> _subjects = [];
  List<Map<String, dynamic>> _teachers = [];
  bool _loading = true;
  String? _error;

  final Map<String, String> _days = const {
    'sun': 'الأحد',
    'mon': 'الإثنين',
    'tue': 'الثلاثاء',
    'wed': 'الأربعاء',
    'thu': 'الخميس',
  };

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
      final list = await ApiClient.instance.fetchTimetables(branchId: widget.branchId);
      final cat = await ApiClient.instance.fetchAcademicCatalog(branchId: widget.branchId);
      final grades = List<Map<String, dynamic>>.from(cat['grades'] as List? ?? [])
          .map((g) => g['name'].toString())
          .toList();
      final subjects = List<String>.from(cat['subjects'] as List? ?? []);
      final teachers = List<Map<String, dynamic>>.from(cat['teachers'] as List? ?? []);
      if (mounted) {
        setState(() {
          _slots = list;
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

  Future<void> _showAddDialog() async {
    final roomCtrl = TextEditingController();
    final manualSubjectCtrl = TextEditingController();
    final manualTeacherCtrl = TextEditingController();
    String? grade = _grades.isNotEmpty ? _grades.first : null;
    String? subject = _subjects.isNotEmpty ? _subjects.first : null;
    String? teacher = _teachers.isNotEmpty ? _teachers.first['full_name'].toString() : null;
    String day = 'sun';
    int period = 1;

    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, setDialogState) => AlertDialog(
          title: const Text('إضافة حصة للجدول الدراسي'),
          content: SingleChildScrollView(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                Row(
                  children: [
                    Expanded(
                      child: DropdownButtonFormField<String>(
                        initialValue: grade,
                        decoration: const InputDecoration(labelText: 'الصف الدراسي'),
                        items: _grades.map((g) => DropdownMenuItem<String>(value: g, child: Text(g))).toList(),
                        onChanged: (v) => setDialogState(() => grade = v),
                      ),
                    ),
                    IconButton(
                      tooltip: 'إضافة صف جديد',
                      icon: Icon(Icons.add_circle_outline, color: ReviewPalette.of(context).skyPrimary),
                      onPressed: () async {
                        final added = await showQuickAddGradeDialog(ctx, widget.branchId);
                        if (added != null) {
                          if (!_grades.contains(added)) _grades.add(added);
                          if (ctx.mounted) setDialogState(() => grade = added);
                        }
                      },
                    ),
                  ],
                ),
                const SizedBox(height: 10),
                DropdownButtonFormField<String>(
                  initialValue: day,
                  decoration: const InputDecoration(labelText: 'اليوم'),
                  items: _days.entries.map((e) => DropdownMenuItem(value: e.key, child: Text(e.value))).toList(),
                  onChanged: (v) => day = v ?? 'sun',
                ),
                const SizedBox(height: 10),
                DropdownButtonFormField<int>(
                  initialValue: period,
                  decoration: const InputDecoration(labelText: 'الحصة'),
                  items: List.generate(6, (i) => DropdownMenuItem(value: i + 1, child: Text('الحصة ${i + 1}'))),
                  onChanged: (v) => period = v ?? 1,
                ),
                const SizedBox(height: 10),
                Row(
                  children: [
                    Expanded(
                      child: _subjects.isNotEmpty
                          ? DropdownButtonFormField<String>(
                              initialValue: subject,
                              decoration: const InputDecoration(labelText: 'المادة'),
                              items: _subjects.map((s) => DropdownMenuItem<String>(value: s, child: Text(s))).toList(),
                              onChanged: (v) => setDialogState(() => subject = v),
                            )
                          : TextField(controller: manualSubjectCtrl, decoration: const InputDecoration(labelText: 'المادة')),
                    ),
                    if (grade != null)
                      IconButton(
                        tooltip: 'إضافة مادة جديدة',
                        icon: Icon(Icons.add_circle_outline, color: ReviewPalette.of(context).skyPrimary),
                        onPressed: () async {
                          final added = await showQuickAddSubjectDialog(
                            ctx,
                            widget.branchId,
                            gradeLevel: grade!,
                            teachers: _teachers,
                          );
                          if (added != null) {
                            if (!_subjects.contains(added)) _subjects.add(added);
                            if (ctx.mounted) setDialogState(() => subject = added);
                          }
                        },
                      ),
                  ],
                ),
                const SizedBox(height: 10),
                if (_teachers.isNotEmpty)
                  DropdownButtonFormField<String>(
                    initialValue: teacher,
                    decoration: const InputDecoration(labelText: 'المعلم'),
                    items: _teachers
                        .map((t) => DropdownMenuItem<String>(
                              value: t['full_name'].toString(),
                              child: Text('${t['full_name']} (${t['job_title']})'),
                            ))
                        .toList(),
                    onChanged: (v) => setDialogState(() => teacher = v),
                  )
                else
                  TextField(controller: manualTeacherCtrl, decoration: const InputDecoration(labelText: 'المعلم')),
                const SizedBox(height: 10),
                TextField(controller: roomCtrl, decoration: const InputDecoration(labelText: 'القاعة')),
              ],
            ),
          ),
          actions: [
            TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('إلغاء')),
            FilledButton(
              onPressed: () async {
                final selectedSub = _subjects.isNotEmpty ? (subject ?? '') : manualSubjectCtrl.text.trim();
                final selectedTeacher = _teachers.isNotEmpty ? (teacher ?? '') : manualTeacherCtrl.text.trim();
                if (grade == null || selectedSub.isEmpty) {
                  ScaffoldMessenger.of(ctx).showSnackBar(
                    const SnackBar(content: Text('يرجى اختيار الصف والمادة الدراسية.')),
                  );
                  return;
                }
                try {
                  await ApiClient.instance.createTimetableSlot({
                    'branch_id': widget.branchId,
                    'grade_level': grade,
                    'day_of_week': day,
                    'period_number': period,
                    'subject_name': selectedSub,
                    'teacher_name': selectedTeacher,
                    'room_name': roomCtrl.text.trim(),
                  });
                  if (ctx.mounted) Navigator.pop(ctx, true);
                } catch (e) {
                  if (ctx.mounted) {
                    ScaffoldMessenger.of(ctx).showSnackBar(
                      SnackBar(
                        backgroundColor: ReviewPalette.of(context).error,
                        content: Text(e.toString().replaceFirst('Exception: ', '')),
                      ),
                    );
                  }
                }
              },
              child: const Text('إضافة الحصة'),
            ),
          ],
        ),
      ),
    );
    roomCtrl.dispose();
    manualSubjectCtrl.dispose();
    manualTeacherCtrl.dispose();
    if (ok == true) _load();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('الجداول الدراسية ومنع التعارض')),
      floatingActionButton: FloatingActionButton.extended(
        backgroundColor: ReviewPalette.of(context).skyPrimary,
        foregroundColor: ReviewPalette.of(context).onPrimaryAction,
        onPressed: _showAddDialog,
        icon: const Icon(Icons.add),
        label: const Text('إضافة حصة'),
      ),
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : _error != null
              ? Center(child: Text(_error!))
              : _slots.isEmpty
                  ? const Center(child: Text('لا توجد حصص مسجلة في الجدول بعد.'))
                  : ListView.separated(
                      padding: const EdgeInsets.all(20),
                      itemCount: _slots.length,
                      separatorBuilder: (_, __) => const SizedBox(height: 12),
                      itemBuilder: (context, i) {
                        final s = _slots[i];
                        final dayLabel = _days[s['day_of_week']] ?? s['day_of_week'];
                        return Card(
                          child: ListTile(
                            leading: CircleAvatar(
                              backgroundColor: ReviewPalette.of(context).hrBg,
                              child: Icon(Icons.schedule_outlined, color: ReviewPalette.of(context).hrFg),
                            ),
                            title: Text('${s['subject_name']} — ${s['grade_level']}'),
                            subtitle: Text('$dayLabel • الحصة ${s['period_number']} • ${s['teacher_name']} • ${s['room_name']}'),
                          ),
                        );
                      },
                    ),
    );
  }
}
