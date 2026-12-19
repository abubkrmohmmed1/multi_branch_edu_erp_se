import 'package:madar_ui/madar_ui.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import '../services/api_client.dart';

class BehaviorScreen extends StatefulWidget {
  final int? branchId;
  const BehaviorScreen({super.key, this.branchId});

  @override
  State<BehaviorScreen> createState() => _BehaviorScreenState();
}

class _BehaviorScreenState extends State<BehaviorScreen> {
  List<Map<String, dynamic>> _records = [];
  List<Map<String, dynamic>> _students = [];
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
      final list = await ApiClient.instance.fetchBehaviors(branchId: widget.branchId);
      final students = await ApiClient.instance.fetchStudents(branchId: widget.branchId);
      if (mounted) {
        setState(() {
          _records = list;
          _students = students;
        });
      }
    } catch (e) {
      if (mounted) setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _showAddDialog() async {
    if (_students.isEmpty) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('لا يوجد طلاب مسجلون في هذا الفرع.')),
      );
      return;
    }

    int selectedStudentId = int.parse(_students.first['id'].toString());
    final titleCtrl = TextEditingController();
    final notesCtrl = TextEditingController();
    String type = 'positive';

    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('تسجيل ملاحظة سلوكية (وإشعار ولي الأمر)'),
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
                          child: Text(s['full_name'].toString()),
                        ))
                    .toList(),
                onChanged: (v) => selectedStudentId = v ?? selectedStudentId,
              ),
              const SizedBox(height: 10),
              DropdownButtonFormField<String>(
                initialValue: type,
                decoration: const InputDecoration(labelText: 'النوع'),
                items: const [
                  DropdownMenuItem(value: 'positive', child: Text('إيجابي / تميز')),
                  DropdownMenuItem(value: 'warning', child: Text('تنبيه')),
                  DropdownMenuItem(value: 'violation', child: Text('مخالفة سلوكية')),
                ],
                onChanged: (v) => type = v ?? 'positive',
              ),
              const SizedBox(height: 10),
              TextField(controller: titleCtrl, decoration: const InputDecoration(labelText: 'العنوان')),
              const SizedBox(height: 10),
              TextField(controller: notesCtrl, decoration: const InputDecoration(labelText: 'التفاصيل')),
            ],
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('إلغاء')),
          FilledButton(
            onPressed: () async {
              try {
                await ApiClient.instance.recordBehavior({
                  'student_id': selectedStudentId,
                  'type': type,
                  'title': titleCtrl.text.trim(),
                  'notes': notesCtrl.text.trim(),
                });
                if (ctx.mounted) Navigator.pop(ctx, true);
              } catch (e) {
                if (ctx.mounted) {
                  ScaffoldMessenger.of(ctx).showSnackBar(SnackBar(content: Text(e.toString())));
                }
              }
            },
            child: const Text('حفظ وإشعار'),
          ),
        ],
      ),
    );
    if (ok == true) _load();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('السلوك والملاحظات وتنبيهات الأسرة')),
      floatingActionButton: FloatingActionButton.extended(
        backgroundColor: ReviewPalette.of(context).skyPrimary,
        foregroundColor: ReviewPalette.of(context).onPrimaryAction,
        onPressed: _showAddDialog,
        icon: const Icon(Icons.add_comment_outlined),
        label: const Text('تسجيل ملاحظة'),
      ),
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : _error != null
              ? Center(child: Text(_error!))
              : _records.isEmpty
                  ? const Center(child: Text('لا توجد ملاحظات سلوكية مسجلة بعد.'))
                  : ListView.separated(
                      padding: const EdgeInsets.all(20),
                      itemCount: _records.length,
                      separatorBuilder: (_, __) => const SizedBox(height: 12),
                      itemBuilder: (context, i) {
                        final r = _records[i];
                        final isPositive = r['type'] == 'positive';
                        return Card(
                          child: ListTile(
                            leading: CircleAvatar(
                              backgroundColor: isPositive ? ReviewPalette.of(context).academicBg : ReviewPalette.of(context).hrBg,
                              child: Icon(
                                isPositive ? Icons.star_outline : Icons.warning_amber_rounded,
                                color: isPositive ? ReviewPalette.of(context).academicFg : ReviewPalette.of(context).hrFg,
                              ),
                            ),
                            title: Text(r['title']?.toString() ?? ''),
                            subtitle: Text('${r['student_name']} • هاتف ولي الأمر: ${r['guardian_phone'] ?? 'غير مسجل'}'),
                            trailing: IconButton(
                              tooltip: 'نسخ رسالة واتساب لولي الأمر',
                              icon: Icon(Icons.chat_outlined, color: ReviewPalette.of(context).academicFg),
                              onPressed: () {
                                final msg = 'السلام عليكم، إشعار من المدرسة بخصوص الطالب ${r['student_name']}: ${r['title']}';
                                Clipboard.setData(ClipboardData(text: msg));
                                ScaffoldMessenger.of(context).showSnackBar(
                                  const SnackBar(content: Text('تم نسخ نص رسالة الواتساب الجاهز للإرسال.')),
                                );
                              },
                            ),
                          ),
                        );
                      },
                    ),
    );
  }
}
