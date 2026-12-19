import 'package:madar_ui/madar_ui.dart';
import 'package:flutter/material.dart';
import '../services/api_client.dart';
import '../utils/file_saver.dart';
import '../widgets/ai_quick_reflect_sheet.dart';
import '../widgets/institution_logo.dart';

class ExamPaperBuilderScreen extends StatefulWidget {
  final int examId;
  final String examTitle;
  const ExamPaperBuilderScreen({super.key, required this.examId, required this.examTitle});

  @override
  State<ExamPaperBuilderScreen> createState() => _ExamPaperBuilderScreenState();
}

class _ExamPaperBuilderScreenState extends State<ExamPaperBuilderScreen> {
  Map<String, dynamic>? _exam;
  Map<String, dynamic>? _institution;
  List<Map<String, dynamic>> _questions = [];
  bool _loading = true;
  String? _error;

  bool get _canEdit => ApiClient.instance.hasPermission('exams.manage');

  final Map<String, String> _templateLabels = const {
    'mcq': 'اختيار من متعدد',
    'true_false': 'صح أم خطأ',
    'short_answer': 'أكمل / إجابة قصيرة',
    'essay': 'مقالي / مسألة',
    'matching': 'صل العمودين',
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
      final data = await ApiClient.instance.fetchExamQuestions(widget.examId);
      if (mounted) {
        setState(() {
          _exam = Map<String, dynamic>.from(data['exam'] as Map? ?? {});
          _institution = Map<String, dynamic>.from(data['institution'] as Map? ?? {});
          _questions = List<Map<String, dynamic>>.from(data['questions'] as List? ?? []);
        });
      }
    } catch (e) {
      if (mounted) setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _toggleExamOfficePrint(bool allow) async {
    try {
      final res = await ApiClient.instance.toggleExamPrintAccess(widget.examId, allow);
      if (mounted) {
        setState(() => _exam = {...?_exam, 'allow_exam_office_print': allow});
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(res['message']?.toString() ?? 'تم التحديث')),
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

  Future<void> _downloadPaper({bool includeAnswers = false}) async {
    try {
      final res = await ApiClient.instance.fetchExamPaper(widget.examId, includeAnswers: includeAnswers);
      final filename = res['filename']?.toString() ?? 'exam-${widget.examId}.html';
      final html = res['html']?.toString() ?? '';
      final msg = await saveHtmlExamFile(filename, html);
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(msg)));
      }
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
        );
      }
    }
  }

  Future<void> _importFromBankDialog() async {
    final branchId = int.tryParse(_exam?['branch_id']?.toString() ?? '') ?? ApiClient.instance.activeBranchId ?? 1;
    List<Map<String, dynamic>> bank = [];
    try {
      bank = await ApiClient.instance.fetchQuestions(branchId: branchId);
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
        );
      }
      return;
    }

    if (!mounted) return;
    if (bank.isEmpty) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('لا توجد أسئلة في بنك الأسئلة لهذا الفرع بعد.')),
      );
      return;
    }

    final selected = <int>{};
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, setDialogState) => AlertDialog(
          title: const Text('استيراد أسئلة من بنك الأسئلة'),
          content: SizedBox(
            width: 480,
            height: 360,
            child: ListView.builder(
              itemCount: bank.length,
              itemBuilder: (_, i) {
                final q = bank[i];
                final qid = int.parse(q['id'].toString());
                return CheckboxListTile(
                  value: selected.contains(qid),
                  title: Text(q['question_text']?.toString() ?? '', maxLines: 2, overflow: TextOverflow.ellipsis),
                  subtitle: Text('${q['subject_name']} • ${q['grade_level']}'),
                  onChanged: (v) => setDialogState(() {
                    if (v == true) {
                      selected.add(qid);
                    } else {
                      selected.remove(qid);
                    }
                  }),
                );
              },
            ),
          ),
          actions: [
            TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('إلغاء')),
            FilledButton(
              onPressed: selected.isEmpty
                  ? null
                  : () async {
                      try {
                        final res = await ApiClient.instance.importQuestionsFromBank(widget.examId, selected.toList());
                        if (ctx.mounted) {
                          ScaffoldMessenger.of(ctx).showSnackBar(
                            SnackBar(content: Text(res['message']?.toString() ?? 'تم الاستيراد')),
                          );
                          Navigator.pop(ctx, true);
                        }
                      } catch (e) {
                        if (ctx.mounted) {
                          ScaffoldMessenger.of(ctx).showSnackBar(
                            SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
                          );
                        }
                      }
                    },
              child: Text('استيراد المحدد (${selected.length})'),
            ),
          ],
        ),
      ),
    );
    if (ok == true) _load();
  }

  Future<void> _showAddQuestionDialog() async {
    String selectedType = 'mcq';
    final sectionCtrl = TextEditingController(text: 'السؤال الأول: اختر الإجابة الصحيحة');
    final textCtrl = TextEditingController();
    final marksCtrl = TextEditingController(text: '2');
    final answerCtrl = TextEditingController();
    final optCtrls = List.generate(4, (_) => TextEditingController());
    final pairLeftCtrls = List.generate(3, (_) => TextEditingController());
    final pairRightCtrls = List.generate(3, (_) => TextEditingController());
    int linesCount = 3;

    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, setDialogState) => AlertDialog(
          title: const Text('إضافة سؤال باستخدام القوالب الجاهزة'),
          content: SizedBox(
            width: 480,
            child: SingleChildScrollView(
              child: Column(
                mainAxisSize: MainAxisSize.min,
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  const Text('اختر قالب نوع السؤال:', style: TextStyle(fontWeight: FontWeight.w600)),
                  const SizedBox(height: 8),
                  Wrap(
                    spacing: 6,
                    runSpacing: 6,
                    children: _templateLabels.entries.map((e) {
                      return ChoiceChip(
                        label: Text(e.value),
                        selected: selectedType == e.key,
                        onSelected: (_) {
                          setDialogState(() {
                            selectedType = e.key;
                            sectionCtrl.text = switch (e.key) {
                              'mcq' => 'السؤال الأول: اختر الإجابة الصحيحة',
                              'true_false' => 'السؤال الثاني: ضع علامة (✓) أو (✕)',
                              'short_answer' => 'السؤال الثالث: أكمل العبارات التالية',
                              'essay' => 'السؤال الرابع: أجب عن الأسئلة الآتية',
                              'matching' => 'السؤال الخامس: صل العمود (أ) بما يناسبه من (ب)',
                              _ => '',
                            };
                          });
                        },
                      );
                    }).toList(),
                  ),
                  const SizedBox(height: 12),
                  TextField(controller: sectionCtrl, decoration: const InputDecoration(labelText: 'عنوان القسم / الترويسة الفرعية')),
                  const SizedBox(height: 10),
                  TextField(
                    controller: textCtrl,
                    maxLines: 3,
                    decoration: const InputDecoration(labelText: 'نص السؤال'),
                  ),
                  const SizedBox(height: 10),
                  TextField(
                    controller: marksCtrl,
                    keyboardType: TextInputType.number,
                    decoration: const InputDecoration(labelText: 'الدرجة'),
                  ),
                  if (selectedType == 'mcq') ...[
                    const SizedBox(height: 12),
                    const Text('الخيارات:', style: TextStyle(fontWeight: FontWeight.w600)),
                    for (int i = 0; i < 4; i++) ...[
                      const SizedBox(height: 6),
                      TextField(controller: optCtrls[i], decoration: InputDecoration(labelText: 'الخيار ${i + 1}')),
                    ],
                  ],
                  if (selectedType == 'matching') ...[
                    const SizedBox(height: 12),
                    const Text('أزواج التوصيل:', style: TextStyle(fontWeight: FontWeight.w600)),
                    for (int i = 0; i < 3; i++) ...[
                      const SizedBox(height: 6),
                      Row(
                        children: [
                          Expanded(child: TextField(controller: pairLeftCtrls[i], decoration: InputDecoration(labelText: 'العمود أ (${i + 1})'))),
                          const SizedBox(width: 8),
                          Expanded(child: TextField(controller: pairRightCtrls[i], decoration: InputDecoration(labelText: 'العمود ب (${i + 1})'))),
                        ],
                      ),
                    ],
                  ],
                  if (selectedType == 'essay' || selectedType == 'short_answer') ...[
                    const SizedBox(height: 10),
                    DropdownButtonFormField<int>(
                      initialValue: linesCount,
                      decoration: const InputDecoration(labelText: 'عدد سطور الإجابة في الورقة'),
                      items: const [1, 2, 3, 4, 5, 6, 8]
                          .map((n) => DropdownMenuItem(value: n, child: Text('$n سطور')))
                          .toList(),
                      onChanged: (v) => linesCount = v ?? 3,
                    ),
                  ],
                  const SizedBox(height: 10),
                  TextField(
                    controller: answerCtrl,
                    decoration: const InputDecoration(labelText: 'الإجابة النموذجية (اختياري للمعلم)'),
                  ),
                ],
              ),
            ),
          ),
          actions: [
            TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('إلغاء')),
            FilledButton(
              onPressed: () async {
                List<dynamic>? options;
                if (selectedType == 'mcq') {
                  options = optCtrls.map((c) => c.text.trim()).where((s) => s.isNotEmpty).toList();
                } else if (selectedType == 'matching') {
                  options = List.generate(3, (i) {
                    final l = pairLeftCtrls[i].text.trim();
                    final r = pairRightCtrls[i].text.trim();
                    return l.isEmpty && r.isEmpty ? null : {'left': l, 'right': r};
                  }).whereType<Map<String, String>>().toList();
                }
                try {
                  await ApiClient.instance.addExamQuestion(widget.examId, {
                    'question_type': selectedType,
                    'section_title': sectionCtrl.text.trim(),
                    'question_text': textCtrl.text.trim(),
                    'marks': double.tryParse(marksCtrl.text) ?? 2,
                    'lines_count': linesCount,
                    if (options != null && options.isNotEmpty) 'options': options,
                    if (answerCtrl.text.trim().isNotEmpty) 'correct_answer': answerCtrl.text.trim(),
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
              child: const Text('إضافة للورقة'),
            ),
          ],
        ),
      ),
    );
    if (ok == true) _load();
  }

  Future<void> _deleteQuestion(int questionId) async {
    try {
      await ApiClient.instance.deleteExamQuestion(widget.examId, questionId);
      _load();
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
    final allowPrint = _exam?['allow_exam_office_print'] == true || _exam?['allow_exam_office_print'] == 1;
    final logoUrl = _institution?['logo_url']?.toString() ?? '';

    return Scaffold(
      appBar: AppBar(
        title: Text('ورقة الامتحان — ${widget.examTitle}'),
        actions: [
          IconButton(
            tooltip: 'حفظ / تحميل للطباعة',
            onPressed: _loading || _error != null ? null : () => _downloadPaper(includeAnswers: false),
            icon: const Icon(Icons.download_outlined),
          ),
          if (_canEdit)
            IconButton(
              tooltip: 'تحميل نسخة نموذج الإجابة',
              onPressed: _loading || _error != null ? null : () => _downloadPaper(includeAnswers: true),
              icon: const Icon(Icons.fact_check_outlined),
            ),
        ],
      ),
      floatingActionButton: _canEdit
          ? FloatingActionButton.extended(
              backgroundColor: ReviewPalette.of(context).skyPrimary,
              foregroundColor: ReviewPalette.of(context).onPrimaryAction,
              onPressed: _showAddQuestionDialog,
              icon: const Icon(Icons.add),
              label: const Text('إضافة سؤال من القالب'),
            )
          : null,
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : _error != null
              ? Center(
                  child: Padding(
                    padding: const EdgeInsets.all(24),
                    child: Column(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        Icon(Icons.lock_outline, size: 42, color: ReviewPalette.of(context).error),
                        const SizedBox(height: 12),
                        Text(_error!, textAlign: TextAlign.center, style: TextStyle(color: ReviewPalette.of(context).error)),
                      ],
                    ),
                  ),
                )
              : ListView(
                  padding: const EdgeInsets.all(20),
                  children: [
                    // School Official Exam Header Preview
                    Card(
                      child: Padding(
                        padding: const EdgeInsets.all(16),
                        child: Column(
                          children: [
                            InstitutionLogo(logoUrl: logoUrl, size: 54),
                            const SizedBox(height: 6),
                            Text(
                              _institution?['name']?.toString() ?? 'المؤسسة التعليمية',
                              style: Theme.of(context).textTheme.titleLarge,
                            ),
                            if ((_institution?['exam_header_subtitle']?.toString() ?? '').isNotEmpty)
                              Text(_institution!['exam_header_subtitle'].toString()),
                            const Divider(height: 20),
                            Wrap(
                              spacing: 16,
                              runSpacing: 6,
                              alignment: WrapAlignment.center,
                              children: [
                                Text('الفرع: ${_exam?['branch_name'] ?? ''}'),
                                Text('المادة: ${_exam?['subject_name'] ?? 'عامة'}'),
                                Text('الصف: ${_exam?['grade_level'] ?? ''}'),
                                Text('الزمن: ${_exam?['duration_minutes'] ?? 90} دقيقة'),
                                Text('الدرجة الكلية: ${_exam?['max_score'] ?? 100}'),
                              ],
                            ),
                            const SizedBox(height: 10),
                            Container(
                              width: double.infinity,
                              padding: const EdgeInsets.all(8),
                              decoration: BoxDecoration(
                                color: ReviewPalette.of(context).academicBg,
                                borderRadius: BorderRadius.circular(8),
                              ),
                              child: const Text(
                                'خانات الطالب: الاسم الرباعي [ .................... ] • الرقم الأكاديمي [ ........ ] • الصف [ ........ ]',
                                textAlign: TextAlign.center,
                                style: TextStyle(fontSize: 12),
                              ),
                            ),
                          ],
                        ),
                      ),
                    ),
                    const SizedBox(height: 12),

                    // Teacher Print-Lock Control for Exam Office
                    if (_canEdit)
                      Card(
                        child: SwitchListTile(
                          title: const Text('تمكين مكتب الامتحانات من الطباعة والحفظ'),
                          subtitle: Text(
                            allowPrint
                                ? 'مسموح: يستطيع مكتب الامتحانات الآن طباعة وتحميل ورقة الامتحان.'
                                : 'مغلق: تبقى الورقة مسودة لدى المعلم ولا يمكن لمكتب الامتحانات طباعتها.',
                          ),
                          value: allowPrint,
                          activeThumbColor: ReviewPalette.of(context).skyPrimary,
                          onChanged: _toggleExamOfficePrint,
                        ),
                      ),
                    const SizedBox(height: 12),

                    Wrap(
                      spacing: 8,
                      runSpacing: 8,
                      alignment: WrapAlignment.spaceBetween,
                      crossAxisAlignment: WrapCrossAlignment.center,
                      children: [
                        Text('أسئلة الورقة (${_questions.length})', style: Theme.of(context).textTheme.titleMedium),
                        Wrap(
                          spacing: 8,
                          runSpacing: 8,
                          children: [
                            if (_canEdit && ApiClient.instance.hasAddonFeature('ai_assistant') && ApiClient.instance.hasPermission('ai.use'))
                              FilledButton.tonalIcon(
                                onPressed: () async {
                                  final bid = int.tryParse(_exam?['branch_id']?.toString() ?? '') ?? ApiClient.instance.activeBranchId ?? 1;
                                  final ok = await showAiQuickReflectDialog(
                                    context,
                                    branchId: bid,
                                    actionType: 'exam_questions',
                                    targetExamId: widget.examId,
                                    titleOverride: 'توليد أسئلة بالـ AI لـ ${widget.examTitle}',
                                  );
                                  if (ok) _load();
                                },
                                icon: const Icon(Icons.auto_awesome_outlined, size: 18),
                                label: const Text('توليد أسئلة بالـ AI'),
                              ),
                            if (_canEdit && ApiClient.instance.hasAddonFeature('question_bank') && ApiClient.instance.hasPermission('questions.manage'))
                              OutlinedButton.icon(
                                onPressed: _importFromBankDialog,
                                icon: const Icon(Icons.quiz_outlined, size: 18),
                                label: const Text('استيراد من البنك'),
                              ),
                            FilledButton.icon(
                              onPressed: () => _downloadPaper(includeAnswers: false),
                              icon: const Icon(Icons.print_outlined, size: 18),
                              label: const Text('حفظ / طباعة الورقة'),
                            ),
                          ],
                        ),
                      ],
                    ),
                    const SizedBox(height: 10),
                    if (_questions.isEmpty)
                      const Card(
                        child: Padding(
                          padding: EdgeInsets.all(20),
                          child: Text('لا توجد أسئلة مضافة بعد. اختر "إضافة سؤال من القالب" للبدء.'),
                        ),
                      )
                    else
                      ...List.generate(_questions.length, (i) {
                        final q = _questions[i];
                        final type = q['question_type']?.toString() ?? 'essay';
                        final opts = (q['options'] is List) ? (q['options'] as List) : const [];
                        return Card(
                          child: Padding(
                            padding: const EdgeInsets.all(14),
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                if ((q['section_title']?.toString() ?? '').isNotEmpty)
                                  Padding(
                                    padding: const EdgeInsets.only(bottom: 4),
                                    child: Text(
                                      q['section_title'].toString(),
                                      style: TextStyle(color: ReviewPalette.of(context).skyPrimary, fontWeight: FontWeight.w600, fontSize: 12),
                                    ),
                                  ),
                                Row(
                                  crossAxisAlignment: CrossAxisAlignment.start,
                                  children: [
                                    Expanded(
                                      child: Text(
                                        'س${i + 1}: ${q['question_text']}',
                                        style: const TextStyle(fontWeight: FontWeight.w600),
                                      ),
                                    ),
                                    Chip(label: Text('${_templateLabels[type] ?? type} • ${q['marks']} د')),
                                    if (_canEdit)
                                      IconButton(
                                        icon: Icon(Icons.delete_outline, color: ReviewPalette.of(context).error),
                                        onPressed: () => _deleteQuestion(int.parse(q['id'].toString())),
                                      ),
                                  ],
                                ),
                                if (type == 'mcq' && opts.isNotEmpty)
                                  Padding(
                                    padding: const EdgeInsets.only(top: 6),
                                    child: Wrap(
                                      spacing: 12,
                                      children: opts.map((o) => Text('• $o')).toList(),
                                    ),
                                  ),
                                if (type == 'true_false') const Text('( ✓ ) صح    /    ( ✕ ) خطأ'),
                              ],
                            ),
                          ),
                        );
                      }),
                  ],
                ),
    );
  }
}
