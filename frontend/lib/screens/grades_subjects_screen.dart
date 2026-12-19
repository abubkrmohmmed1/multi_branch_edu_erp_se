import 'package:madar_ui/madar_ui.dart';
import 'package:flutter/material.dart';
import '../services/api_client.dart';

class GradesSubjectsScreen extends StatefulWidget {
  final int branchId;
  const GradesSubjectsScreen({super.key, required this.branchId});

  @override
  State<GradesSubjectsScreen> createState() => _GradesSubjectsScreenState();
}

class _GradesSubjectsScreenState extends State<GradesSubjectsScreen> with SingleTickerProviderStateMixin {
  late final TabController _tabCtrl;
  List<Map<String, dynamic>> _grades = [];
  List<Map<String, dynamic>> _courses = [];
  List<Map<String, dynamic>> _teachers = [];
  bool _loading = true;
  String? _error;

  @override
  void initState() {
    super.initState();
    _tabCtrl = TabController(length: 2, vsync: this);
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
      final cat = await ApiClient.instance.fetchAcademicCatalog(branchId: widget.branchId);
      if (mounted) {
        setState(() {
          _grades = List<Map<String, dynamic>>.from(cat['grades'] as List? ?? []);
          _courses = List<Map<String, dynamic>>.from(cat['courses'] as List? ?? []);
          _teachers = List<Map<String, dynamic>>.from(cat['teachers'] as List? ?? []);
        });
      }
    } catch (e) {
      if (mounted) setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _addGradeDialog() async {
    final nameCtrl = TextEditingController();
    String stage = 'الابتدائية';
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('إضافة صف / مرحلة دراسية'),
        content: SingleChildScrollView(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              TextField(controller: nameCtrl, decoration: const InputDecoration(labelText: 'اسم الصف (مثال: الأول الثانوي)')),
              const SizedBox(height: 10),
              DropdownButtonFormField<String>(
                initialValue: stage,
                decoration: const InputDecoration(labelText: 'المرحلة'),
                items: const [
                  DropdownMenuItem(value: 'رياض الأطفال', child: Text('رياض الأطفال')),
                  DropdownMenuItem(value: 'الابتدائية', child: Text('الابتدائية')),
                  DropdownMenuItem(value: 'المتوسطة', child: Text('المتوسطة')),
                  DropdownMenuItem(value: 'الثانوية', child: Text('الثانوية')),
                  DropdownMenuItem(value: 'عام', child: Text('عام')),
                ],
                onChanged: (v) => stage = v ?? stage,
              ),
            ],
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('إلغاء')),
          FilledButton(
            onPressed: () async {
              try {
                await ApiClient.instance.createGrade({
                  'branch_id': widget.branchId,
                  'name': nameCtrl.text.trim(),
                  'stage': stage,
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
            child: const Text('حفظ الصف'),
          ),
        ],
      ),
    );
    nameCtrl.dispose();
    if (ok == true) _load();
  }

  Future<void> _seedDefaults() async {
    try {
      final res = await ApiClient.instance.seedStandardGrades(widget.branchId);
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(res['message']?.toString() ?? 'تمت الإضافة')),
        );
      }
      _load();
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
        );
      }
    }
  }

  Future<void> _addSubjectDialog() async {
    if (_grades.isEmpty) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('أضف صفاً دراسياً واحداً على الأقل أولاً من تبويب الصفوف.')),
      );
      return;
    }

    String selectedGrade = _grades.first['name'].toString();
    final subjectCtrl = TextEditingController();
    String selectedTeacher = _teachers.isNotEmpty ? _teachers.first['full_name'].toString() : '';
    final manualTeacherCtrl = TextEditingController();

    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, setDialogState) => AlertDialog(
          title: const Text('إضافة مادة دراسية'),
          content: SingleChildScrollView(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                DropdownButtonFormField<String>(
                  initialValue: selectedGrade,
                  decoration: const InputDecoration(labelText: 'الصف الدراسي'),
                  items: _grades
                      .map((g) => DropdownMenuItem<String>(
                            value: g['name'].toString(),
                            child: Text('${g['name']} (${g['stage']})'),
                          ))
                      .toList(),
                  onChanged: (v) => setDialogState(() => selectedGrade = v ?? selectedGrade),
                ),
                const SizedBox(height: 10),
                TextField(controller: subjectCtrl, decoration: const InputDecoration(labelText: 'اسم المادة (مثال: الفيزياء)')),
                const SizedBox(height: 10),
                if (_teachers.isNotEmpty)
                  DropdownButtonFormField<String>(
                    initialValue: selectedTeacher,
                    decoration: const InputDecoration(labelText: 'المعلم المسؤول'),
                    items: _teachers
                        .map((t) => DropdownMenuItem<String>(
                              value: t['full_name'].toString(),
                              child: Text('${t['full_name']} (${t['job_title']})'),
                            ))
                        .toList(),
                    onChanged: (v) => setDialogState(() => selectedTeacher = v ?? selectedTeacher),
                  )
                else
                  TextField(
                    controller: manualTeacherCtrl,
                    decoration: const InputDecoration(labelText: 'اسم المعلم (أضف المعلمين من الموارد البشرية ليظهروا بالقائمة)'),
                  ),
              ],
            ),
          ),
          actions: [
            TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('إلغاء')),
            FilledButton(
              onPressed: () async {
                final teacherName = _teachers.isNotEmpty ? selectedTeacher : manualTeacherCtrl.text.trim();
                try {
                  await ApiClient.instance.createSubject({
                    'branch_id': widget.branchId,
                    'grade_level': selectedGrade,
                    'subject_name': subjectCtrl.text.trim(),
                    'teacher_name': teacherName.isEmpty ? 'معلم المادة' : teacherName,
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
              child: const Text('حفظ المادة'),
            ),
          ],
        ),
      ),
    );
    subjectCtrl.dispose();
    manualTeacherCtrl.dispose();
    if (ok == true) _load();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text('إدارة الصفوف والمواد الدراسية'),
        actions: [
          IconButton(
            tooltip: 'إضافة الصفوف القياسية تلقائياً',
            onPressed: _seedDefaults,
            icon: const Icon(Icons.playlist_add_check_outlined),
          ),
        ],
        bottom: TabBar(
          controller: _tabCtrl,
          labelColor: ReviewPalette.of(context).onBar,
          unselectedLabelColor: ReviewPalette.of(context).onBarMuted,
          indicatorColor: ReviewPalette.of(context).onBar,
          tabs: [
            Tab(text: 'الصفوف الدراسية (${_grades.length})'),
            Tab(text: 'المواد المسجلة (${_courses.length})'),
          ],
        ),
      ),
      floatingActionButton: AnimatedBuilder(
        animation: _tabCtrl,
        builder: (context, _) => FloatingActionButton.extended(
          backgroundColor: ReviewPalette.of(context).skyPrimary,
          foregroundColor: ReviewPalette.of(context).onPrimaryAction,
          onPressed: _tabCtrl.index == 0 ? _addGradeDialog : _addSubjectDialog,
          icon: const Icon(Icons.add),
          label: Text(_tabCtrl.index == 0 ? 'إضافة صف' : 'إضافة مادة'),
        ),
      ),
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : _error != null
              ? Center(child: Text(_error!))
              : TabBarView(
                  controller: _tabCtrl,
                  children: [
                    _grades.isEmpty
                        ? Center(
                            child: Padding(
                              padding: const EdgeInsets.all(24),
                              child: Column(
                                mainAxisSize: MainAxisSize.min,
                                children: [
                                  const Text('لا توجد صفوف مسجلة لهذا الفرع بعد.'),
                                  const SizedBox(height: 12),
                                  FilledButton.icon(
                                    onPressed: _seedDefaults,
                                    icon: const Icon(Icons.auto_fix_high_outlined),
                                    label: const Text('إضافة الصفوف القياسية (تمهيدي - ثالث ثانوي)'),
                                  ),
                                ],
                              ),
                            ),
                          )
                        : ListView.separated(
                            padding: const EdgeInsets.all(20),
                            itemCount: _grades.length,
                            separatorBuilder: (_, __) => const SizedBox(height: 10),
                            itemBuilder: (context, i) {
                              final g = _grades[i];
                              final gid = int.tryParse(g['id']?.toString() ?? '');
                              return Card(
                                child: ListTile(
                                  leading: CircleAvatar(
                                    backgroundColor: ReviewPalette.of(context).academicBg,
                                    child: Icon(Icons.class_outlined, color: ReviewPalette.of(context).academicFg),
                                  ),
                                  title: Text(g['name'].toString()),
                                  subtitle: Text('المرحلة: ${g['stage'] ?? 'عام'}'),
                                  trailing: gid != null
                                      ? IconButton(
                                          icon: Icon(Icons.delete_outline, color: ReviewPalette.of(context).error),
                                          onPressed: () async {
                                            await ApiClient.instance.deleteGrade(gid);
                                            _load();
                                          },
                                        )
                                      : null,
                                ),
                              );
                            },
                          ),
                    _courses.isEmpty
                        ? const Center(child: Text('لا توجد مواد مسجلة لهذا الفرع بعد. اضغط إضافة مادة.'))
                        : ListView.separated(
                            padding: const EdgeInsets.all(20),
                            itemCount: _courses.length,
                            separatorBuilder: (_, __) => const SizedBox(height: 10),
                            itemBuilder: (context, i) {
                              final c = _courses[i];
                              return Card(
                                child: ListTile(
                                  leading: CircleAvatar(
                                    backgroundColor: ReviewPalette.of(context).financeBg,
                                    child: Icon(Icons.menu_book_outlined, color: ReviewPalette.of(context).financeFg),
                                  ),
                                  title: Text('${c['subject_name']} — ${c['grade_level']}'),
                                  subtitle: Text('المعلم: ${c['teacher_name']}'),
                                ),
                              );
                            },
                          ),
                  ],
                ),
    );
  }
}
