import 'dart:convert';
import 'package:file_picker/file_picker.dart';
import 'package:flutter/material.dart';
import 'package:madar_ui/madar_ui.dart';
import '../main.dart';
import '../services/api_client.dart';
import '../theme/app_theme.dart';
import '../utils/file_saver.dart';
import '../widgets/ai_quick_reflect_sheet.dart';
import '../widgets/catalog_dialogs.dart';
import '../widgets/interactive_visual_widget.dart';
import 'ai_assistant_screen.dart';

class CoursesScreen extends StatefulWidget {
  final int branchId;
  const CoursesScreen({super.key, required this.branchId});

  @override
  State<CoursesScreen> createState() => _CoursesScreenState();
}

class _CoursesScreenState extends State<CoursesScreen> {
  List<Map<String, dynamic>> _courses = [];
  List<String> _grades = [];
  List<Map<String, dynamic>> _teachers = [];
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
      final list = await ApiClient.instance.fetchCourses(branchId: widget.branchId);
      final cat = await ApiClient.instance.fetchAcademicCatalog(branchId: widget.branchId);
      final grades = List<Map<String, dynamic>>.from(cat['grades'] as List? ?? [])
          .map((g) => g['name'].toString())
          .toList();
      final teachers = List<Map<String, dynamic>>.from(cat['teachers'] as List? ?? []);
      if (mounted) {
        setState(() {
          _courses = list;
          _grades = grades;
          _teachers = teachers;
        });
      }
    } catch (e) {
      if (mounted) setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Color _bgFor(String? token, ReviewPalette palette) => switch (token) {
        'finance' => palette.financeBg,
        'hr' => palette.hrBg,
        'inventory' => palette.inventoryBg,
        _ => palette.academicBg,
      };

  Color _fgFor(String? token, ReviewPalette palette) => switch (token) {
        'finance' => palette.financeFg,
        'hr' => palette.hrFg,
        'inventory' => palette.inventoryFg,
        _ => palette.academicFg,
      };

  Future<void> _showAddCourseDialog() async {
    final subjectCtrl = TextEditingController();
    final teacherCtrl = TextEditingController();
    final descCtrl = TextEditingController();
    String? grade = _grades.isNotEmpty ? _grades.first : null;
    String? selectedTeacher = _teachers.isNotEmpty ? _teachers.first['full_name'].toString() : null;
    String colorToken = 'finance';

    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, setDialogState) => AlertDialog(
          title: const Text('إضافة مادة ومقرر دراسي'),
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
                        items: _grades
                            .map((g) => DropdownMenuItem<String>(value: g, child: Text(g)))
                            .toList(),
                        onChanged: (v) => setDialogState(() => grade = v),
                      ),
                    ),
                    IconButton(
                      tooltip: 'إضافة صف جديد',
                      icon: const Icon(Icons.add_circle_outline, color: AppTheme.skyPrimary),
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
                TextField(controller: subjectCtrl, decoration: const InputDecoration(labelText: 'اسم المادة')),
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
                    onChanged: (v) => setDialogState(() => selectedTeacher = v),
                  )
                else
                  TextField(controller: teacherCtrl, decoration: const InputDecoration(labelText: 'المعلم المسؤول')),
                const SizedBox(height: 10),
                TextField(controller: descCtrl, decoration: const InputDecoration(labelText: 'وصف المقرر')),
                const SizedBox(height: 10),
                DropdownButtonFormField<String>(
                  initialValue: colorToken,
                  decoration: const InputDecoration(labelText: 'لون البطاقة'),
                  items: const [
                    DropdownMenuItem(value: 'finance', child: Text('لبني')),
                    DropdownMenuItem(value: 'academic', child: Text('أخضر زمردي')),
                    DropdownMenuItem(value: 'hr', child: Text('كهرماني')),
                    DropdownMenuItem(value: 'inventory', child: Text('نيلي')),
                  ],
                  onChanged: (v) => colorToken = v ?? 'finance',
                ),
              ],
            ),
          ),
          actions: [
            TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('إلغاء')),
            FilledButton(
              onPressed: () async {
                if (grade == null || grade!.isEmpty) {
                  ScaffoldMessenger.of(ctx).showSnackBar(
                    const SnackBar(content: Text('يرجى اختيار الصف الدراسي أو إضافته.')),
                  );
                  return;
                }
                final teacherName = _teachers.isNotEmpty ? (selectedTeacher ?? '') : teacherCtrl.text.trim();
                try {
                  await ApiClient.instance.createCourse({
                    'branch_id': widget.branchId,
                    'grade_level': grade,
                    'subject_name': subjectCtrl.text.trim(),
                    'teacher_name': teacherName,
                    'description': descCtrl.text.trim(),
                    'color_token': colorToken,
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
    teacherCtrl.dispose();
    descCtrl.dispose();
    if (ok == true) _load();
  }

  Future<void> _showAddLessonDialog(int courseId, String subjectName) async {
    final unitCtrl = TextEditingController(text: 'الوحدة الأولى');
    final titleCtrl = TextEditingController();
    final summaryCtrl = TextEditingController();

    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text('إضافة درس — $subjectName'),
        content: SingleChildScrollView(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              TextField(controller: unitCtrl, decoration: const InputDecoration(labelText: 'الوحدة')),
              const SizedBox(height: 10),
              TextField(controller: titleCtrl, decoration: const InputDecoration(labelText: 'عنوان الدرس')),
              const SizedBox(height: 10),
              TextField(controller: summaryCtrl, decoration: const InputDecoration(labelText: 'ملخص الدرس')),
            ],
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('إلغاء')),
          FilledButton(
            onPressed: () async {
              try {
                await ApiClient.instance.addLesson(courseId, {
                  'unit_name': unitCtrl.text.trim(),
                  'title': titleCtrl.text.trim(),
                  'content_summary': summaryCtrl.text.trim(),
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
            child: const Text('إضافة الدرس'),
          ),
        ],
      ),
    );
    if (ok == true) _load();
  }

  Future<void> _downloadBytesAndNotify(String filename, Future<List<int>> Function() loader) async {
    try {
      final bytes = await loader();
      final saved = await saveBytesFile(filename, bytes);
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text('تم حفظ الملف: $saved')),
        );
      }
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
        );
      }
    }
  }

  Future<void> _downloadVisualAsset(int courseId, Map<String, dynamic> visual) async {
    final visualId = int.parse(visual['id'].toString());
    final kind = visual['kind']?.toString() ?? 'interactive_json';
    final rawTitle = (visual['title']?.toString() ?? 'visual_$visualId').trim();
    final safeTitle = rawTitle.isEmpty ? 'visual_$visualId' : rawTitle;
    if (kind == 'raster') {
      await _downloadBytesAndNotify(
        '${safeTitle}_$visualId.png',
        () => ApiClient.instance.fetchCourseVisualImageBytes(courseId, visualId),
      );
      return;
    }
    final payload = visual['payload'] ?? visual['payload_json'] ?? visual;
    final jsonText = payload is String ? payload : const JsonEncoder.withIndent('  ').convert(payload);
    await _downloadBytesAndNotify(
      '${safeTitle}_$visualId.json',
      () async => utf8.encode(jsonText),
    );
  }

  Future<void> _showSubmissionsDialog(int courseId, int assignmentId, String assignmentTitle) async {
    await showDialog<void>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text('تسليمات الطلاب — $assignmentTitle'),
        content: SizedBox(
          width: 480,
          child: FutureBuilder<List<Map<String, dynamic>>>(
            future: ApiClient.instance.fetchAssignmentSubmissions(courseId, assignmentId),
            builder: (context, snapshot) {
              if (snapshot.connectionState == ConnectionState.waiting) {
                return const SizedBox(height: 120, child: Center(child: CircularProgressIndicator()));
              }
              if (snapshot.hasError) {
                return Text(snapshot.error.toString().replaceFirst('Exception: ', ''));
              }
              final subs = snapshot.data ?? const [];
              if (subs.isEmpty) {
                return const Padding(
                  padding: EdgeInsets.symmetric(vertical: 16),
                  child: Text('لم يقم أي طالب بتسليم هذا الواجب بعد.'),
                );
              }
              return ConstrainedBox(
                constraints: const BoxConstraints(maxHeight: 360),
                child: ListView.separated(
                  shrinkWrap: true,
                  itemCount: subs.length,
                  separatorBuilder: (_, __) => const Divider(height: 1),
                  itemBuilder: (_, idx) {
                    final s = subs[idx];
                    final sid = int.tryParse(s['id'].toString()) ?? 0;
                    final studentName = s['student_name']?.toString() ?? 'طالب';
                    final notes = s['notes']?.toString() ?? '';
                    final fileName = s['file_name']?.toString() ?? '';
                    final hasFile = s['has_file'] == true || fileName.isNotEmpty;
                    final submittedAt = s['submitted_at']?.toString() ?? '';
                    return ListTile(
                      contentPadding: EdgeInsets.zero,
                      title: Text(studentName, style: const TextStyle(fontWeight: FontWeight.w600)),
                      subtitle: Text(
                        '${submittedAt.isNotEmpty ? 'التسليم: $submittedAt' : ''}'
                        '${notes.isNotEmpty ? '\nملاحظات: $notes' : ''}'
                        '${fileName.isNotEmpty ? '\nالملف: $fileName' : ''}',
                      ),
                      trailing: hasFile && sid > 0
                          ? TextButton.icon(
                              onPressed: () => _downloadBytesAndNotify(
                                fileName.isNotEmpty ? fileName : 'submission_$sid',
                                () => ApiClient.instance.downloadSubmissionBytes(courseId, assignmentId, sid),
                              ),
                              icon: const Icon(Icons.download_outlined, size: 18),
                              label: const Text('تنزيل'),
                            )
                          : null,
                    );
                  },
                ),
              );
            },
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx), child: const Text('إغلاق')),
        ],
      ),
    );
  }

  Future<void> _showAddAssignmentDialog(int courseId, String subjectName) async {
    final titleCtrl = TextEditingController();
    final descCtrl = TextEditingController();
    final dueDate = DateTime.now().add(const Duration(days: 5)).toIso8601String().split('T').first;
    String? pickedFileName;
    List<int>? pickedFileBytes;
    bool saving = false;

    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, setDialogState) => AlertDialog(
          title: Text('إضافة واجب — $subjectName'),
          content: SingleChildScrollView(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                TextField(controller: titleCtrl, decoration: const InputDecoration(labelText: 'عنوان الواجب')),
                const SizedBox(height: 10),
                TextField(controller: descCtrl, decoration: const InputDecoration(labelText: 'التعليمات')),
                const SizedBox(height: 12),
                OutlinedButton.icon(
                  onPressed: saving
                      ? null
                      : () async {
                          final file = await FilePicker.pickFile(
                            type: FileType.custom,
                            allowedExtensions: ['pdf', 'png', 'jpg', 'jpeg', 'webp'],
                          );
                          if (file == null) return;
                          final bytes = await file.readAsBytes();
                          if (bytes.isEmpty) return;
                          setDialogState(() {
                            pickedFileName = file.name;
                            pickedFileBytes = bytes;
                          });
                        },
                  icon: const Icon(Icons.attach_file, size: 18),
                  label: const Text('إرفاق ملف (PDF أو صورة — اختياري)'),
                ),
                if (pickedFileName != null && pickedFileBytes != null) ...[
                  const SizedBox(height: 8),
                  Row(
                    children: [
                      Expanded(
                        child: Text(
                          '$pickedFileName (${(pickedFileBytes!.length / 1024).toStringAsFixed(0)} KB)',
                          style: const TextStyle(fontSize: 12),
                          overflow: TextOverflow.ellipsis,
                        ),
                      ),
                      IconButton(
                        tooltip: 'إزالة المرفق',
                        icon: const Icon(Icons.close, size: 18),
                        onPressed: saving
                            ? null
                            : () => setDialogState(() {
                                  pickedFileName = null;
                                  pickedFileBytes = null;
                                }),
                      ),
                    ],
                  ),
                ],
              ],
            ),
          ),
          actions: [
            TextButton(onPressed: saving ? null : () => Navigator.pop(ctx, false), child: const Text('إلغاء')),
            FilledButton(
              onPressed: saving
                  ? null
                  : () async {
                      setDialogState(() => saving = true);
                      try {
                        await ApiClient.instance.addAssignment(
                          courseId,
                          {
                            'title': titleCtrl.text.trim(),
                            'description': descCtrl.text.trim(),
                            'due_date': dueDate,
                            'max_score': 20,
                          },
                          attachmentBase64: pickedFileBytes != null ? base64Encode(pickedFileBytes!) : null,
                          attachmentName: pickedFileName,
                        );
                        if (ctx.mounted) Navigator.pop(ctx, true);
                      } catch (e) {
                        setDialogState(() => saving = false);
                        if (ctx.mounted) {
                          ScaffoldMessenger.of(ctx).showSnackBar(
                            SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
                          );
                        }
                      }
                    },
              child: Text(saving ? 'جارٍ الحفظ...' : 'حفظ الواجب'),
            ),
          ],
        ),
      ),
    );
    if (ok == true) _load();
  }

  Future<void> _uploadPdfForCourse(int courseId, String subjectName) async {
    final file = await FilePicker.pickFile(
      type: FileType.custom,
      allowedExtensions: ['pdf'],
    );
    if (file == null) return;

    final bytes = await file.readAsBytes();
    if (bytes.isEmpty) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(const SnackBar(content: Text('تعذر قراءة بيانات الملف المختار.')));
      }
      return;
    }

    final titleCtrl = TextEditingController(text: file.name.replaceAll(RegExp(r'\.pdf$', caseSensitive: false), ''));
    if (!mounted) return;
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text('رفع كتاب/ملف PDF — $subjectName'),
        content: SingleChildScrollView(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text('الملف المختار: ${file.name} (${(bytes.length / 1024).toStringAsFixed(0)} KB)'),
              const SizedBox(height: 10),
              TextField(controller: titleCtrl, decoration: const InputDecoration(labelText: 'عنوان المذكرة / الكتاب')),
            ],
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('إلغاء')),
          FilledButton(
            onPressed: () async {
              try {
                final res = await ApiClient.instance.uploadCoursePdf(
                  courseId: courseId,
                  title: titleCtrl.text.trim().isEmpty ? file.name : titleCtrl.text.trim(),
                  fileName: file.name,
                  bytes: bytes,
                );
                if (ctx.mounted) Navigator.pop(ctx, true);
                if (mounted) {
                  ScaffoldMessenger.of(context).showSnackBar(
                    SnackBar(content: Text(res['message']?.toString() ?? 'تم رفع الـ PDF')),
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
            child: const Text('رفع للمقرر'),
          ),
        ],
      ),
    );
    if (ok == true) _load();
  }

  @override
  Widget build(BuildContext context) => ReviewTheme(
    preferences: staffUiPreferences, lightTheme: AppTheme.light,
    child: Builder(builder: _buildCourses),
  );

  Widget _buildCourses(BuildContext context) {
    final palette = ReviewPalette.of(context);
    final canAi = ApiClient.instance.hasAddonFeature('ai_assistant') && ApiClient.instance.hasPermission('ai.use');

    return Scaffold(
      appBar: AppBar(title: Text(tr(context, 'المقررات والواجبات', 'Courses and assignments'))),
      floatingActionButton: FloatingActionButton.extended(
        backgroundColor: palette.scheme.primary,
        foregroundColor: palette.scheme.onPrimary,
        onPressed: _showAddCourseDialog,
        icon: const Icon(Icons.menu_book_outlined),
        label: Text(tr(context, 'إضافة مادة', 'Add course')),
      ),
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : _error != null
              ? Center(child: Text(_error!))
              : _courses.isEmpty
                  ? Center(child: Text(tr(context, 'لا توجد مواد مضافة لهذا الفرع بعد.', 'No courses in this branch yet.')))
                  : ListView.separated(
                      padding: const EdgeInsets.all(20),
                      itemCount: _courses.length,
                      separatorBuilder: (_, __) => const SizedBox(height: 12),
                      itemBuilder: (context, i) {
                        final c = _courses[i];
                        final courseId = int.parse(c['id'].toString());
                        final lessons = List<Map<String, dynamic>>.from(c['lessons'] as List? ?? []);
                        final assignments = List<Map<String, dynamic>>.from(c['assignments'] as List? ?? []);
                        final materials = List<Map<String, dynamic>>.from(c['materials'] as List? ?? []);
                        final visualAssets = List<Map<String, dynamic>>.from(c['visual_assets'] as List? ?? []);
                        final token = c['color_token']?.toString();
                        return Container(
                          padding: const EdgeInsets.all(16),
                          decoration: BoxDecoration(
                            color: _bgFor(token, palette),
                            borderRadius: BorderRadius.circular(16),
                            border: Border.all(color: _fgFor(token, palette).withValues(alpha: 0.35)),
                          ),
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Wrap(
                                spacing: 8,
                                runSpacing: 6,
                                crossAxisAlignment: WrapCrossAlignment.center,
                                alignment: WrapAlignment.spaceBetween,
                                children: [
                                  Text(
                                    c['subject_name']?.toString() ?? '',
                                    style: TextStyle(fontSize: 18, fontWeight: FontWeight.w700, color: _fgFor(token, palette)),
                                  ),
                                  TextButton.icon(
                                    onPressed: () => _showAddLessonDialog(courseId, c['subject_name'].toString()),
                                    icon: const Icon(Icons.add, size: 18),
                                    label: Text(tr(context, 'درس', 'Lesson')),
                                  ),
                                  TextButton.icon(
                                    onPressed: () => _uploadPdfForCourse(courseId, c['subject_name'].toString()),
                                    icon: const Icon(Icons.picture_as_pdf_outlined, size: 18),
                                    label: Text(tr(context, 'رفع PDF', 'Upload PDF')),
                                  ),
                                  TextButton.icon(
                                    onPressed: () => _showAddAssignmentDialog(courseId, c['subject_name'].toString()),
                                    icon: const Icon(Icons.assignment_add, size: 18),
                                    label: Text(tr(context, 'واجب', 'Assignment')),
                                  ),
                                  if (canAi) ...[
                                    TextButton.icon(
                                      onPressed: () async {
                                        final applied = await showAiQuickReflectDialog(
                                          context,
                                          branchId: widget.branchId,
                                          actionType: 'divide_lessons',
                                          fixedCourseId: courseId,
                                          initialSourceText: c['description']?.toString(),
                                          titleOverride: 'تقسيم "${c['subject_name']}" بالـ AI',
                                        );
                                        if (applied) _load();
                                      },
                                      icon: const Icon(Icons.account_tree_outlined, size: 18),
                                      label: Text(tr(context, 'تقسيم بالـ AI', 'Split with AI')),
                                    ),
                                    TextButton.icon(
                                      onPressed: () async {
                                        await Navigator.of(context).push(
                                          MaterialPageRoute(
                                            builder: (_) => AiAssistantScreen(
                                              branchId: widget.branchId,
                                              initialCourseId: courseId,
                                            ),
                                          ),
                                        );
                                        _load();
                                      },
                                      icon: const Icon(Icons.auto_awesome_outlined, size: 18),
                                      label: Text(tr(context, 'سجل AI', 'AI history')),
                                    ),
                                  ],
                                ],
                              ),
                              Text('${c['grade_level']} • ${c['teacher_name']}'),
                              if (c['description'] != null) Text(c['description'].toString()),
                              const SizedBox(height: 10),
                              ...materials.map((m) => Card(
                                    child: ListTile(
                                      dense: true,
                                      leading: Icon(Icons.picture_as_pdf_outlined, color: palette.error),
                                      title: Text('PDF: ${m['title']}'),
                                      subtitle: Text('${m['file_name']} (${((num.tryParse(m['file_size'].toString()) ?? 0) / 1024).toStringAsFixed(0)} KB)'),
                                      trailing: Wrap(
                                        spacing: 4,
                                        children: [
                                          TextButton.icon(
                                            onPressed: () => _downloadBytesAndNotify(
                                              m['file_name']?.toString() ?? 'material_${m['id']}.pdf',
                                              () => ApiClient.instance.downloadCourseMaterialBytes(
                                                courseId,
                                                int.parse(m['id'].toString()),
                                              ),
                                            ),
                                            icon: const Icon(Icons.download_outlined, size: 16),
                                            label: Text(tr(context, 'تنزيل', 'Download')),
                                          ),
                                          if (canAi)
                                            TextButton.icon(
                                              onPressed: () async {
                                                await Navigator.of(context).push(
                                                  MaterialPageRoute(
                                                    builder: (_) => AiAssistantScreen(
                                                      branchId: widget.branchId,
                                                      initialCourseId: courseId,
                                                      initialMaterialId: int.parse(m['id'].toString()),
                                                    ),
                                                  ),
                                                );
                                                _load();
                                              },
                                              icon: const Icon(Icons.auto_awesome_outlined, size: 16),
                                              label: Text(tr(context, 'تشغيل AI', 'Open AI tools')),
                                            ),
                                        ],
                                      ),
                                    ),
                                  )),
                              ...visualAssets.map((v) {
                                final visualId = int.tryParse(v['id']?.toString() ?? '');
                                final kind = v['kind']?.toString() ?? 'interactive_json';
                                return Padding(
                                  padding: const EdgeInsets.only(bottom: 10),
                                  child: Column(
                                    crossAxisAlignment: CrossAxisAlignment.stretch,
                                    children: [
                                      Theme(data: AppTheme.light, child: InteractiveVisualWidget.fromAsset(
                                        v,
                                        loadImageBytes: (kind == 'raster' && visualId != null)
                                            ? () => ApiClient.instance.fetchCourseVisualImageBytes(courseId, visualId)
                                            : null,
                                        onExportPng: (filename, bytes) async {
                                          final saved = await saveBytesFile(filename, bytes);
                                          if (!context.mounted) return;
                                          ScaffoldMessenger.of(context).showSnackBar(
                                            SnackBar(content: Text(tr(context, 'تم حفظ الصورة: $saved', 'Saved image: $saved'))),
                                          );
                                        },
                                      )),
                                      if (kind == 'raster')
                                        Align(
                                          alignment: AlignmentDirectional.centerEnd,
                                          child: TextButton.icon(
                                            onPressed: () => _downloadVisualAsset(courseId, v),
                                            icon: const Icon(Icons.download_outlined, size: 16),
                                            label: Text(tr(context, 'تنزيل الصورة', 'Download image')),
                                          ),
                                        ),
                                    ],
                                  ),
                                );
                              }),
                              ...lessons.map((l) {
                                    final lid = int.parse(l['id'].toString());
                                    final hasAiSum = (l['ai_summary']?.toString() ?? '').isNotEmpty;
                                    return Card(
                                      child: ListTile(
                                        dense: true,
                                        leading: Icon(Icons.play_lesson_outlined, color: _fgFor(token, palette)),
                                        title: Text(l['title']?.toString() ?? ''),
                                        subtitle: Text(
                                          '${l['unit_name'] ?? ''}${hasAiSum ? tr(context, ' • ملخص ذكي معتمد ✅', ' • Approved AI summary') : ''}',
                                        ),
                                        trailing: canAi
                                            ? Wrap(
                                                spacing: 2,
                                                children: [
                                                  IconButton(
                                                    tooltip: tr(context, 'تلخيص الدرس بالـ AI وحفظه للطالب', 'Summarize lesson for students'),
                                                    icon: Icon(Icons.summarize_outlined, size: 18, color: palette.skyPrimary),
                                                    onPressed: () async {
                                                      final ok = await showAiQuickReflectDialog(
                                                        context,
                                                        branchId: widget.branchId,
                                                        actionType: 'lesson_summary',
                                                        fixedCourseId: courseId,
                                                        fixedLessonId: lid,
                                                        initialSourceText: '${l['title']}: ${l['content_summary'] ?? ''}',
                                                      );
                                                      if (ok) _load();
                                                    },
                                                  ),
                                                  IconButton(
                                                    tooltip: tr(context, 'توليد بطاقات مذاكرة لهذا الدرس بالـ AI', 'Generate study cards'),
                                                    icon: Icon(Icons.style_outlined, size: 18, color: palette.academicFg),
                                                    onPressed: () async {
                                                      final ok = await showAiQuickReflectDialog(
                                                        context,
                                                        branchId: widget.branchId,
                                                        actionType: 'flashcards',
                                                        fixedCourseId: courseId,
                                                        fixedLessonId: lid,
                                                        initialSourceText: '${l['title']}: ${l['content_summary'] ?? ''}',
                                                      );
                                                      if (ok) _load();
                                                    },
                                                  ),
                                                ],
                                              )
                                            : null,
                                      ),
                                    );
                                  }),
                              ...assignments.map((a) {
                                    final aid = int.parse(a['id'].toString());
                                    final hasAttachment = a['has_attachment'] == true;
                                    final attachmentName = a['attachment_name']?.toString() ?? 'assignment_$aid';
                                    final subCount = a['submission_count'] ?? 0;
                                    return ActionCard(
                                      icon: Icon(Icons.assignment_outlined, color: palette.hrFg),
                                      title: Text(tr(context, 'واجب: ${a['title']}', 'Assignment: ${a['title']}')),
                                      details: [
                                        if (a['due_date'] != null)
                                          Text(tr(context, 'التسليم: ${a['due_date']}', 'Due: ${a['due_date']}')),
                                        if (hasAttachment) LtrLabel(attachmentName),
                                      ],
                                      actions: [
                                        if (hasAttachment)
                                          TextButton.icon(
                                            onPressed: () => _downloadBytesAndNotify(attachmentName,
                                              () => ApiClient.instance.downloadAssignmentAttachmentBytes(courseId, aid)),
                                            icon: const Icon(Icons.download_outlined, size: 16),
                                            label: Text(tr(context, 'المرفق', 'Attachment')),
                                          ),
                                        TextButton.icon(
                                          onPressed: () => _showSubmissionsDialog(courseId, aid, a['title']?.toString() ?? ''),
                                          icon: const Icon(Icons.assignment_turned_in_outlined, size: 16),
                                          label: Text(tr(context, 'تسليمات الطلاب ($subCount)', 'Submissions ($subCount)')),
                                        ),
                                      ],
                                    );
                                  }),
                            ],
                          ),
                        );
                      },
                    ),
    );
  }
}
