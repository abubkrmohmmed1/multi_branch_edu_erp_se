import 'package:madar_ui/madar_ui.dart';
import 'package:flutter/material.dart';
import '../services/api_client.dart';

class InventoryScreen extends StatefulWidget {
  final int? branchId;
  const InventoryScreen({super.key, this.branchId});

  @override
  State<InventoryScreen> createState() => _InventoryScreenState();
}

class _InventoryScreenState extends State<InventoryScreen> {
  List<Map<String, dynamic>> _items = [];
  List<Map<String, dynamic>> _custodies = [];
  List<Map<String, dynamic>> _employees = [];
  int? _resolvedBranchId;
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
      final items = await ApiClient.instance.fetchInventoryItems(branchId: widget.branchId);
      final custodies = await ApiClient.instance.fetchCustodies(branchId: widget.branchId);
      final employees = await ApiClient.instance.fetchEmployees(branchId: widget.branchId);

      int? branchId = widget.branchId ?? ApiClient.instance.activeBranchId;
      if (branchId == null) {
        final branches = await ApiClient.instance.fetchBranches();
        if (branches.isNotEmpty) branchId = int.parse(branches.first['id'].toString());
      }

      if (mounted) {
        setState(() {
          _items = items;
          _custodies = custodies;
          _employees = employees;
          _resolvedBranchId = branchId;
        });
      }
    } catch (e) {
      if (mounted) setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _showAddItemDialog() async {
    if (_resolvedBranchId == null) return;
    final nameCtrl = TextEditingController();
    final qtyCtrl = TextEditingController(text: '20');
    final minCtrl = TextEditingController(text: '5');
    final priceCtrl = TextEditingController(text: '0');
    String category = 'supplies';
    final currency = ApiClient.instance.currentUser?['branch_currency']?.toString() ?? 'SDG';

    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('إضافة صنف للمستودع'),
        content: SingleChildScrollView(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              TextField(controller: nameCtrl, decoration: const InputDecoration(labelText: 'اسم الصنف')),
              const SizedBox(height: 10),
              DropdownButtonFormField<String>(
                initialValue: category,
                decoration: const InputDecoration(labelText: 'التصنيف'),
                items: const [
                  DropdownMenuItem(value: 'books', child: Text('كتب ومذكرات')),
                  DropdownMenuItem(value: 'uniform', child: Text('زي مدرسي')),
                  DropdownMenuItem(value: 'supplies', child: Text('لوازم ومعدات')),
                ],
                onChanged: (v) => category = v ?? category,
              ),
              const SizedBox(height: 10),
              TextField(controller: qtyCtrl, keyboardType: TextInputType.number, decoration: const InputDecoration(labelText: 'الكمية الافتتاحية')),
              const SizedBox(height: 10),
              TextField(controller: minCtrl, keyboardType: TextInputType.number, decoration: const InputDecoration(labelText: 'حد التنبيه الأدنى')),
              const SizedBox(height: 10),
              TextField(controller: priceCtrl, keyboardType: TextInputType.number, decoration: InputDecoration(labelText: 'سعر الوحدة ($currency)')),
            ],
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('إلغاء')),
          FilledButton(
            onPressed: () async {
              try {
                await ApiClient.instance.createInventoryItem({
                  'branch_id': _resolvedBranchId,
                  'name': nameCtrl.text.trim(),
                  'category': category,
                  'quantity_on_hand': int.tryParse(qtyCtrl.text) ?? 0,
                  'min_threshold': int.tryParse(minCtrl.text) ?? 0,
                  'unit_price': double.tryParse(priceCtrl.text) ?? 0,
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
            child: const Text('حفظ الصنف'),
          ),
        ],
      ),
    );
    if (ok == true) _load();
  }

  Future<void> _showIssueDialog(Map<String, dynamic> item) async {
    final qtyCtrl = TextEditingController(text: '1');
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text('صرف كمية — ${item['name']}'),
        content: TextField(
          controller: qtyCtrl,
          keyboardType: TextInputType.number,
          decoration: InputDecoration(labelText: 'الكمية المصروفة (المتاح: ${item['quantity_on_hand']})'),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('إلغاء')),
          FilledButton(
            onPressed: () async {
              try {
                await ApiClient.instance.issueInventoryItem(
                  int.parse(item['id'].toString()),
                  int.tryParse(qtyCtrl.text) ?? 0,
                );
                if (ctx.mounted) Navigator.pop(ctx, true);
              } catch (e) {
                if (ctx.mounted) {
                  ScaffoldMessenger.of(ctx).showSnackBar(
                    SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
                  );
                }
              }
            },
            child: const Text('تأكيد الصرف'),
          ),
        ],
      ),
    );
    if (ok == true) _load();
  }

  Future<void> _showAssignCustodyDialog() async {
    if (_resolvedBranchId == null || _employees.isEmpty) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('يجب تسجيل موظف واحد على الأقل لإسناد عهدة.')),
      );
      return;
    }

    int selectedEmpId = int.parse(_employees.first['id'].toString());
    final assetCtrl = TextEditingController();
    final notesCtrl = TextEditingController();

    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('إسناد عهدة أصل لموظف'),
        content: SingleChildScrollView(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              DropdownButtonFormField<int>(
                initialValue: selectedEmpId,
                decoration: const InputDecoration(labelText: 'الموظف المستلم'),
                items: _employees
                    .map((e) => DropdownMenuItem<int>(
                          value: int.parse(e['id'].toString()),
                          child: Text('${e['full_name']} (${e['job_title']})'),
                        ))
                    .toList(),
                onChanged: (v) => selectedEmpId = v ?? selectedEmpId,
              ),
              const SizedBox(height: 10),
              TextField(controller: assetCtrl, decoration: const InputDecoration(labelText: 'اسم الأصل (مثال: حاسوب محمول)')),
              const SizedBox(height: 10),
              TextField(controller: notesCtrl, decoration: const InputDecoration(labelText: 'ملاحظات (اختياري)')),
            ],
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('إلغاء')),
          FilledButton(
            onPressed: () async {
              try {
                await ApiClient.instance.assignCustody({
                  'branch_id': _resolvedBranchId,
                  'employee_id': selectedEmpId,
                  'asset_name': assetCtrl.text.trim(),
                  'assigned_date': DateTime.now().toIso8601String().split('T').first,
                  if (notesCtrl.text.trim().isNotEmpty) 'notes': notesCtrl.text.trim(),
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
            child: const Text('إسناد العهدة'),
          ),
        ],
      ),
    );
    if (ok == true) _load();
  }

  Future<void> _returnCustody(int custodyId) async {
    try {
      await ApiClient.instance.returnCustody(custodyId);
      _load();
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
      appBar: AppBar(
        title: const Text('المخازن والعهد الشخصية'),
        actions: [
          IconButton(
            tooltip: 'إسناد عهدة لموظف',
            onPressed: _showAssignCustodyDialog,
            icon: const Icon(Icons.assignment_ind_outlined),
          ),
        ],
      ),
      floatingActionButton: FloatingActionButton.extended(
        backgroundColor: ReviewPalette.of(context).skyPrimary,
        foregroundColor: ReviewPalette.of(context).onPrimaryAction,
        onPressed: _showAddItemDialog,
        icon: const Icon(Icons.add_box_outlined),
        label: const Text('إضافة صنف'),
      ),
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : _error != null
              ? Center(child: Text(_error!))
              : ListView(
                  padding: const EdgeInsets.all(20),
                  children: [
                    Text('أرصدة المستودعات (${_items.length})', style: Theme.of(context).textTheme.titleMedium),
                    const SizedBox(height: 10),
                    if (_items.isEmpty)
                      const Text('لا توجد أصناف مسجلة في المستودع بعد.')
                    else
                      ..._items.map((item) {
                        final low = item['is_low_stock'] == true;
                        return Card(
                          child: ListTile(
                            leading: CircleAvatar(
                              backgroundColor: low ? ReviewPalette.of(context).hrBg : ReviewPalette.of(context).inventoryBg,
                              child: Icon(Icons.inventory_2_outlined, color: low ? ReviewPalette.of(context).hrFg : ReviewPalette.of(context).inventoryFg),
                            ),
                            title: Text('${item['name']} (${item['sku']})'),
                            subtitle: Text('الرصيد الحالي: ${item['quantity_on_hand']} • الحد الأدنى: ${item['min_threshold']}'),
                            trailing: Wrap(
                              spacing: 8,
                              crossAxisAlignment: WrapCrossAlignment.center,
                              children: [
                                Chip(label: Text(low ? 'تحت الحد الأدنى' : 'متوفر')),
                                OutlinedButton(
                                  onPressed: () => _showIssueDialog(item),
                                  child: const Text('صرف'),
                                ),
                              ],
                            ),
                          ),
                        );
                      }),
                    const SizedBox(height: 20),
                    Row(
                      mainAxisAlignment: MainAxisAlignment.spaceBetween,
                      children: [
                        Text('العهد الشخصية للأصول (${_custodies.length})', style: Theme.of(context).textTheme.titleMedium),
                        TextButton.icon(
                          onPressed: _showAssignCustodyDialog,
                          icon: const Icon(Icons.add),
                          label: const Text('إسناد عهدة'),
                        ),
                      ],
                    ),
                    const SizedBox(height: 10),
                    if (_custodies.isEmpty)
                      const Text('لا توجد عهد شخصية مسجلة بعد.')
                    else
                      ..._custodies.map((c) {
                        final returned = c['status'] == 'returned';
                        return Card(
                          child: ListTile(
                            leading: CircleAvatar(
                              backgroundColor: ReviewPalette.of(context).academicBg,
                              child: Icon(Icons.laptop_chromebook_outlined, color: ReviewPalette.of(context).academicFg),
                            ),
                            title: Text('${c['asset_name']} (${c['asset_tag']})'),
                            subtitle: Text('الموظف: ${c['employee_name']}'),
                            trailing: returned
                                ? const Chip(label: Text('مسترجعة'))
                                : OutlinedButton(
                                    onPressed: () => _returnCustody(int.parse(c['id'].toString())),
                                    child: const Text('استرجاع'),
                                  ),
                          ),
                        );
                      }),
                  ],
                ),
    );
  }
}
