import 'package:madar_ui/madar_ui.dart';
import 'package:flutter/material.dart';
import '../services/api_client.dart';

class BranchesScreen extends StatefulWidget {
  const BranchesScreen({super.key});

  @override
  State<BranchesScreen> createState() => _BranchesScreenState();
}

class _BranchesScreenState extends State<BranchesScreen> {
  List<Map<String, dynamic>> _branches = [];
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
      final list = await ApiClient.instance.fetchBranches();
      if (mounted) setState(() => _branches = list);
    } catch (e) {
      if (mounted) setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _showAddDialog() async {
    final nameCtrl = TextEditingController();
    final codeCtrl = TextEditingController();
    final cityCtrl = TextEditingController();
    final countryCtrl = TextEditingController(text: 'Sudan');
    String currency = 'SDG';

    final saved = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('إضافة فرع جديد'),
        content: SingleChildScrollView(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              TextField(controller: nameCtrl, decoration: const InputDecoration(labelText: 'اسم الفرع')),
              const SizedBox(height: 10),
              TextField(controller: codeCtrl, decoration: const InputDecoration(labelText: 'رمز الفرع')),
              const SizedBox(height: 10),
              TextField(controller: cityCtrl, decoration: const InputDecoration(labelText: 'المدينة')),
              const SizedBox(height: 10),
              TextField(controller: countryCtrl, decoration: const InputDecoration(labelText: 'الدولة')),
              const SizedBox(height: 10),
              DropdownButtonFormField<String>(
                initialValue: currency,
                decoration: const InputDecoration(labelText: 'العملة'),
                items: const [
                  DropdownMenuItem(value: 'SDG', child: Text('جنيه سوداني (SDG)')),
                  DropdownMenuItem(value: 'EGP', child: Text('جنيه مصري (EGP)')),
                  DropdownMenuItem(value: 'SAR', child: Text('ريال سعودي (SAR)')),
                  DropdownMenuItem(value: 'USD', child: Text('دولار أمريكي (USD)')),
                ],
                onChanged: (v) => currency = v ?? 'SDG',
              ),
            ],
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('إلغاء')),
          FilledButton(
            onPressed: () async {
              try {
                await ApiClient.instance.createBranch({
                  'name': nameCtrl.text.trim(),
                  'code': codeCtrl.text.trim(),
                  'city': cityCtrl.text.trim(),
                  'country': countryCtrl.text.trim(),
                  'currency_code': currency,
                });
                if (ctx.mounted) Navigator.pop(ctx, true);
              } catch (e) {
                if (ctx.mounted) {
                  ScaffoldMessenger.of(ctx).showSnackBar(
                    SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
                  );
                }
              }
            },
            child: const Text('حفظ الفرع'),
          ),
        ],
      ),
    );
    if (saved == true) _load();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('إدارة الأفرع')),
      floatingActionButton: ApiClient.instance.hasPermission('branches.manage')
          ? FloatingActionButton.extended(
              backgroundColor: ReviewPalette.of(context).skyPrimary,
              foregroundColor: ReviewPalette.of(context).onPrimaryAction,
              onPressed: _showAddDialog,
              icon: const Icon(Icons.add),
              label: const Text('إضافة فرع'),
            )
          : null,
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : _error != null
              ? Center(child: Text(_error!))
              : _branches.isEmpty
                  ? const Center(child: Text('لا توجد أفرع مسجلة.'))
                  : ListView.separated(
                      padding: const EdgeInsets.all(20),
                      itemCount: _branches.length,
                      separatorBuilder: (_, __) => const SizedBox(height: 12),
                      itemBuilder: (context, index) {
                        final b = _branches[index];
                        return Card(
                          child: ListTile(
                            leading: CircleAvatar(
                              backgroundColor: ReviewPalette.of(context).financeBg,
                              child: Text(
                                b['currency_code']?.toString() ?? 'SDG',
                                style: TextStyle(fontSize: 11, fontWeight: FontWeight.bold, color: ReviewPalette.of(context).financeFg),
                              ),
                            ),
                            title: Text(b['name']?.toString() ?? ''),
                            subtitle: Text('${b['city']} • ${b['country']} • الرمز: ${b['code']}'),
                            trailing: const Chip(label: Text('نشط')),
                          ),
                        );
                      },
                    ),
    );
  }
}
