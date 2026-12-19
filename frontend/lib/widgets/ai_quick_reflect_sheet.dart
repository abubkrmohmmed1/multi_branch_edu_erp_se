import 'package:madar_ui/madar_ui.dart';
import 'package:flutter/material.dart';
import '../services/api_client.dart';
import 'interactive_visual_widget.dart';

/// Launches a contextual AI generation dialog that immediately reflects
/// the teacher-approved result into Courses, Lessons, Flashcards, Exams, or Question Bank.
Future<bool> showAiQuickReflectDialog(
  BuildContext context, {
  required int branchId,
  required String actionType,
  int? fixedCourseId,
  int? fixedLessonId,
  int? targetExamId,
  String? initialSourceText,
  String? titleOverride,
}) async {
  if ((actionType == 'visual_diagram' || actionType == 'visual_illustration') &&
      !ApiClient.instance.hasAddonFeature('ai_visual_studio')) {
    if (context.mounted) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('ميزة الاستوديو البصري غير مفعّلة في باقة المؤسسة الحالية.')),
      );
    }
    return false;
  }

  List<Map<String, dynamic>> courses = [];
  try {
    courses = await ApiClient.instance.fetchCourses(branchId: branchId);
  } catch (e) {
    if (context.mounted) {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
      );
    }
    return false;
  }

  if (!context.mounted) return false;
  if (courses.isEmpty) {
    ScaffoldMessenger.of(context).showSnackBar(
      const SnackBar(content: Text('أضف مادة دراسية أولاً لتتمكن من استخدام المساعد الذكي.')),
    );
    return false;
  }

  int selectedCourseId = fixedCourseId ?? int.parse(courses.first['id'].toString());
  int? selectedMaterialId;
  int questionCount = 5;
  bool saveToBankToo = targetExamId != null;
  final sourceCtrl = TextEditingController(text: initialSourceText ?? '');
  final pageFromCtrl = TextEditingController();
  final pageToCtrl = TextEditingController();

  bool generating = false;
  bool approving = false;
  Map<String, dynamic>? draftGen;
  String? errorMsg;

  const actionTitles = {
    'divide_lessons': 'تقسيم المقرر إلى وحدات ودروس بالـ AI',
    'lesson_summary': 'تلخيص الدرس ونشره للطالب بالـ AI',
    'flashcards': 'توليد بطاقات مذاكرة ونشرها بالـ AI',
    'exam_questions': 'توليد أسئلة بالـ AI وإدراجها فوراً',
    'visual_diagram': 'مخطط تفاعلي ذكي',
    'visual_illustration': 'رسم توضيحي ذكي',
  };

  final approved = await showDialog<bool>(
    context: context,
    builder: (ctx) => StatefulBuilder(
      builder: (ctx, setDialogState) {
        final course = courses.firstWhere(
          (c) => int.parse(c['id'].toString()) == selectedCourseId,
          orElse: () => courses.first,
        );
        final materials = List<Map<String, dynamic>>.from(course['materials'] as List? ?? []);
        if (selectedMaterialId != null && !materials.any((m) => int.parse(m['id'].toString()) == selectedMaterialId)) {
          selectedMaterialId = null;
        }

        final payload = draftGen?['result_payload'] as Map<String, dynamic>?;

        return AlertDialog(
          title: Text(titleOverride ?? actionTitles[actionType] ?? 'المساعد الذكي'),
          content: SizedBox(
            width: 520,
            child: SingleChildScrollView(
              child: Column(
                mainAxisSize: MainAxisSize.min,
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  if (fixedCourseId == null) ...[
                    DropdownButtonFormField<int>(
                      initialValue: selectedCourseId,
                      decoration: const InputDecoration(labelText: 'المادة / المقرر'),
                      items: courses
                          .map((c) => DropdownMenuItem<int>(
                                value: int.parse(c['id'].toString()),
                                child: Text('${c['subject_name']} — ${c['grade_level']}'),
                              ))
                          .toList(),
                      onChanged: generating || approving
                          ? null
                          : (v) {
                              if (v == null) return;
                              setDialogState(() {
                                selectedCourseId = v;
                                selectedMaterialId = null;
                              });
                            },
                    ),
                    const SizedBox(height: 10),
                  ],
                  if (materials.isNotEmpty) ...[
                    DropdownButtonFormField<int?>(
                      initialValue: selectedMaterialId,
                      decoration: const InputDecoration(labelText: 'ملف PDF المرفق للمادة (اختياري)'),
                      items: [
                        const DropdownMenuItem<int?>(value: null, child: Text('بدون PDF — الاعتماد على النص أدناه')),
                        ...materials.map((m) => DropdownMenuItem<int?>(
                              value: int.parse(m['id'].toString()),
                              child: Text('PDF: ${m['title']}'),
                            )),
                      ],
                      onChanged: generating || approving
                          ? null
                          : (v) => setDialogState(() => selectedMaterialId = v),
                    ),
                    if (selectedMaterialId != null) ...[
                      const SizedBox(height: 10),
                      Row(
                        children: [
                          Expanded(
                            child: TextField(
                              controller: pageFromCtrl,
                              keyboardType: TextInputType.number,
                              enabled: !generating && !approving,
                              decoration: const InputDecoration(
                                labelText: 'من صفحة (اختياري)',
                                hintText: '1',
                              ),
                            ),
                          ),
                          const SizedBox(width: 10),
                          Expanded(
                            child: TextField(
                              controller: pageToCtrl,
                              keyboardType: TextInputType.number,
                              enabled: !generating && !approving,
                              decoration: const InputDecoration(
                                labelText: 'إلى صفحة (اختياري)',
                                hintText: '5',
                              ),
                            ),
                          ),
                        ],
                      ),
                    ],
                    const SizedBox(height: 10),
                  ],
                  if (actionType == 'exam_questions') ...[
                    DropdownButtonFormField<int>(
                      initialValue: questionCount,
                      decoration: const InputDecoration(labelText: 'عدد الأسئلة المطلوبة'),
                      items: const [3, 5, 8, 10]
                          .map((n) => DropdownMenuItem<int>(value: n, child: Text('$n أسئلة')))
                          .toList(),
                      onChanged: generating || approving ? null : (v) => questionCount = v ?? 5,
                    ),
                    const SizedBox(height: 10),
                  ],
                  TextField(
                    controller: sourceCtrl,
                    maxLines: 3,
                    enabled: !generating && !approving,
                    decoration: InputDecoration(
                      labelText: selectedMaterialId != null ? 'فصل أو توجيه محدد (اختياري)' : 'محتوى الدرس / المحاور (20 حرفاً على الأقل)',
                    ),
                  ),
                  if (targetExamId != null && actionType == 'exam_questions') ...[
                    const SizedBox(height: 6),
                    CheckboxListTile(
                      contentPadding: EdgeInsets.zero,
                      title: const Text('حفظ نسخة من الأسئلة أيضاً في بنك الأسئلة'),
                      value: saveToBankToo,
                      onChanged: (v) => setDialogState(() => saveToBankToo = v == true),
                    ),
                  ],
                  if (errorMsg != null) ...[
                    const SizedBox(height: 8),
                    Text(errorMsg!, style: TextStyle(color: ReviewPalette.of(context).error, fontSize: 12.5)),
                  ],
                  if (payload != null) ...[
                    const SizedBox(height: 12),
                    Container(
                      padding: const EdgeInsets.all(12),
                      decoration: BoxDecoration(
                        color: ReviewPalette.of(context).academicBg,
                        borderRadius: BorderRadius.circular(10),
                      ),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text('معاينة المخرجات الجاهزة للنشر:', style: TextStyle(fontWeight: FontWeight.bold, color: ReviewPalette.of(context).academicFg)),
                          const SizedBox(height: 6),
                          if (actionType == 'visual_diagram' || actionType == 'visual_illustration')
                            Builder(builder: (_) {
                              final assetId = int.tryParse(payload['visual_asset_id']?.toString() ?? '');
                              final hasImage = payload['file_path'] != null || payload['image_url'] != null;
                              return InteractiveVisualWidget.fromAsset(
                                {
                                  'kind': payload['kind']?.toString() ??
                                      (actionType == 'visual_illustration' && hasImage ? 'raster' : 'interactive_json'),
                                  'title': payload['title_ar']?.toString() ?? payload['title']?.toString(),
                                  'caption_ar': payload['caption_ar']?.toString() ?? payload['summary_ar']?.toString(),
                                  'payload_json': payload,
                                },
                                loadImageBytes: (hasImage && assetId != null)
                                    ? () => ApiClient.instance.fetchCourseVisualImageBytes(selectedCourseId, assetId)
                                    : null,
                              );
                            })
                          else
                            ..._buildPreviewLines(actionType, payload),
                        ],
                      ),
                    ),
                  ],
                ],
              ),
            ),
          ),
          actions: [
            TextButton(
              onPressed: generating || approving ? null : () => Navigator.pop(ctx, false),
              child: const Text('إلغاء'),
            ),
            if (draftGen == null)
              FilledButton.icon(
                onPressed: generating
                    ? null
                    : () async {
                        if (selectedMaterialId == null && sourceCtrl.text.trim().length < 20) {
                          setDialogState(() => errorMsg = 'اختر ملف PDF أو أدخل نصاً لا يقل عن 20 حرفاً.');
                          return;
                        }
                        setDialogState(() {
                          generating = true;
                          errorMsg = null;
                        });
                        try {
                          final pageFrom = selectedMaterialId != null
                              ? int.tryParse(pageFromCtrl.text.trim())
                              : null;
                          final pageTo = selectedMaterialId != null
                              ? int.tryParse(pageToCtrl.text.trim())
                              : null;
                          final res = await ApiClient.instance.requestAiGeneration(
                            courseId: selectedCourseId,
                            lessonId: fixedLessonId,
                            materialId: selectedMaterialId,
                            actionType: actionType,
                            sourceText: sourceCtrl.text.trim(),
                            questionCount: questionCount,
                            pageFrom: pageFrom,
                            pageTo: pageTo,
                          );
                          var gen = Map<String, dynamic>.from(res['generation'] as Map? ?? {});
                          if (gen['status'] == 'pending' || gen['status'] == 'processing') {
                            final gid = int.parse(gen['id'].toString());
                            for (int i = 0; i < 30; i++) {
                              await Future.delayed(const Duration(seconds: 2));
                              final poll = await ApiClient.instance.fetchAiGeneration(gid);
                              gen = Map<String, dynamic>.from(poll['generation'] as Map? ?? {});
                              final st = gen['status']?.toString();
                              if (st != 'pending' && st != 'processing') break;
                            }
                          }
                          if (ctx.mounted) {
                            setDialogState(() {
                              generating = false;
                              if (gen['status'] == 'draft' || gen['status'] == 'approved') {
                                draftGen = gen;
                              } else if (gen['status'] == 'pending' || gen['status'] == 'processing') {
                                errorMsg = 'الطلب ما زال قيد المعالجة في الخادم، حاول مجدداً بعد لحظات أو راجع سجل AI.';
                              } else {
                                errorMsg = gen['error_message']?.toString() ?? 'تعذر توليد المخرجات.';
                              }
                            });
                          }
                        } catch (e) {
                          if (ctx.mounted) {
                            setDialogState(() {
                              generating = false;
                              errorMsg = e.toString().replaceFirst('Exception: ', '');
                            });
                          }
                        }
                      },
                icon: generating
                    ? SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2, color: ReviewPalette.of(context).onPrimaryAction))
                    : const Icon(Icons.auto_awesome_outlined),
                label: const Text('توليد ومعاينة'),
              )
            else
              FilledButton.icon(
                onPressed: approving
                    ? null
                    : () async {
                        if (draftGen!['status'] == 'approved') {
                          if (ctx.mounted) Navigator.pop(ctx, true);
                          return;
                        }
                        setDialogState(() {
                          approving = true;
                          errorMsg = null;
                        });
                        try {
                          final res = await ApiClient.instance.approveAiGeneration(
                            int.parse(draftGen!['id'].toString()),
                            examId: targetExamId,
                            lessonId: fixedLessonId,
                            saveToBank: saveToBankToo,
                          );
                          if (ctx.mounted) {
                            ScaffoldMessenger.of(ctx).showSnackBar(
                              SnackBar(content: Text('${res['message']} (${res['applied_count']} عنصر)')),
                            );
                            Navigator.pop(ctx, true);
                          }
                        } catch (e) {
                          if (ctx.mounted) {
                            setDialogState(() {
                              approving = false;
                              errorMsg = e.toString().replaceFirst('Exception: ', '');
                            });
                          }
                        }
                      },
                icon: approving
                    ? SizedBox(width: 16, height: 16, child: CircularProgressIndicator(strokeWidth: 2, color: ReviewPalette.of(context).onPrimaryAction))
                    : const Icon(Icons.check_circle_outline),
                label: Text(
                  draftGen!['status'] == 'approved'
                      ? 'تم النشر مسبقاً — إغلاق'
                      : (targetExamId != null ? 'اعتماد وإدراج في الورقة' : 'اعتماد وانعكاس فوري'),
                ),
              ),
          ],
        );
      },
    ),
  );

  sourceCtrl.dispose();
  pageFromCtrl.dispose();
  pageToCtrl.dispose();
  return approved == true;
}

