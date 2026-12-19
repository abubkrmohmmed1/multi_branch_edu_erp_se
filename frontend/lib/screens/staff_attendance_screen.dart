import 'package:madar_ui/madar_ui.dart';
import 'package:flutter/material.dart';
import '../services/api_client.dart';

/// Separated Staff Barcode & Daily Attendance Screen (managed strictly by General Director & HR).
class StaffAttendanceScreen extends StatefulWidget {
  final int? branchId;
  const StaffAttendanceScreen({super.key, this.branchId});

  @override
  State<StaffAttendanceScreen> createState() => _StaffAttendanceScreenState();
}

class _StaffAttendanceScreenState extends State<StaffAttendanceScreen> with SingleTickerProviderStateMixin {
  late final TabController _tabCtrl;
  final String _today = DateTime.now().toIso8601String().split('T').first;
  final _barcodeCtrl = TextEditingController();
  final _cutoffCtrl = TextEditingController(text: '08:15');

  List<Map<String, dynamic>> _employees = [];
  List<Map<String, dynamic>> _records = [];
  Map<String, dynamic>? _branchBarcode;
  bool _loading = true;
  bool _scanning = false;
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
    _barcodeCtrl.dispose();
    _cutoffCtrl.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final emps = await ApiClient.instance.fetchEmployees(branchId: widget.branchId);
      final recs = await ApiClient.instance.fetchEmployeeAttendances(_today, branchId: widget.branchId);
      final bc = await ApiClient.instance.fetchBranchBarcode(branchId: widget.branchId);
      if (mounted) {
        setState(() {
          _employees = emps;
          _records = recs;
          _branchBarcode = bc;
        });
      }
    } catch (e) {
      if (mounted) setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _scanCode(String rawCode) async {
    final code = rawCode.trim();
    if (code.isEmpty) return;

    setState(() => _scanning = true);
    try {
      final res = await ApiClient.instance.scanStaffBarcode(
        barcode: code,
        cutoffTime: _cutoffCtrl.text.trim().isEmpty ? '08:15' : _cutoffCtrl.text.trim(),
      );
      _barcodeCtrl.clear();
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(res['message']?.toString() ?? 'تم مسح الباركود')),
        );
      }
      await _load();
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
        );
      }
    } finally {
      if (mounted) setState(() => _scanning = false);
    }
  }

  Future<void> _markManual(int employeeId, String status) async {
    final now = TimeOfDay.now();
    final checkIn = (status == 'present' || status == 'late')
        ? '${now.hour.toString().padLeft(2, '0')}:${now.minute.toString().padLeft(2, '0')}'
        : null;
    try {
      final res = await ApiClient.instance.markEmployeeAttendance(employeeId, _today, status, checkInAt: checkIn);
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(res['message']?.toString() ?? 'تم الحفظ')),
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

  Map<String, dynamic>? _recordFor(int empId) {
    final found = _records.where((r) => int.tryParse(r['employee_id'].toString()) == empId).toList();
    return found.isEmpty ? null : found.first;
  }

  @override
  Widget build(BuildContext context) {
    final bcEmployees = List<Map<String, dynamic>>.from(_branchBarcode?['employees'] as List? ?? []);

    return Scaffold(
      appBar: AppBar(
        title: Text('حضور الموظفين بالباركود — $_today'),
        bottom: TabBar(
          controller: _tabCtrl,
          labelColor: ReviewPalette.of(context).onBar,
          unselectedLabelColor: ReviewPalette.of(context).onBarMuted,
          indicatorColor: ReviewPalette.of(context).onBar,
          tabs: const [
            Tab(icon: Icon(Icons.qr_code_scanner_outlined), text: 'الباركود والمسح الفوري'),
            Tab(icon: Icon(Icons.edit_calendar_outlined), text: 'السجل اليومي والتعديل'),
          ],
        ),
      ),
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
              : TabBarView(
                  controller: _tabCtrl,
                  children: [
                    // Tab 1: Barcode Scanner + Printable Employee Badges + Branch Daily Barcode
                    ListView(
                      padding: const EdgeInsets.all(20),
                      children: [
                        Card(
                          child: Padding(
                            padding: const EdgeInsets.all(16),
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.stretch,
                              children: [
                                Text('جهاز / خانة مسح باركود الموظف (دخول ← انصراف تلقائي)',
                                    style: Theme.of(context).textTheme.titleMedium),
                                const SizedBox(height: 10),
                                Row(
                                  children: [
                                    Expanded(
                                      flex: 3,
                                      child: TextField(
                                        controller: _barcodeCtrl,
                                        autofocus: true,
                                        decoration: const InputDecoration(
                                          labelText: 'امسح باركود الموظف أو أدخل الكود (مثال: EMP-1234)',
                                          prefixIcon: Icon(Icons.qr_code_2_outlined),
                                        ),
                                        onSubmitted: _scanCode,
                                      ),
                                    ),
                                    const SizedBox(width: 10),
                                    Expanded(
                                      child: TextField(
                                        controller: _cutoffCtrl,
                                        decoration: const InputDecoration(labelText: 'حد التأخير'),
                                      ),
                                    ),
                                  ],
                                ),
                                const SizedBox(height: 12),
                                FilledButton.icon(
                                  onPressed: _scanning ? null : () => _scanCode(_barcodeCtrl.text),
                                  icon: const Icon(Icons.qr_code_scanner),
                                  label: const Text('تسجيل حضور / انصراف بالباركود'),
                                ),
                              ],
                            ),
                          ),
                        ),
                        const SizedBox(height: 12),
                        if (_branchBarcode != null)
                          Card(
                            color: ReviewPalette.of(context).academicBg,
                            child: Padding(
                              padding: const EdgeInsets.all(16),
                              child: Column(
                                children: [
                                  Text(
                                    'باركود البوابة اليومي — ${_branchBarcode!['branch_name']}',
                                    style: TextStyle(fontWeight: FontWeight.bold, color: ReviewPalette.of(context).academicFg),
                                  ),
                                  const SizedBox(height: 10),
                                  _BarcodeBox(code: _branchBarcode!['branch_barcode']?.toString() ?? ''),
                                ],
                              ),
                            ),
                          ),
                        const SizedBox(height: 16),
                        Text('بطاقات باركود الموظفين (${bcEmployees.length})', style: Theme.of(context).textTheme.titleMedium),
                        const SizedBox(height: 8),
                        if (bcEmployees.isEmpty)
                          const Text('لا يوجد موظفون مسجلون في هذا الفرع بعد.')
                        else
                          ...bcEmployees.map((e) {
                            final empCode = e['employee_code']?.toString() ?? '';
                            return Card(
                              child: Padding(
                                padding: const EdgeInsets.all(14),
                                child: Wrap(
                                  alignment: WrapAlignment.spaceBetween,
                                  crossAxisAlignment: WrapCrossAlignment.center,
                                  spacing: 16,
                                  runSpacing: 12,
                                  children: [
                                    Column(
                                      crossAxisAlignment: CrossAxisAlignment.start,
                                      children: [
                                        Text('${e['full_name']}', style: const TextStyle(fontWeight: FontWeight.w700)),
                                        Text('${e['email'] ?? 'بدون بريد'} • ${e['job_title']}'),
                                      ],
                                    ),
                                    _BarcodeBox(code: empCode, compact: true),
                                    FilledButton.tonal(
                                      onPressed: _scanning ? null : () => _scanCode(empCode),
                                      child: const Text('مسح فوري'),
                                    ),
                                  ],
                                ),
                              ),
                            );
                          }),
                      ],
                    ),

                    // Tab 2: Live Daily Records + Manual Overrides
                    _employees.isEmpty
                        ? const Center(child: Text('لا يوجد موظفون مسجلون بعد.'))
                        : ListView.separated(
                            padding: const EdgeInsets.all(20),
                            itemCount: _employees.length,
                            separatorBuilder: (_, __) => const SizedBox(height: 12),
                            itemBuilder: (context, i) {
                              final e = _employees[i];
                              final id = int.parse(e['id'].toString());
                              final rec = _recordFor(id);
                              final current = rec?['status']?.toString() ?? 'present';
                              final method = rec?['method']?.toString() == 'barcode' ? 'باركود' : 'يدوي';
                              final inTime = rec?['check_in_at']?.toString();
                              final outTime = rec?['check_out_at']?.toString();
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
                                          Text('${e['full_name']} (${e['employee_code']})',
                                              style: Theme.of(context).textTheme.titleMedium),
                                          Text(
                                            '${e['email'] ?? ''} • ${e['job_title']}'
                                            '${rec != null ? '\nالطريقة: $method • دخول: ${inTime ?? '--'} • خروج: ${outTime ?? '--'}' : ''}',
                                            style: const TextStyle(fontSize: 12),
                                          ),
                                        ],
                                      ),
                                      SegmentedButton<String>(
                                        segments: const [
                                          ButtonSegment(value: 'present', label: Text('حاضر')),
                                          ButtonSegment(value: 'late', label: Text('متأخر')),
                                          ButtonSegment(value: 'absent', label: Text('غائب')),
                                          ButtonSegment(value: 'excused', label: Text('بعذر')),
                                          ButtonSegment(value: 'on_leave', label: Text('إجازة')),
                                        ],
                                        selected: {current},
                                        onSelectionChanged: (val) => _markManual(id, val.first),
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

class _BarcodeBox extends StatelessWidget {
  final String code;
  final bool compact;
  const _BarcodeBox({required this.code, this.compact = false});

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: EdgeInsets.symmetric(horizontal: compact ? 10 : 16, vertical: 8),
      decoration: BoxDecoration(
        color: Colors.white,
        borderRadius: BorderRadius.circular(8),
        border: Border.all(color: ReviewPalette.of(context).borderPrimary),
      ),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          CustomPaint(
            size: Size(compact ? 140 : 230, compact ? 34 : 52),
            painter: _BarcodePainter(code),
          ),
          const SizedBox(height: 4),
          Text(
            code,
            style: TextStyle(color: const Color(0xFF1D2923), fontFamily: 'monospace', fontSize: compact ? 11 : 13, fontWeight: FontWeight.w700),
          ),
        ],
      ),
    );
  }
}

class _BarcodePainter extends CustomPainter {
  final String value;
  const _BarcodePainter(this.value);

  @override
  void paint(Canvas canvas, Size size) {
    // A scanner-safe barcode is fixed dark ink on white in either theme.
    final paint = Paint()..color = const Color(0xFF1D2923);
    final bytes = value.codeUnits;
    if (bytes.isEmpty) return;

    final bars = <double>[];
    // Start guard
    bars.addAll([2, 1, 1, 2]);
    for (final b in bytes) {
      for (int bit = 0; bit < 4; bit++) {
        bars.add(((b >> bit) & 1) == 1 ? 2.4 : 1.0);
        bars.add(((b >> (bit + 3)) & 1) == 1 ? 2.0 : 1.0);
      }
    }
    bars.addAll([2, 1, 1, 2]);

    final totalUnits = bars.fold<double>(0, (sum, w) => sum + w);
    final unitWidth = size.width / totalUnits;
    double x = 0;
    for (int i = 0; i < bars.length; i++) {
      final w = bars[i] * unitWidth;
      if (i.isEven) {
        canvas.drawRect(Rect.fromLTWH(x, 0, w, size.height), paint);
      }
      x += w;
    }
  }

  @override
  bool shouldRepaint(covariant _BarcodePainter oldDelegate) => oldDelegate.value != value;
}
