import 'package:madar_ui/madar_ui.dart';
import 'package:flutter/material.dart';
import '../services/api_client.dart';
import '../widgets/ai_quick_reflect_sheet.dart';
import '../widgets/catalog_dialogs.dart';

class QuestionBankScreen extends StatefulWidget {
  final int branchId;
  const QuestionBankScreen({super.key, required this.branchId});

  @override
  State<QuestionBankScreen> createState() => _QuestionBankScreenState();
}

class _QuestionBankScreenState extends State<QuestionBankScreen> {
  List<Map<String, dynamic>> _questions = [];
  List<String> _grades = [];
  List<String> _subjects = [];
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
      final list = await ApiClient.instance.fetchQuestions(branchId: widget.branchId);
      final cat = await ApiClient.instance.fetchAcademicCatalog(branchId: widget.branchId);
      final grades = List<Map<String, dynamic>>.from(cat['grades'] as List? ?? [])
          .map((g) => g['name'].toString())
          .toList();
      final subjects = List<String>.from(cat['subjects'] as List? ?? []);
      final teachers = List<Map<String, dynamic>>.from(cat['teachers'] as List? ?? []);
      if (mounted) {
        setState(() {
          _questions = list;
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
    final manualSubjectCtrl = TextEditingController();
    final textCtrl = TextEditingController();
    final answerCtrl = TextEditingController();
    String? grade = _grades.isNotEmpty ? _grades.first : null;
    String? subject = _subjects.isNotEmpty ? _subjects.first : null;
    String difficulty = 'medium';

    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, setDialogState) => AlertDialog(
          title: const Text('إضافة سؤال لبنك الأسئلة'),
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
                TextField(controller: textCtrl, maxLines: 2, decoration: const InputDecoration(labelText: 'نص السؤال')),
                const SizedBox(height: 10),
                DropdownButtonFormField<String>(
                  initialValue: difficulty,
                  decoration: const InputDecoration(labelText: 'الصعوبة'),
                  items: const [
                    DropdownMenuItem(value: 'easy', child: Text('سهل')),
                    DropdownMenuItem(value: 'medium', child: Text('متوسط')),
                    DropdownMenuItem(value: 'hard', child: Text('متقدم')),
                  ],
                  onChanged: (v) => difficulty = v ?? 'medium',
                ),
                const SizedBox(height: 10),
                TextField(controller: answerCtrl, decoration: const InputDecoration(labelText: 'الإجابة النموذجية')),
              ],
            ),
          ),
          actions: [
            TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('إلغاء')),
            FilledButton(
              onPressed: () async {
                final sub = _subjects.isNotEmpty ? (subject ?? '') : manualSubjectCtrl.text.trim();
                if (grade == null || sub.isEmpty) {
                  ScaffoldMessenger.of(ctx).showSnackBar(
                    const SnackBar(content: Text('يرجى اختيار الصف والمادة.')),
                  );
                  return;
                }
                try {
                  await ApiClient.instance.createQuestion({
                    'branch_id': widget.branchId,
                    'grade_level': grade,
                    'subject_name': sub,
                    'question_text': textCtrl.text.trim(),
                    'question_type': 'mcq',
                    'difficulty': difficulty,
                    'answer_key': answerCtrl.text.trim(),
                  });
                  if (ctx.mounted) Navigator.pop(ctx, true);
                } catch (e) {
                  if (ctx.mounted) ScaffoldMessenger.of(ctx).showSnackBar(SnackBar(content: Text(e.toString())));
                }
              },
              child: const Text('حفظ السؤال'),
            ),
          ],
        ),
      ),
    );
    manualSubjectCtrl.dispose();
    textCtrl.dispose();
    answerCtrl.dispose();
    if (ok == true) _load();
  }

  @override
  Widget build(BuildContext context) {
    final canAi = ApiClient.instance.hasAddonFeature('ai_assistant') && ApiClient.instance.hasPermission('ai.use');

    return Scaffold(
      appBar: AppBar(
        title: const Text('بنك الأسئلة'),
        actions: [
          if (canAi)
            TextButton.icon(
              style: TextButton.styleFrom(foregroundColor: ReviewPalette.of(context).onBar),
              onPressed: () async {
                final ok = await showAiQuickReflectDialog(
                  context,
                  branchId: widget.branchId,
                  actionType: 'exam_questions',
                  titleOverride: 'توليد أسئلة بالـ AI وحفظها في بنك الأسئلة',
                );
                if (ok) _load();
              },
              icon: const Icon(Icons.auto_awesome_outlined, size: 18),
              label: const Text('توليد بالـ AI'),
            ),
        ],
      ),
      floatingActionButton: FloatingActionButton.extended(
        backgroundColor: ReviewPalette.of(context).skyPrimary,
        foregroundColor: ReviewPalette.of(context).onPrimaryAction,
        onPressed: _showAddDialog,
        icon: const Icon(Icons.quiz_outlined),
        label: const Text('إضافة سؤال'),
      ),
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : _error != null
              ? Center(child: Text(_error!))
              : _questions.isEmpty
                  ? const Center(child: Text('لا توجد أسئلة مضافة في بنك الأسئلة بعد.'))
                  : ListView.separated(
                      padding: const EdgeInsets.all(20),
                      itemCount: _questions.length,
                      separatorBuilder: (_, __) => const SizedBox(height: 12),
                      itemBuilder: (context, i) {
                        final q = _questions[i];
                        return Card(
                          child: ListTile(
                            leading: CircleAvatar(
                              backgroundColor: ReviewPalette.of(context).inventoryBg,
                              child: Icon(Icons.quiz_outlined, color: ReviewPalette.of(context).inventoryFg),
                            ),
                            title: Text(q['question_text']?.toString() ?? ''),
                            subtitle: Text('${q['subject_name']} • ${q['grade_level']} • الإجابة: ${q['answer_key'] ?? '-'}'),
                            trailing: Chip(label: Text(q['difficulty']?.toString() ?? 'medium')),
                          ),
                        );
                      },
                    ),
    );
  }
}
