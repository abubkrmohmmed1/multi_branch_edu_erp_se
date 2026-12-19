import 'dart:async';
import 'package:madar_ui/madar_ui.dart';
import 'package:flutter/material.dart';
import '../services/api_client.dart';
import '../widgets/interactive_visual_widget.dart';

class AiAssistantScreen extends StatefulWidget {
  final int branchId;
  final int? initialCourseId;
  final int? initialMaterialId;
  const AiAssistantScreen({super.key, required this.branchId, this.initialCourseId, this.initialMaterialId});

  @override
  State<AiAssistantScreen> createState() => _AiAssistantScreenState();
}

class _AiAssistantScreenState extends State<AiAssistantScreen> {
  List<Map<String, dynamic>> _courses = [];
  List<Map<String, dynamic>> _exams = [];
  List<Map<String, dynamic>> _generations = [];
  Map<String, dynamic> _quota = {};
  int? _selectedCourseId;
  int? _selectedLessonId;
  int? _selectedMaterialId;
  String _actionType = 'lesson_summary';
  int _questionCount = 5;
  final _sourceCtrl = TextEditingController();
  final _pageFromCtrl = TextEditingController();
  final _pageToCtrl = TextEditingController();
  bool _loading = true;
  bool _submitting = false;
  String? _error;

  Map<String, String> get _actionLabels {
    final map = <String, String>{
      'divide_lessons': 'تقسيم المقرر إلى وحدات ودروس',
      'lesson_summary': 'تلخيص درس في نقاط منظمة',
      'flashcards': 'توليد بطاقات مذاكرة (سؤال / جواب)',
      'exam_questions': 'اقتراح أسئلة امتحان من المقرر / PDF',
    };
    if (ApiClient.instance.hasAddonFeature('ai_visual_studio')) {
      map['visual_diagram'] = 'مخطط تفاعلي ذكي';
      map['visual_illustration'] = 'رسم توضيحي ذكي';
    }
    return map;
  }

  @override
  void initState() {
    super.initState();
    _selectedCourseId = widget.initialCourseId;
    _selectedMaterialId = widget.initialMaterialId;
    _load();
  }

