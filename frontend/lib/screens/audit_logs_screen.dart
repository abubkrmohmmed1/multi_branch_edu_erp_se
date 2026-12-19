import 'package:madar_ui/madar_ui.dart';
import 'package:flutter/material.dart';
import '../services/api_client.dart';

class AuditLogsScreen extends StatefulWidget {
  final int? branchId;
  const AuditLogsScreen({super.key, this.branchId});

  @override
  State<AuditLogsScreen> createState() => _AuditLogsScreenState();
}

class _AuditLogsScreenState extends State<AuditLogsScreen> {
  final _searchCtrl = TextEditingController();
  bool _loading = true;
  String? _error;
  List<Map<String, dynamic>> _logs = [];
  int _total = 0;

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    _searchCtrl.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final res = await ApiClient.instance.fetchAuditLogs(
        branchId: widget.branchId,
        search: _searchCtrl.text.trim(),
      );
      if (!mounted) return;
      setState(() {
        _logs = List<Map<String, dynamic>>.from(res['data'] as List? ?? []);
        _total = int.tryParse((res['meta']?['total'] ?? _logs.length).toString()) ?? _logs.length;
        _loading = false;
      });
    } catch (e) {
      if (!mounted) return;
      setState(() {
        _error = e.toString().replaceFirst('Exception: ', '');
        _loading = false;
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text('سجل المراجعة والتدقيق'),
        actions: [
          IconButton(onPressed: _load, icon: const Icon(Icons.refresh)),
        ],
      ),
      body: Column(
        children: [
          Padding(
            padding: const EdgeInsets.all(16),
            child: Row(
              children: [
                Expanded(
                  child: TextField(
                    controller: _searchCtrl,
                    decoration: const InputDecoration(
                      labelText: 'بحث باسم المنفّذ أو الإجراء أو الكيان',
                      prefixIcon: Icon(Icons.search),
                    ),
                    onSubmitted: (_) => _load(),
                  ),
                ),
                const SizedBox(width: 8),
                FilledButton.icon(
                  onPressed: _load,
                  icon: const Icon(Icons.filter_list),
                  label: Text('تصفية ($_total)'),
                ),
              ],
            ),
          ),
          Expanded(
            child: _loading
                ? const Center(child: CircularProgressIndicator())
                : _error != null
                    ? Center(child: Text(_error!, style: TextStyle(color: ReviewPalette.of(context).error)))
                    : _logs.isEmpty
                        ? const Center(child: Text('لا توجد سجلات مراجعة مطابقة.'))
                        : ListView.separated(
                            padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 8),
                            itemCount: _logs.length,
                            separatorBuilder: (_, __) => const SizedBox(height: 8),
                            itemBuilder: (_, idx) {
                              final row = _logs[idx];
                              final actor = row['actor_name']?.toString() ?? 'النظام';
                              final role = row['actor_role']?.toString() ?? 'system';
                              final action = row['action']?.toString() ?? '';
                              final entity = '${row['entity_type'] ?? ''} #${row['entity_id'] ?? ''}';
                              final branch = row['branch_name']?.toString() ?? 'الإدارة العامة';
                              final ip = row['ip_address']?.toString() ?? '-';
                              final when = row['created_at']?.toString() ?? '';
                              final payload = row['payload']?.toString();

                              return Card(
                                child: ListTile(
                                  leading: CircleAvatar(
                                    backgroundColor: ReviewPalette.of(context).academicBg,
                                    child: Icon(Icons.history_edu, color: ReviewPalette.of(context).academicFg),
                                  ),
                                  title: Text('$actor ($role) — $action'),
                                  subtitle: Text(
                                    'الكيان: $entity • الفرع: $branch\n'
                                    'الوقت: $when • IP: $ip'
                                    '${payload != null && payload.isNotEmpty ? '\nالتفاصيل: $payload' : ''}',
                                  ),
                                  isThreeLine: true,
                                ),
                              );
                            },
                          ),
          ),
        ],
      ),
    );
  }
}
