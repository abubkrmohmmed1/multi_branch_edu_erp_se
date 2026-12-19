import 'package:flutter/material.dart';
import '../services/api_client.dart';

class FiscalClosingScreen extends StatefulWidget {
  final int branchId;
  final String branchName;
  const FiscalClosingScreen({super.key, required this.branchId, required this.branchName});

  @override
  State<FiscalClosingScreen> createState() => _FiscalClosingScreenState();
}

class _FiscalClosingScreenState extends State<FiscalClosingScreen> {
  List<Map<String, dynamic>> _closings = [];
  bool _loading = true;
  bool _saving = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final list = await ApiClient.instance.fetchFiscalClosings(branchId: widget.branchId);
      if (mounted) {
        setState(() {
          _closings = list;
          _error = null;
        });
      }
    } catch (e) {
      if (mounted) setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _confirmLock() async {
    final today = DateTime.now();
    final chosen = await showDatePicker(
      context: context,
      firstDate: DateTime(2000),
      lastDate: today,
      helpText: 'اختر آخر يوم في الفترة التي تريد قفلها',
    );
    if (chosen == null || !mounted) return;
    final through = chosen.toIso8601String().split('T').first;
    var reason = '';
    var reviewed = false;
    final agreed = await showDialog<String>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, setDialogState) => AlertDialog(
          title: const Text('تأكيد قفل الترحيل'),
          content: SingleChildScrollView(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                Text('الفرع: ${widget.branchName} (#${widget.branchId}). يمنع القفل الترحيل حتى \u2066$through\u2069 شاملاً. لا ينشئ القفل قيداً أو يرحّل أرصدة.'),
                TextField(
                  maxLength: 255,
                  onChanged: (value) => setDialogState(() => reason = value.trim()),
                  decoration: const InputDecoration(labelText: 'سبب القفل'),
                ),
                CheckboxListTile(
                  title: const Text('راجعت القيود والمطابقات، بما فيها البنود التاريخية.'),
                  contentPadding: EdgeInsets.zero,
                  value: reviewed,
                  onChanged: (value) => setDialogState(() => reviewed = value ?? false),
                ),
              ],
            ),
          ),
          actions: [
            TextButton(onPressed: () => Navigator.pop(ctx), child: const Text('رجوع')),
            FilledButton(
              onPressed: !reviewed || reason.isEmpty ? null : () => Navigator.pop(ctx, reason),
              child: const Text('قفل الفترة'),
            ),
          ],
        ),
      ),
    );
    if (agreed == null || !mounted) return;
    setState(() => _saving = true);
    try {
      final response = await ApiClient.instance.lockFiscalPeriod(widget.branchId, through, agreed);
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(response['message']?.toString() ?? 'تم القفل.')));
      await _load();
    } catch (e) {
      if (mounted) ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))));
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('قفل فترات الترحيل')),
      floatingActionButton: FloatingActionButton.extended(
        onPressed: _loading || _saving || _error != null ? null : _confirmLock,
        icon: const Icon(Icons.lock_clock_outlined),
        label: const Text('قفل فترة'),
      ),
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : _error != null
              ? Center(child: Text(_error!))
              : _closings.isEmpty
                  ? const Center(child: Text('لا يوجد قفل ترحيل مسجل لهذا الفرع.'))
                  : ListView.separated(
                      padding: const EdgeInsets.all(16),
                      itemCount: _closings.length,
                      separatorBuilder: (_, __) => const SizedBox(height: 8),
                      itemBuilder: (context, i) {
                        final lock = _closings[i];
                        return Card(
                          child: ListTile(
                            leading: const Icon(Icons.lock_outline),
                            title: Text('${lock['branch_name']} • مقفل حتى \u2066${lock['locked_through']}\u2069'),
                            subtitle: Text('${lock['reason']}'),
                          ),
                        );
                      },
                    ),
    );
  }
}