List<Widget> _buildPreviewLines(String actionType, Map<String, dynamic> payload) {
  if (actionType == 'divide_lessons') {
    final lessons = List<Map<String, dynamic>>.from(payload['lessons'] as List? ?? []);
    return lessons
        .take(6)
        .map((l) => Text('• ${l['unit_name'] ?? ''}: ${l['title'] ?? ''}', style: const TextStyle(fontSize: 12.5)))
        .toList();
  }
  if (actionType == 'lesson_summary') {
    final sum = payload['summary']?.toString() ?? '';
    return [Text(sum, maxLines: 5, overflow: TextOverflow.ellipsis, style: const TextStyle(fontSize: 12.5))];
  }
  if (actionType == 'flashcards') {
    final cards = List<Map<String, dynamic>>.from(payload['flashcards'] as List? ?? []);
    return cards
        .take(5)
        .map((c) => Text('• ${c['front_text']} ← ${c['back_text']}', style: const TextStyle(fontSize: 12.5)))
        .toList();
  }
  final qs = List<Map<String, dynamic>>.from(payload['questions'] as List? ?? []);
  return qs
      .take(5)
      .map((q) => Text('• [${q['question_type']}] ${q['question_text']}', style: const TextStyle(fontSize: 12.5)))
      .toList();
}
