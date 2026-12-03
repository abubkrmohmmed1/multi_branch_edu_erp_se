import 'package:flutter/material.dart';
import '../services/api_client.dart';
import '../theme/app_theme.dart';

/// Dedicated Student Attendance Screen (strictly separated from Staff Barcode Attendance).
class AttendanceScreen extends StatefulWidget {
  final int? branchId;
  const AttendanceScreen({super.key, this.branchId});

  @override
  State<AttendanceScreen> createState() => _AttendanceScreenState();
}

class _AttendanceScreenState extends State<AttendanceScreen> {
  final String _today = DateTime.now().toIso8601String().split('T').first;
  List<Map<String, dynamic>> _students = [];
  final Map<int, String> _statuses = {};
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
      final list = await ApiClient.instance.fetchStudents(branchId: widget.branchId);
      final existing = await ApiClient.instance.fetchAttendances(_today, branchId: widget.branchId);
      if (mounted) {
        setState(() {
          _students = list;
          for (final a in existing) {
            final sid = int.tryParse(a['student_id'].toString());
            if (sid != null) _statuses[sid] = a['status'].toString();
          }
        });
      }
    } catch (e) {
      if (mounted) setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _mark(int studentId, String status) async {
    setState(() => _statuses[studentId] = status);
    try {
      final res = await ApiClient.instance.markAttendance(studentId, _today, status);
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(res['message']?.toString() ?? 'تم الحفظ')),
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

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text('الحضور والغياب اليومي للطلاب — $_today')),
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : _error != null
              ? Center(
                  child: Column(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Text(_error!, style: const TextStyle(color: AppTheme.error)),
                      const SizedBox(height: 12),
                      FilledButton.icon(onPressed: _load, icon: const Icon(Icons.refresh), label: const Text('إعادة المحاولة')),
                    ],
                  ),
                )
              : _students.isEmpty
                  ? const Center(child: Text('لا يوجد طلاب مسجلون في هذا النطاق.'))
                  : ListView.separated(
                      padding: const EdgeInsets.all(20),
                      itemCount: _students.length,
                      separatorBuilder: (_, __) => const SizedBox(height: 12),
                      itemBuilder: (context, i) {
                        final s = _students[i];
                        final id = int.parse(s['id'].toString());
                        final current = _statuses[id] ?? 'present';
                        return Card(
                          child: Padding(
                            padding: const EdgeInsets.all(16),
                            child: Wrap(
                              alignment: WrapAlignment.spaceBetween,
                              crossAxisAlignment: WrapCrossAlignment.center,
                              spacing: 12,
                              runSpacing: 12,
                              children: [
                                Column(
                                  crossAxisAlignment: CrossAxisAlignment.start,
                                  children: [
                                    Text(s['full_name']?.toString() ?? '', style: Theme.of(context).textTheme.titleMedium),
                                    Text(s['grade_level']?.toString() ?? ''),
                                  ],
                                ),
                                SegmentedButton<String>(
                                  segments: const [
                                    ButtonSegment(value: 'present', label: Text('حاضر')),
                                    ButtonSegment(value: 'absent', label: Text('غائب')),
                                    ButtonSegment(value: 'late', label: Text('متأخر')),
                                    ButtonSegment(value: 'excused', label: Text('بعذر')),
                                  ],
                                  selected: {current},
                                  onSelectionChanged: (val) => _mark(id, val.first),
                                ),
                              ],
                            ),
                          ),
                        );
                      },
                    ),
    );
  }
}
