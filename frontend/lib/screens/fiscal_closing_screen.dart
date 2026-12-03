import 'package:flutter/material.dart';
import '../services/api_client.dart';
import '../theme/app_theme.dart';

class FiscalClosingScreen extends StatefulWidget {
  final int branchId;
  const FiscalClosingScreen({super.key, required this.branchId});

  @override
  State<FiscalClosingScreen> createState() => _FiscalClosingScreenState();
}

class _FiscalClosingScreenState extends State<FiscalClosingScreen> {
  List<Map<String, dynamic>> _closings = [];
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
      final list = await ApiClient.instance.fetchFiscalClosings(branchId: widget.branchId);
      if (mounted) setState(() => _closings = list);
    } catch (e) {
      if (mounted) setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _closeYearDialog() async {
    final closedCtrl = TextEditingController(text: '2026-2027');
    final nextCtrl = TextEditingController(text: '2027-2028');

    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('إغلاق السنة المالية وترحيل الأرصدة'),
        content: SingleChildScrollView(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              TextField(controller: closedCtrl, decoration: const InputDecoration(labelText: 'السنة المغلقة')),
              const SizedBox(height: 10),
              TextField(controller: nextCtrl, decoration: const InputDecoration(labelText: 'السنة الجديدة')),
            ],
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('إلغاء')),
          FilledButton(
            onPressed: () async {
              try {
                final res = await ApiClient.instance.closeFiscalYear(widget.branchId, closedCtrl.text.trim(), nextCtrl.text.trim());
                if (ctx.mounted) Navigator.pop(ctx, true);
                if (mounted) {
                  ScaffoldMessenger.of(context).showSnackBar(
                    SnackBar(content: Text(res['message']?.toString() ?? 'تم الإغلاق')),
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
            child: const Text('تأكيد الإغلاق والترحيل'),
          ),
        ],
      ),
    );
    if (ok == true) _load();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('إغلاق السنة المالية وترحيل الأرصدة')),
      floatingActionButton: FloatingActionButton.extended(
        backgroundColor: AppTheme.skyPrimary,
        foregroundColor: Colors.white,
        onPressed: _closeYearDialog,
        icon: const Icon(Icons.lock_clock_outlined),
        label: const Text('إغلاق سنة مالية'),
      ),
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : _error != null
              ? Center(child: Text(_error!))
              : _closings.isEmpty
                  ? const Center(child: Text('لا توجد عمليات إغلاق مالي مسجلة لهذا الفرع بعد.'))
                  : ListView.separated(
                      padding: const EdgeInsets.all(20),
                      itemCount: _closings.length,
                      separatorBuilder: (_, __) => const SizedBox(height: 12),
                      itemBuilder: (context, i) {
                        final c = _closings[i];
                        return Card(
                          child: ListTile(
                            leading: const CircleAvatar(
                              backgroundColor: AppTheme.financeBg,
                              child: Icon(Icons.sync_alt_outlined, color: AppTheme.financeFg),
                            ),
                            title: Text('${c['branch_name']} • ${c['closed_year']} ← ${c['next_year']}'),
                            subtitle: Text('طلاب مرحّلون: ${c['students_carried_count']} • إجمالي الأرصدة: ${c['total_carried_balance']}'),
                          ),
                        );
                      },
                    ),
    );
  }
}
