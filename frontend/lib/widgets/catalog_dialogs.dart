import 'package:flutter/material.dart';
import '../services/api_client.dart';

Future<String?> showQuickAddGradeDialog(BuildContext context, int branchId) async {
  final nameCtrl = TextEditingController();
  String stage = 'عام';
  final created = await showDialog<String>(
    context: context,
    builder: (ctx) => AlertDialog(
      title: const Text('إضافة صف دراسي سريع'),
      content: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          TextField(controller: nameCtrl, decoration: const InputDecoration(labelText: 'اسم الصف')),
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
      actions: [
        TextButton(onPressed: () => Navigator.pop(ctx), child: const Text('إلغاء')),
        FilledButton(
          onPressed: () async {
            final name = nameCtrl.text.trim();
            if (name.isEmpty) return;
            try {
              await ApiClient.instance.createGrade({'branch_id': branchId, 'name': name, 'stage': stage});
              if (ctx.mounted) Navigator.pop(ctx, name);
            } catch (e) {
              if (ctx.mounted) {
                ScaffoldMessenger.of(ctx).showSnackBar(
                  SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
                );
              }
            }
          },
          child: const Text('إضافة'),
        ),
      ],
    ),
  );
  nameCtrl.dispose();
  return created;
}

Future<String?> showQuickAddSubjectDialog(
  BuildContext context,
  int branchId, {
  required String gradeLevel,
  List<Map<String, dynamic>> teachers = const [],
}) async {
  final nameCtrl = TextEditingController();
  String teacherName = teachers.isNotEmpty ? teachers.first['full_name'].toString() : 'معلم المادة';

  final created = await showDialog<String>(
    context: context,
    builder: (ctx) => AlertDialog(
      title: const Text('إضافة مادة دراسية سريعة'),
      content: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          Text('الصف: $gradeLevel'),
          const SizedBox(height: 10),
          TextField(controller: nameCtrl, decoration: const InputDecoration(labelText: 'اسم المادة')),
          if (teachers.isNotEmpty) ...[
            const SizedBox(height: 10),
            DropdownButtonFormField<String>(
              initialValue: teacherName,
              decoration: const InputDecoration(labelText: 'المعلم المسؤول'),
              items: teachers
                  .map((t) => DropdownMenuItem<String>(
                        value: t['full_name'].toString(),
                        child: Text(t['full_name'].toString()),
                      ))
                  .toList(),
              onChanged: (v) => teacherName = v ?? teacherName,
            ),
          ],
        ],
      ),
      actions: [
        TextButton(onPressed: () => Navigator.pop(ctx), child: const Text('إلغاء')),
        FilledButton(
          onPressed: () async {
            final name = nameCtrl.text.trim();
            if (name.isEmpty) return;
            try {
              await ApiClient.instance.createSubject({
                'branch_id': branchId,
                'grade_level': gradeLevel,
                'subject_name': name,
                'teacher_name': teacherName,
              });
              if (ctx.mounted) Navigator.pop(ctx, name);
            } catch (e) {
              if (ctx.mounted) {
                ScaffoldMessenger.of(ctx).showSnackBar(
                  SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
                );
              }
            }
          },
          child: const Text('إضافة'),
        ),
      ],
    ),
  );
  nameCtrl.dispose();
  return created;
}
