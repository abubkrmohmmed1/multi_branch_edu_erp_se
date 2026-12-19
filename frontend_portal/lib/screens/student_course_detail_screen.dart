import 'dart:convert';
import 'package:file_picker/file_picker.dart';
import 'package:flutter/material.dart';
import 'package:madar_ui/madar_ui.dart';
import '../main.dart';
import '../services/portal_api_client.dart';
import '../theme/app_theme.dart';
import '../utils/file_saver.dart';
import '../widgets/interactive_visual_widget.dart';

class StudentCourseDetailScreen extends StatefulWidget {
  final Map<String, dynamic> course;
  final Map<String, dynamic> aiQuota;
  final ValueChanged<Map<String, dynamic>> onQuotaUpdated;

  const StudentCourseDetailScreen({
    super.key,
    required this.course,
    required this.aiQuota,
    required this.onQuotaUpdated,
  });

  @override
  State<StudentCourseDetailScreen> createState() => _StudentCourseDetailScreenState();
}

class _StudentCourseDetailScreenState extends State<StudentCourseDetailScreen> with SingleTickerProviderStateMixin {
  late final TabController _tabCtrl;
  late Map<String, dynamic> _quota;
  late List<Map<String, dynamic>> _assignments;
  final Set<int> _flippedCards = {};
  final Map<int, Map<String, dynamic>> _lessonAiResults = {};
  final Map<int, String> _lessonAiTypes = {};
  final Map<int, Map<int, int>> _quizAnswers = {};
  int? _loadingLessonId;

  @override
  void initState() {
    super.initState();
    _tabCtrl = TabController(length: 4, vsync: this);
    _quota = Map<String, dynamic>.from(widget.aiQuota);
    _assignments = List<Map<String, dynamic>>.from(
      (widget.course['assignments'] as List? ?? []).map((e) => Map<String, dynamic>.from(e as Map)),
    );
  }

  @override
  void dispose() {
    _tabCtrl.dispose();
    super.dispose();
  }