  @override
  void dispose() {
    _sourceCtrl.dispose();
    _pageFromCtrl.dispose();
    _pageToCtrl.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final courses = await ApiClient.instance.fetchCourses(branchId: widget.branchId);
      final exams = await ApiClient.instance.fetchExams(branchId: widget.branchId);
      _selectedCourseId ??= courses.isNotEmpty ? int.parse(courses.first['id'].toString()) : null;
      final aiData = await ApiClient.instance.fetchAiGenerations(courseId: _selectedCourseId);
      if (mounted) {
        setState(() {
          _courses = courses;
          _exams = exams;
          _generations = List<Map<String, dynamic>>.from(aiData['data'] as List? ?? []);
          _quota = Map<String, dynamic>.from(aiData['quota'] as Map? ?? {});
        });
      }
    } catch (e) {
      if (mounted) setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Map<String, dynamic>? get _currentCourse {
    final c = _courses.where((e) => int.tryParse(e['id'].toString()) == _selectedCourseId).toList();
    return c.isEmpty ? null : c.first;
  }

  List<Map<String, dynamic>> get _currentLessons =>
      List<Map<String, dynamic>>.from(_currentCourse?['lessons'] as List? ?? []);

  List<Map<String, dynamic>> get _currentMaterials =>
      List<Map<String, dynamic>>.from(_currentCourse?['materials'] as List? ?? []);

  Future<void> _generate() async {
    if (_selectedCourseId == null) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('أضف مادة دراسية أولاً لاستخدام المساعد الذكي.')),
      );
      return;
    }
    if (_selectedMaterialId == null && _sourceCtrl.text.trim().length < 20) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('اختر ملف PDF مرفوعاً للمادة أو أدخل نص الدرس (20 حرفاً على الأقل).')),
      );
      return;
    }

    setState(() => _submitting = true);
    final pageFrom = _selectedMaterialId != null ? int.tryParse(_pageFromCtrl.text.trim()) : null;
    final pageTo = _selectedMaterialId != null ? int.tryParse(_pageToCtrl.text.trim()) : null;
    final supportsLesson = _actionType == 'lesson_summary' ||
        _actionType == 'visual_diagram' ||
        _actionType == 'visual_illustration';
    try {
      final res = await ApiClient.instance.requestAiGeneration(
        courseId: _selectedCourseId!,
        lessonId: supportsLesson ? _selectedLessonId : null,
        materialId: _selectedMaterialId,
        actionType: _actionType,
        sourceText: _sourceCtrl.text.trim(),
        questionCount: _questionCount,
        pageFrom: pageFrom,
        pageTo: pageTo,
      );

      final gen = Map<String, dynamic>.from(res['generation'] as Map? ?? {});
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(res['message']?.toString() ?? 'تمت المعالجة')),
        );
      }

      if (gen['status'] == 'pending' || gen['status'] == 'processing') {
        final id = int.parse(gen['id'].toString());
        for (int attempt = 0; attempt < 30; attempt++) {
          await Future.delayed(const Duration(seconds: 2));
          if (!mounted) return;
          final poll = await ApiClient.instance.fetchAiGeneration(id);
          final status = poll['generation']?['status']?.toString();
          if (status != 'pending' && status != 'processing') break;
        }
      }
      if (!mounted) return;
      await _load();
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
        );
      }
    } finally {
      if (mounted) setState(() => _submitting = false);
    }
  }

  Future<void> _approve(Map<String, dynamic> gen) async {
    int? examId;
    bool saveToBank = false;
    int? lessonId;

    if (gen['action_type'] == 'exam_questions') {
      final choice = await showDialog<Map<String, dynamic>>(
        context: context,
        builder: (ctx) => SimpleDialog(
          title: const Text('أين تود حفظ وعكس الأسئلة المعتمدة؟'),
          children: [
            SimpleDialogOption(
              onPressed: () => Navigator.pop(ctx, {'examId': null, 'saveToBank': true}),
              child: const Text('حفظها في بنك الأسئلة العام فقط'),
            ),
            ..._exams.expand((e) {
              final eid = int.parse(e['id'].toString());
              return [
                SimpleDialogOption(
                  onPressed: () => Navigator.pop(ctx, {'examId': eid, 'saveToBank': false}),
                  child: Text('إضافتها لامتحان: ${e['title']}'),
                ),
                SimpleDialogOption(
                  onPressed: () => Navigator.pop(ctx, {'examId': eid, 'saveToBank': true}),
                  child: Text('إضافتها لامتحان (${e['title']}) + حفظ نسخة في بنك الأسئلة'),
                ),
              ];
            }),
          ],
        ),
      );
      if (choice == null) return;
      examId = choice['examId'] as int?;
      saveToBank = choice['saveToBank'] == true;
    } else if ((gen['action_type'] == 'lesson_summary' ||
            gen['action_type'] == 'visual_diagram' ||
            gen['action_type'] == 'visual_illustration') &&
        gen['lesson_id'] == null &&
        _currentLessons.isNotEmpty) {
      final isVisual = gen['action_type'] == 'visual_diagram' || gen['action_type'] == 'visual_illustration';
      lessonId = await showDialog<int?>(
        context: context,
        builder: (ctx) => SimpleDialog(
          title: Text(isVisual ? 'اختر الدرس لربط الوسيلة البصرية به' : 'اختر الدرس لحفظ الملخص الذكي فيه'),
          children: [
            SimpleDialogOption(
              onPressed: () => Navigator.pop(ctx, null),
              child: Text(isVisual ? 'على مستوى المادة كاملة (بدون تحديد درس)' : 'إنشاء درس جديد بعنوان الملخص'),
            ),
            ..._currentLessons.map((l) => SimpleDialogOption(
                  onPressed: () => Navigator.pop(ctx, int.parse(l['id'].toString())),
                  child: Text('${l['unit_name'] ?? ''} — ${l['title']}'),
                )),
          ],
        ),
      );
    }

    try {
      final res = await ApiClient.instance.approveAiGeneration(
        int.parse(gen['id'].toString()),
        examId: examId,
        lessonId: lessonId,
        saveToBank: saveToBank,
      );
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text('${res['message']} (${res['applied_count']} عنصر)')),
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

  Future<void> _reject(int id) async {
    try {
      await ApiClient.instance.rejectAiGeneration(id);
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
    final maxChars = _quota['max_input_chars'] ?? 12000;

    return Scaffold(
      appBar: AppBar(title: const Text('المساعد التعليمي بالذكاء الاصطناعي')),
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : _error != null
              ? Center(
                  child: Column(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Text(_error!, style: TextStyle(color: ReviewPalette.of(context).error)),
                      const SizedBox(height: 12),
                      FilledButton.icon(onPressed: _load, icon: const Icon(Icons.refresh), label: const Text('إعادة المحاولة')),
                    ],
                  ),
                )
              : ListView(
                  padding: const EdgeInsets.all(20),
                  children: [
                    Card(
                      child: ListTile(
                        leading: CircleAvatar(
                          backgroundColor: ReviewPalette.of(context).academicBg,
                          child: Icon(Icons.shield_outlined, color: ReviewPalette.of(context).academicFg),
                        ),
                        title: Text(
                          'حصة المؤسسة (${_quota['usage_month'] ?? ''}): ${_quota['requests_used'] ?? 0} / ${_quota['requests_limit'] ?? 100} طلب',
                        ),
                        subtitle: Text(
                          'التوكنز المستهلكة: ${_quota['tokens_used'] ?? 0} / ${_quota['tokens_limit'] ?? 250000} • الحد الأقصى للنص: $maxChars حرف',
                        ),
                      ),
                    ),
                    const SizedBox(height: 12),

                    Card(
                      child: Padding(
                        padding: const EdgeInsets.all(16),
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.stretch,
                          children: [
                            Text('توليد من ملف PDF أو نص الدرس (بمراجعة واعتماد المعلم)',
                                style: Theme.of(context).textTheme.titleMedium),
                            const SizedBox(height: 12),
                            if (_courses.isNotEmpty)
                              DropdownButtonFormField<int>(
                                initialValue: _selectedCourseId,
                                decoration: const InputDecoration(labelText: 'المادة / المقرر'),
                                items: _courses
                                    .map((c) => DropdownMenuItem<int>(
                                          value: int.parse(c['id'].toString()),
                                          child: Text('${c['subject_name']} — ${c['grade_level']}'),
                                        ))
                                    .toList(),
                                onChanged: (v) => setState(() {
                                  _selectedCourseId = v;
                                  _selectedLessonId = null;
                                  _selectedMaterialId = null;
                                }),
                              ),
                            const SizedBox(height: 10),
                            DropdownButtonFormField<int?>(
                              key: ValueKey('ai-mat-${_selectedCourseId ?? 0}'),
                              initialValue: _selectedMaterialId,
                              decoration: const InputDecoration(labelText: 'ملف PDF المرفوع للمادة (اختياري)'),
                              items: [
                                const DropdownMenuItem<int?>(value: null, child: Text('بدون PDF — الاعتماد على النص أدناه')),
                                ..._currentMaterials.map((m) => DropdownMenuItem<int?>(
                                      value: int.parse(m['id'].toString()),
                                      child: Text('PDF: ${m['title']} (${m['file_name']})'),
                                    )),
                              ],
                              onChanged: (v) => setState(() => _selectedMaterialId = v),
                            ),
                            if (_selectedMaterialId != null) ...[
                              const SizedBox(height: 10),
                              Row(
                                children: [
                                  Expanded(
                                    child: TextField(
                                      controller: _pageFromCtrl,
                                      keyboardType: TextInputType.number,
                                      decoration: const InputDecoration(
                                        labelText: 'من صفحة (اختياري)',
                                        hintText: 'مثال: 1',
                                      ),
                                    ),
                                  ),
                                  const SizedBox(width: 10),
                                  Expanded(
                                    child: TextField(
                                      controller: _pageToCtrl,
                                      keyboardType: TextInputType.number,
                                      decoration: const InputDecoration(
                                        labelText: 'إلى صفحة (اختياري)',
                                        hintText: 'مثال: 5',
                                      ),
                                    ),
                                  ),
                                ],
                              ),
                            ],
                            const SizedBox(height: 10),
                            DropdownButtonFormField<String>(
                              initialValue: _actionType,
                              decoration: const InputDecoration(labelText: 'المهمة المطلوبة'),
                              items: _actionLabels.entries
                                  .map((e) => DropdownMenuItem<String>(value: e.key, child: Text(e.value)))
                                  .toList(),
                              onChanged: (v) => setState(() => _actionType = v ?? _actionType),
                            ),
                            if ((_actionType == 'lesson_summary' ||
                                    _actionType == 'visual_diagram' ||
                                    _actionType == 'visual_illustration') &&
                                _currentLessons.isNotEmpty) ...[
                              const SizedBox(height: 10),
                              DropdownButtonFormField<int?>(
                                key: ValueKey('ai-lesson-${_selectedCourseId ?? 0}'),
                                initialValue: _selectedLessonId,
                                decoration: const InputDecoration(labelText: 'الدرس المستهدف (اختياري)'),
                                items: [
                                  const DropdownMenuItem<int?>(value: null, child: Text('اختر درساً')),
                                  ..._currentLessons.map((l) => DropdownMenuItem<int?>(
                                        value: int.parse(l['id'].toString()),
                                        child: Text('${l['title']}'),
                                      )),
                                ],
                                onChanged: (v) => setState(() => _selectedLessonId = v),
                              ),
                            ],
                            if (_actionType == 'exam_questions') ...[
                              const SizedBox(height: 10),
                              DropdownButtonFormField<int>(
                                initialValue: _questionCount,
                                decoration: const InputDecoration(labelText: 'عدد الأسئلة المقترحة'),
                                items: const [3, 5, 8, 10]
                                    .map((n) => DropdownMenuItem<int>(value: n, child: Text('$n أسئلة')))
                                    .toList(),
                                onChanged: (v) => setState(() => _questionCount = v ?? 5),
                              ),
                            ],
                            const SizedBox(height: 10),
                            TextField(
                              controller: _sourceCtrl,
                              maxLines: 4,
                              decoration: InputDecoration(
                                labelText: _selectedMaterialId != null
                                    ? 'توجيه أو فصل محدد داخل الـ PDF (اختياري)'
                                    : 'نص المقرر أو الدرس المصدر',
                                hintText: 'يُحفظ الناتج في الكاش ولن يستهلك رصيداً عند تكراره...',
                              ),
                            ),
                            const SizedBox(height: 12),
                            FilledButton.icon(
                              onPressed: _submitting ? null : _generate,
                              icon: _submitting
                                  ? SizedBox(height: 18, width: 18, child: CircularProgressIndicator(strokeWidth: 2, color: ReviewPalette.of(context).onPrimaryAction))
                                  : const Icon(Icons.auto_awesome_outlined),
                              label: const Text('توليد مسودة للمراجعة'),
                            ),
                          ],
                        ),
                      ),
                    ),
                    const SizedBox(height: 16),

                    Text('المسودات والمخرجات المحفوظة (${_generations.length})', style: Theme.of(context).textTheme.titleMedium),
                    const SizedBox(height: 8),
                    if (_generations.isEmpty)
                      const Text('لا توجد مخرجات ذكاء اصطناعي بعد.')
                    else
                      ..._generations.map((g) {
                        final status = g['status']?.toString() ?? 'pending';
                        final type = g['action_type']?.toString() ?? '';
                        final payload = g['result_payload'];
                        return Card(
                          child: Padding(
                            padding: const EdgeInsets.all(14),
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Row(
                                  children: [
                                    Expanded(
                                      child: Text(
                                        '${_actionLabels[type] ?? type} — ${g['subject_name'] ?? ''}',
                                        style: const TextStyle(fontWeight: FontWeight.w700),
                                      ),
                                    ),
                                    Chip(
                                      label: Text(switch (status) {
                                        'approved' => 'معتمد ومنشور ✅',
                                        'draft' => 'مسودة بانتظار الاعتماد',
                                        'rejected' => 'مرفوض ❌',
                                        'failed' => 'فشل ⚠️',
                                        _ => 'قيد المعالجة ⏳',
                                      }),
                                    ),
                                  ],
                                ),
                                if (g['error_message'] != null)
                                  Text(g['error_message'].toString(), style: TextStyle(color: ReviewPalette.of(context).error)),
                                if (payload != null) ...[
                                  const SizedBox(height: 8),
                                  if ((type == 'visual_diagram' || type == 'visual_illustration') &&
                                      payload is Map) ...[
                                    Builder(builder: (_) {
                                      final p = Map<String, dynamic>.from(payload);
                                      final assetId = int.tryParse(p['visual_asset_id']?.toString() ?? '');
                                      final courseId = int.tryParse(g['course_id']?.toString() ?? '');
                                      final hasImage = p['file_path'] != null || p['image_url'] != null;
                                      return InteractiveVisualWidget.fromAsset(
                                        {
                                          'kind': p['kind']?.toString() ??
                                              (type == 'visual_illustration' && hasImage ? 'raster' : 'interactive_json'),
                                          'title': p['title_ar']?.toString() ?? p['title']?.toString(),
                                          'caption_ar': p['caption_ar']?.toString() ?? p['summary_ar']?.toString(),
                                          'payload_json': p,
                                        },
                                        loadImageBytes: (hasImage && assetId != null && courseId != null)
                                            ? () => ApiClient.instance.fetchCourseVisualImageBytes(courseId, assetId)
                                            : null,
                                      );
                                    }),
                                  ] else
                                    Text(
                                      payload.toString(),
                                      maxLines: 6,
                                      overflow: TextOverflow.ellipsis,
                                      style: TextStyle(fontSize: 12, color: ReviewPalette.of(context).navySecondary),
                                    ),
                                ],
                                if (status == 'draft') ...[
                                  const SizedBox(height: 10),
                                  Wrap(
                                    spacing: 8,
                                    children: [
                                      FilledButton.icon(
                                        onPressed: () => _approve(g),
                                        icon: const Icon(Icons.check, size: 18),
                                        label: const Text('اعتماد ونشر'),
                                      ),
                                      OutlinedButton.icon(
                                        onPressed: () => _reject(int.parse(g['id'].toString())),
                                        icon: const Icon(Icons.close, size: 18),
                                        label: const Text('رفض'),
                                      ),
                                    ],
                                  ),
                                ],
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