  Future<void> _runLimitedLessonAi(int lessonId, String actionType, {String? question}) async {
    setState(() => _loadingLessonId = lessonId);
    try {
      final res = await PortalApiClient.instance.requestLessonAiStudy(
        lessonId: lessonId,
        actionType: actionType,
        question: question,
      );
      final updatedQuota = Map<String, dynamic>.from(res['quota'] as Map? ?? _quota);
      if (mounted) {
        setState(() {
          _lessonAiResults[lessonId] = Map<String, dynamic>.from(res['result'] as Map? ?? {});
          _lessonAiTypes[lessonId] = actionType;
          _quizAnswers.remove(lessonId);
          _quota = updatedQuota;
        });
        widget.onQuotaUpdated(updatedQuota);
      }
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
        );
      }
    } finally {
      if (mounted) setState(() => _loadingLessonId = null);
    }
  }

  Future<void> _askLessonQuestion(BuildContext viewContext, int lessonId, String lessonTitle) async {
    final ctrl = TextEditingController();
    final q = await showDialog<String>(
      context: viewContext,
      builder: (ctx) => AlertDialog(
        title: Text(tr(context, 'سؤال عن درس: $lessonTitle', 'Ask about: $lessonTitle')),
        content: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Text(
              tr(context, 'المساعد يجيب فقط عن محتوى هذا الدرس (بحد أقصى 250 حرفاً).', 'The assistant answers only about this lesson (up to 250 characters).'),
              style: TextStyle(fontSize: 12, color: ReviewPalette.of(ctx).navySecondary),
            ),
            const SizedBox(height: 10),
            TextField(
              controller: ctrl,
              maxLength: 250,
              maxLines: 3,
              decoration: InputDecoration(labelText: tr(context, 'اكتب سؤالك حول الدرس', 'Your question about this lesson')),
            ),
          ],
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx), child: Text(tr(context, 'إلغاء', 'Cancel'))),
          FilledButton(
            onPressed: () => Navigator.pop(ctx, ctrl.text.trim()),
            child: Text(tr(context, 'إرسال السؤال', 'Send question')),
          ),
        ],
      ),
    );
    ctrl.dispose();
    if (q != null && q.length >= 4) {
      await _runLimitedLessonAi(lessonId, 'ask_question', question: q);
    }
  }

  Widget _buildLessonAiOutput(BuildContext context, int lessonId) {
    final palette = ReviewPalette.of(context);
    final result = _lessonAiResults[lessonId];
    final type = _lessonAiTypes[lessonId];
    if (result == null || type == null) return const SizedBox.shrink();

    if (type == 'lesson_quiz') {
      final quiz = List<Map<String, dynamic>>.from(result['quiz'] as List? ?? []);
      final selectedMap = _quizAnswers.putIfAbsent(lessonId, () => {});
      return Container(
        margin: const EdgeInsets.only(top: 10),
        padding: const EdgeInsets.all(12),
        decoration: BoxDecoration(
          color: palette.financeBg,
          borderRadius: BorderRadius.circular(10),
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(tr(context, 'تدريب سريع على الدرس (3 أسئلة):', 'Quick practice (3 questions)'), style: TextStyle(fontWeight: FontWeight.bold, color: palette.financeFg)),
            const SizedBox(height: 8),
            ...List.generate(quiz.length, (qi) {
              final q = quiz[qi];
              final opts = List<String>.from(q['options'] as List? ?? []);
              final correctIdx = int.tryParse(q['correct_index']?.toString() ?? '0') ?? 0;
              final chosen = selectedMap[qi];
              return Padding(
                padding: const EdgeInsets.only(bottom: 10),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text('${qi + 1}. ${q['question'] ?? ''}', style: const TextStyle(fontWeight: FontWeight.w600)),
                    const SizedBox(height: 4),
                    ...List.generate(opts.length, (oi) {
                      final isChosen = chosen == oi;
                      final isRight = oi == correctIdx;
                      Color? tileColor;
                      if (chosen != null) {
                        if (isRight) {
                          tileColor = palette.academicBg;
                        } else if (isChosen) {
                          tileColor = palette.errorBg;
                        }
                      }
                      return InkWell(
                        onTap: () => setState(() => selectedMap[qi] = oi),
                        child: Container(
                          width: double.infinity,
                          margin: const EdgeInsets.only(bottom: 4),
                          padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
                          decoration: BoxDecoration(
                            color: tileColor ?? palette.surface,
                            borderRadius: BorderRadius.circular(6),
                            border: Border.all(color: isChosen ? palette.skyPrimary : palette.borderPrimary),
                          ),
                          child: Text(opts[oi]),
                        ),
                      );
                    }),
                    if (chosen != null && (q['explanation']?.toString() ?? '').isNotEmpty)
                      Text(tr(context, 'التوضيح: ${q['explanation']}', 'Explanation: ${q['explanation']}'), style: TextStyle(fontSize: 12, color: palette.navySecondary)),
                  ],
                ),
              );
            }),
          ],
        ),
      );
    }

    if (type == 'ask_question') {
      return Container(
        margin: const EdgeInsets.only(top: 10),
        padding: const EdgeInsets.all(12),
        decoration: BoxDecoration(color: palette.financeBg, borderRadius: BorderRadius.circular(10)),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(tr(context, 'إجابة المعلم الذكي:', 'Study assistant answer'), style: TextStyle(fontWeight: FontWeight.bold, color: palette.financeFg)),
            const SizedBox(height: 4),
            Text(result['answer']?.toString() ?? ''),
            if ((result['tip']?.toString() ?? '').isNotEmpty) ...[
              const SizedBox(height: 4),
              Text(tr(context, 'نصيحة للمذاكرة: ${result['tip']}', 'Study tip: ${result['tip']}'), style: TextStyle(fontSize: 12, color: palette.navySecondary)),
            ],
          ],
        ),
      );
    }

    return Container(
      margin: const EdgeInsets.only(top: 10),
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(color: palette.academicBg, borderRadius: BorderRadius.circular(10)),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(tr(context, 'شرح مبسط للدرس:', 'Simple lesson explanation'), style: TextStyle(fontWeight: FontWeight.bold, color: palette.academicFg)),
          const SizedBox(height: 4),
          Text(result['explanation']?.toString() ?? ''),
          if ((result['example']?.toString() ?? '').isNotEmpty) ...[
            const SizedBox(height: 4),
            Text(tr(context, 'مثال: ${result['example']}', 'Example: ${result['example']}'), style: const TextStyle(fontWeight: FontWeight.w600)),
          ],
          if ((result['key_takeaway']?.toString() ?? '').isNotEmpty) ...[
            const SizedBox(height: 4),
            Text(tr(context, 'الخلاصة: ${result['key_takeaway']}', 'Key point: ${result['key_takeaway']}'), style: TextStyle(fontSize: 12, color: palette.navySecondary)),
          ],
        ],
      ),
    );
  }

  Future<void> _downloadBytesAndNotify(String filename, Future<List<int>> Function() loader) async {
    try {
      final bytes = await loader();
      final saved = await saveBytesFile(filename, bytes);
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(tr(context, 'تم حفظ الملف: $saved', 'Saved file: $saved'))),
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

  Future<void> _downloadVisualAsset(Map<String, dynamic> asset, {required int lessonId}) async {
    final assetId = int.tryParse(asset['id']?.toString() ?? '') ?? 0;
    final kind = asset['kind']?.toString() ?? 'interactive_json';
    final rawTitle = (asset['title']?.toString() ?? 'visual_$assetId').trim();
    final safeTitle = rawTitle.isEmpty ? 'visual_$assetId' : rawTitle;
    if (kind == 'raster' && assetId > 0 && lessonId > 0) {
      await _downloadBytesAndNotify(
        '${safeTitle}_$assetId.png',
        () => PortalApiClient.instance.fetchLessonVisualBytes(lessonId, assetId),
      );
      return;
    }
    final payload = asset['payload_json'] ?? asset['payload'] ?? asset;
    final jsonText = payload is String ? payload : const JsonEncoder.withIndent('  ').convert(payload);
    await _downloadBytesAndNotify(
      '${safeTitle}_$assetId.json',
      () async => utf8.encode(jsonText),
    );
  }

  Future<void> _showSubmitAssignmentDialog(BuildContext viewContext, int index, Map<String, dynamic> assignment) async {
    final aid = int.parse(assignment['id'].toString());
    final existing = assignment['my_submission'] as Map?;
    final notesCtrl = TextEditingController(text: existing?['notes']?.toString() ?? '');
    String? pickedFileName;
    List<int>? pickedFileBytes;
    bool submitting = false;

    final result = await showDialog<Map<String, dynamic>>(
      context: viewContext,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, setDialogState) => AlertDialog(
          title: Text(tr(context, 'رفع حل الواجب — ${assignment['title'] ?? ''}', 'Submit assignment: ${assignment['title'] ?? ''}')),
          content: SingleChildScrollView(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                TextField(
                  controller: notesCtrl,
                  maxLines: 3,
                  decoration: InputDecoration(
                    labelText: tr(context, 'ملاحظات أو إجابة نصية', 'Your answer'),
                    hintText: tr(context, 'اكتب ملاحظاتك للمعلم (اختياري عند إرفاق ملف)', 'Notes for your teacher (optional when attaching a file)'),
                  ),
                ),
                const SizedBox(height: 12),
                OutlinedButton.icon(
                  onPressed: submitting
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
                  icon: const Icon(Icons.upload_file, size: 18),
                  label: Text(tr(context, 'اختيار ملف الحل (PDF أو صورة)', 'Choose a file (PDF or image)')),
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
                        tooltip: tr(context, 'إزالة الملف', 'Remove file'),
                        icon: const Icon(Icons.close, size: 18),
                        onPressed: submitting
                            ? null
                            : () => setDialogState(() {
                                  pickedFileName = null;
                                  pickedFileBytes = null;
                                }),
                      ),
                    ],
                  ),
                ] else if ((existing?['file_name']?.toString() ?? '').isNotEmpty) ...[
                  const SizedBox(height: 6),
                  Text(
                    tr(context, 'الملف المرفوع حالياً: ${existing?['file_name']}', 'Current attachment: ${existing?['file_name']}'),
                    style: TextStyle(fontSize: 12, color: ReviewPalette.of(ctx).navySecondary),
                  ),
                ],
              ],
            ),
          ),
          actions: [
            TextButton(onPressed: submitting ? null : () => Navigator.pop(ctx), child: Text(tr(context, 'إلغاء', 'Cancel'))),
            FilledButton(
                onPressed: submitting
                  ? null
                  : () async {
                      if (notesCtrl.text.trim().isEmpty && pickedFileBytes == null) {
                        ScaffoldMessenger.of(ctx).showSnackBar(
                          SnackBar(content: Text(tr(context, 'يرجى كتابة ملاحظات أو اختيار ملف للحل.', 'Write an answer or attach a file.'))),
                        );
                        return;
                      }
                      setDialogState(() => submitting = true);
                      try {
                        final res = await PortalApiClient.instance.submitAssignment(
                          aid,
                          notes: notesCtrl.text.trim(),
                          fileBase64: pickedFileBytes != null ? base64Encode(pickedFileBytes!) : null,
                          fileName: pickedFileName,
                        );
                        if (ctx.mounted) Navigator.pop(ctx, res);
                      } catch (e) {
                        setDialogState(() => submitting = false);
                        if (ctx.mounted) {
                          ScaffoldMessenger.of(ctx).showSnackBar(
                            SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
                          );
                        }
                      }
                    },
              child: Text(submitting ? tr(context, 'جارٍ الرفع...', 'Uploading…') : tr(context, 'إرسال الحل', 'Submit answer')),
            ),
          ],
        ),
      ),
    );
    notesCtrl.dispose();
    if (result != null && mounted) {
      final sub = result['submission'] is Map
          ? Map<String, dynamic>.from(result['submission'] as Map)
          : <String, dynamic>{
              'notes': notesCtrl.text.trim(),
              if (pickedFileName != null) 'file_name': pickedFileName,
              'submitted_at': DateTime.now().toIso8601String(),
            };
      setState(() {
        _assignments[index] = {
          ..._assignments[index],
          'my_submission': sub,
        };
      });
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text(result['message']?.toString() ?? tr(context, 'تم رفع حل الواجب بنجاح', 'Assignment submitted.'))),
      );
    }
  }

  Widget _buildVisualAssetCard(Map<String, dynamic> rawAsset, {required int fallbackLessonId}) {
    final asset = Map<String, dynamic>.from(rawAsset);
    final rawPayload = asset['payload_json'];
    if (rawPayload is String && rawPayload.isNotEmpty) {
      try {
        asset['payload_json'] = jsonDecode(rawPayload) as Map<String, dynamic>;
      } catch (_) {}
    }
    final kind = asset['kind']?.toString() ?? 'interactive_json';
    final assetId = int.tryParse(asset['id']?.toString() ?? '');
    final lessonId = int.tryParse(asset['lesson_id']?.toString() ?? '') ?? fallbackLessonId;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Theme(data: AppTheme.light, child: InteractiveVisualWidget.fromAsset(
          asset,
          loadImageBytes: (kind == 'raster' && assetId != null && lessonId > 0)
              ? () => PortalApiClient.instance.fetchLessonVisualBytes(lessonId, assetId)
              : null,
          onExportPng: (filename, bytes) async {
            final saved = await saveBytesFile(filename, bytes);
            if (!mounted) return;
            ScaffoldMessenger.of(context).showSnackBar(
              SnackBar(content: Text(tr(context, 'تم حفظ الصورة: $saved', 'Saved image: $saved'))),
            );
          },
        )),
        Align(
          alignment: AlignmentDirectional.centerEnd,
          child: TextButton.icon(
            onPressed: () => _downloadVisualAsset(asset, lessonId: lessonId),
            icon: const Icon(Icons.download_outlined, size: 16),
            label: Text(tr(context, 'تنزيل', 'Download')),
          ),
        ),
      ],
    );
  }

  @override
  Widget build(BuildContext context) => ReviewTheme(
    preferences: portalUiPreferences, lightTheme: AppTheme.light,
    child: Builder(builder: _buildCourse),
  );

  Widget _buildCourse(BuildContext context) {
    final palette = ReviewPalette.of(context);
    final courseId = int.parse(widget.course['id'].toString());
    final lessons = List<Map<String, dynamic>>.from(widget.course['lessons'] as List? ?? []);
    final materials = List<Map<String, dynamic>>.from(widget.course['materials'] as List? ?? []);
    final flashcards = List<Map<String, dynamic>>.from(widget.course['flashcards'] as List? ?? []);
    final assignments = _assignments;
    final courseVisuals = List<Map<String, dynamic>>.from(widget.course['visual_assets'] as List? ?? []);
    final aiEnabled = _quota['enabled'] == true;
    final remainingToday = _quota['remaining_today'] ?? 0;
    final dailyLimit = _quota['daily_limit'] ?? 5;

    // Group lessons cleanly by unit_name
    final Map<String, List<Map<String, dynamic>>> byUnit = {};
    for (final l in lessons) {
      final unit = (l['unit_name']?.toString() ?? '').trim();
      final key = unit.isEmpty ? tr(context, 'الدروس', 'Lessons') : unit;
      byUnit.putIfAbsent(key, () => []).add(l);
    }

    return Scaffold(
      appBar: AppBar(
        backgroundColor: palette.bar,
        foregroundColor: palette.onBar,
        title: Text('${widget.course['subject_name']} — ${widget.course['teacher_name'] ?? ''}'),
        bottom: TabBar(
          controller: _tabCtrl,
          labelColor: palette.onBar,
          unselectedLabelColor: palette.onBar.withValues(alpha: .72),
          indicatorColor: palette.onBar,
          isScrollable: true,
          tabs: [
            Tab(text: tr(context, 'الدروس (${lessons.length})', 'Lessons (${lessons.length})')),
            Tab(text: tr(context, 'المذكرات PDF (${materials.length})', 'PDF notes (${materials.length})')),
            Tab(text: tr(context, 'البطاقات (${flashcards.length})', 'Flashcards (${flashcards.length})')),
            Tab(text: tr(context, 'الواجبات (${assignments.length})', 'Assignments (${assignments.length})')),
          ],
        ),
      ),
      body: TabBarView(
        controller: _tabCtrl,
        children: [
          // Tab 1: Lessons organized by unit + limited Student AI
          ListView(
            padding: const EdgeInsets.all(20),
            children: [
              if (aiEnabled)
                Card(
                  color: palette.financeBg,
                  child: ListTile(
                    leading: Icon(Icons.auto_awesome_outlined, color: palette.financeFg),
                    title: Text(tr(context, 'مساعد المذاكرة الذكي المحدود بالدروس', 'Study assistant (lesson content only)')),
                    subtitle: Text(tr(context, 'متاح الشرح المبسط والتدريب والسؤال في نطاق الدرس • رصيدك اليوم: $remainingToday / $dailyLimit', 'Ask for an explanation, practice or a lesson answer. Today: $remainingToday / $dailyLimit left.')),
                  ),
                ),
              ...courseVisuals
                  .where((v) => v['lesson_id'] == null)
                  .map((v) => Padding(
                        padding: const EdgeInsets.only(top: 10),
                        child: _buildVisualAssetCard(v, fallbackLessonId: lessons.isNotEmpty ? int.tryParse(lessons.first['id'].toString()) ?? 0 : 0),
                      )),
              const SizedBox(height: 10),
              if (lessons.isEmpty)
                Center(child: Padding(padding: const EdgeInsets.all(24), child: Text(tr(context, 'لا توجد دروس مضافة لهذه المادة بعد.', 'No lessons for this course yet.'))))
              else
                ...byUnit.entries.map((entry) => Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Padding(
                          padding: const EdgeInsets.symmetric(vertical: 8),
                          child: Text(entry.key, style: Theme.of(context).textTheme.titleMedium?.copyWith(color: palette.skyPrimary)),
                        ),
                        ...entry.value.map((l) {
                          final lid = int.parse(l['id'].toString());
                          final aiSum = l['ai_summary']?.toString() ?? '';
                          final isBusy = _loadingLessonId == lid;
                          return Card(
                            margin: const EdgeInsets.only(bottom: 12),
                            child: Padding(
                              padding: const EdgeInsets.all(14),
                              child: Column(
                                crossAxisAlignment: CrossAxisAlignment.start,
                                children: [
                                  Row(
                                    children: [
                                      Icon(Icons.play_lesson_outlined, color: palette.skyPrimary),
                                      const SizedBox(width: 8),
                                      Expanded(
                                        child: Text(
                                          l['title']?.toString() ?? '',
                                          style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w700),
                                        ),
                                      ),
                                    ],
                                  ),
                                  if ((l['content_summary']?.toString() ?? '').isNotEmpty) ...[
                                    const SizedBox(height: 6),
                                    Text(l['content_summary'].toString()),
                                  ],
                                  if (aiSum.isNotEmpty) ...[
                                    const SizedBox(height: 8),
                                    Container(
                                      width: double.infinity,
                                      padding: const EdgeInsets.all(10),
                                      decoration: BoxDecoration(
                                        color: palette.academicBg,
                                        borderRadius: BorderRadius.circular(8),
                                      ),
                                      child: Text(tr(context, 'ملخص المعلم المعتمد:\n$aiSum', 'Teacher-approved summary:\n$aiSum'), style: const TextStyle(fontSize: 13)),
                                    ),
                                  ],
                                  ...[
                                    ...List<Map<String, dynamic>>.from(l['visual_assets'] as List? ?? []),
                                    ...courseVisuals.where((v) => int.tryParse(v['lesson_id']?.toString() ?? '') == lid),
                                  ].map((v) => Padding(
                                        padding: const EdgeInsets.only(top: 10),
                                        child: _buildVisualAssetCard(v, fallbackLessonId: lid),
                                      )),
                                  if (aiEnabled) ...[
                                    const SizedBox(height: 10),
                                    Wrap(
                                      spacing: 8,
                                      runSpacing: 6,
                                      children: [
                                        FilledButton.tonalIcon(
                                          onPressed: isBusy ? null : () => _runLimitedLessonAi(lid, 'explain_simple'),
                                          icon: const Icon(Icons.lightbulb_outline, size: 16),
                                          label: Text(tr(context, 'شرح مبسط', 'Simple explanation')),
                                        ),
                                        FilledButton.tonalIcon(
                                          onPressed: isBusy ? null : () => _runLimitedLessonAi(lid, 'lesson_quiz'),
                                          icon: const Icon(Icons.quiz_outlined, size: 16),
                                          label: Text(tr(context, 'تدريب 3 أسئلة', 'Practice (3 questions)')),
                                        ),
                                        OutlinedButton.icon(
                                          onPressed: isBusy
                                              ? null
                                              : () => _askLessonQuestion(context, lid, l['title']?.toString() ?? ''),
                                          icon: const Icon(Icons.help_outline, size: 16),
                                          label: Text(tr(context, 'اسأل عن الدرس', 'Ask about the lesson')),
                                        ),
                                      ],
                                    ),
                                    if (isBusy)
                                      const Padding(
                                        padding: EdgeInsets.only(top: 10),
                                        child: LinearProgressIndicator(),
                                      ),
                                    _buildLessonAiOutput(context, lid),
                                  ],
                                ],
                              ),
                            ),
                          );
                        }),
                      ],
                    )),
            ],
          ),

          // Tab 2: Course PDFs
          materials.isEmpty
              ? Center(child: Text(tr(context, 'لا توجد مذكرات أو ملفات PDF مرفوعة لهذه المادة بعد.', 'No PDF notes for this course yet.')))
              : ListView.separated(
                  padding: const EdgeInsets.all(20),
                  itemCount: materials.length,
                  separatorBuilder: (_, __) => const SizedBox(height: 10),
                  itemBuilder: (context, i) {
                    final m = materials[i];
                    final mid = int.parse(m['id'].toString());
                    final fileName = m['file_name']?.toString() ?? 'material_$mid.pdf';
                    return Card(
                      child: ListTile(
                        leading: CircleAvatar(
                          backgroundColor: const Color(0xFFFEE2E2),
                          child: Icon(Icons.picture_as_pdf_outlined, color: palette.error),
                        ),
                        title: Text(m['title']?.toString() ?? ''),
                        subtitle: Text('$fileName (${((num.tryParse(m['file_size'].toString()) ?? 0) / 1024).toStringAsFixed(0)} KB)'),
                        trailing: FilledButton.tonalIcon(
                          onPressed: () => _downloadBytesAndNotify(
                            fileName,
                            () => PortalApiClient.instance.downloadCourseMaterialBytes(courseId, mid),
                          ),
                          icon: const Icon(Icons.download_outlined, size: 16),
                          label: Text(tr(context, 'تنزيل PDF', 'Download PDF')),
                        ),
                      ),
                    );
                  },
                ),

          // Tab 3: Flashcards
          flashcards.isEmpty
              ? Center(child: Text(tr(context, 'لا توجد بطاقات مذاكرة معتمدة لهذه المادة بعد.', 'No approved flashcards yet.')))
              : ListView.separated(
                  padding: const EdgeInsets.all(20),
                  itemCount: flashcards.length,
                  separatorBuilder: (_, __) => const SizedBox(height: 10),
                  itemBuilder: (context, i) {
                    final f = flashcards[i];
                    final fid = int.tryParse(f['id'].toString()) ?? f.hashCode;
                    final isBack = _flippedCards.contains(fid);
                    return Card(
                      color: isBack ? palette.academicBg : palette.financeBg,
                      child: ListTile(
                        leading: Icon(isBack ? Icons.lightbulb_outline : Icons.style_outlined, color: palette.navyPrimary),
                        title: Text(isBack ? (f['back_text']?.toString() ?? '') : (f['front_text']?.toString() ?? '')),
                        subtitle: Text(isBack ? tr(context, 'الإجابة (اضغط للرجوع للسؤال)', 'Answer (tap for question)') : tr(context, 'السؤال / المفهوم (اضغط لإظهار الإجابة)', 'Question (tap for answer)')),
                        onTap: () => setState(() {
                          if (isBack) {
                            _flippedCards.remove(fid);
                          } else {
                            _flippedCards.add(fid);
                          }
                        }),
                      ),
                    );
                  },
                ),

          // Tab 4: Assignments
          assignments.isEmpty
              ? Center(child: Text(tr(context, 'لا توجد واجبات منزلية لهذه المادة حالياً.', 'No assignments for this course.')))
              : ListView.separated(
                  padding: const EdgeInsets.all(20),
                  itemCount: assignments.length,
                  separatorBuilder: (_, __) => const SizedBox(height: 10),
                  itemBuilder: (context, i) {
                    final a = assignments[i];
                    final aid = int.parse(a['id'].toString());
                    final hasAttachment = a['has_attachment'] == true;
                    final attachmentName = a['attachment_name']?.toString() ?? 'assignment_$aid';
                    final mySub = a['my_submission'] as Map?;
                    final isSubmitted = mySub != null;
                    return Card(
                      child: Padding(
                        padding: const EdgeInsets.all(14),
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Row(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                CircleAvatar(
                                  backgroundColor: palette.hrBg,
                                  child: Icon(Icons.assignment_outlined, color: palette.hrFg),
                                ),
                                const SizedBox(width: 12),
                                Expanded(
                                  child: Column(
                                    crossAxisAlignment: CrossAxisAlignment.start,
                                    children: [
                                      Text(
                                        a['title']?.toString() ?? '',
                                        style: const TextStyle(fontWeight: FontWeight.w700, fontSize: 15),
                                      ),
                                      const SizedBox(height: 2),
                                      Text(
                                        tr(context, 'آخر موعد للتسليم: ${a['due_date']} • الدرجة: ${a['max_score']}', 'Due: ${a['due_date'] ?? ''} • Points: ${a['max_score'] ?? ''}'),
                                        style: TextStyle(fontSize: 12, color: palette.navySecondary),
                                      ),
                                      if ((a['description']?.toString() ?? '').isNotEmpty) ...[
                                        const SizedBox(height: 4),
                                        Text(a['description'].toString()),
                                      ],
                                    ],
                                  ),
                                ),
                              ],
                            ),
                            if (isSubmitted) ...[
                              const SizedBox(height: 10),
                              Container(
                                width: double.infinity,
                                padding: const EdgeInsets.all(10),
                                decoration: BoxDecoration(
                                  color: palette.academicBg,
                                  borderRadius: BorderRadius.circular(8),
                                ),
                                child: Text(
                                  [tr(context, 'تم التسليم', 'Submitted'),
                                   if ((mySub['submitted_at']?.toString() ?? '').isNotEmpty) mySub['submitted_at'].toString(),
                                   if ((mySub['file_name']?.toString() ?? '').isNotEmpty) tr(context, 'الملف: ${mySub['file_name']}', 'File: ${mySub['file_name']}'),
                                   if ((mySub['notes']?.toString() ?? '').isNotEmpty) tr(context, 'ملاحظاتك: ${mySub['notes']}', 'Your notes: ${mySub['notes']}'),
                                  ].join('\n'),
                                  style: TextStyle(fontSize: 12, color: palette.academicFg),
                                ),
                              ),
                            ],
                            const SizedBox(height: 10),
                            Wrap(
                              spacing: 8,
                              runSpacing: 6,
                              children: [
                                if (hasAttachment)
                                  OutlinedButton.icon(
                                    onPressed: () => _downloadBytesAndNotify(
                                      attachmentName,
                                      () => PortalApiClient.instance.downloadPortalAssignmentAttachmentBytes(aid),
                                    ),
                                    icon: const Icon(Icons.download_outlined, size: 16),
                                    label: Text(tr(context, 'تنزيل مرفق الواجب', 'Download assignment attachment')),
                                  ),
                                FilledButton.icon(
                                                                    onPressed: () => _showSubmitAssignmentDialog(context, i, a),
                                  icon: const Icon(Icons.upload_file, size: 16),
                                  label: Text(isSubmitted ? tr(context, 'تحديث حل الواجب', 'Update submission') : tr(context, 'رفع حل الواجب', 'Submit assignment')),
                                ),
                              ],
                            ),
                          ],
                        ),
                      ),
                    );
                  },
                ),
        ],
      ),
    );
  }
}
