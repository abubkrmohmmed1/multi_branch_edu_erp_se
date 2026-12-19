import 'package:madar_ui/madar_ui.dart';
import 'package:flutter/material.dart';
import '../services/api_client.dart';

class TransportScreen extends StatefulWidget {
  final int branchId;
  const TransportScreen({super.key, required this.branchId});

  @override
  State<TransportScreen> createState() => _TransportScreenState();
}

class _TransportScreenState extends State<TransportScreen> {
  List<Map<String, dynamic>> _routes = [];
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
      final list = await ApiClient.instance.fetchTransportRoutes(branchId: widget.branchId);
      if (mounted) setState(() => _routes = list);
    } catch (e) {
      if (mounted) setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _showAddDialog() async {
    final nameCtrl = TextEditingController();
    final driverCtrl = TextEditingController();
    final phoneCtrl = TextEditingController();
    final plateCtrl = TextEditingController();
    final feeCtrl = TextEditingController();
    final currency = ApiClient.instance.currentUser?['branch_currency']?.toString() ?? 'SDG';

    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('إضافة خط ترحيل / باص مدرسي'),
        content: SingleChildScrollView(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              TextField(controller: nameCtrl, decoration: const InputDecoration(labelText: 'اسم الخط / المسار')),
              const SizedBox(height: 10),
              TextField(controller: driverCtrl, decoration: const InputDecoration(labelText: 'اسم السائق')),
              const SizedBox(height: 10),
              TextField(controller: phoneCtrl, decoration: const InputDecoration(labelText: 'هاتف السائق')),
              const SizedBox(height: 10),
              TextField(controller: plateCtrl, decoration: const InputDecoration(labelText: 'رقم اللوحة')),
              const SizedBox(height: 10),
              TextField(controller: feeCtrl, keyboardType: TextInputType.number, decoration: const InputDecoration(labelText: 'الرسوم الشهرية')),
            ],
          ),
        ),
        actions: [
          TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('إلغاء')),
          FilledButton(
            onPressed: () async {
              try {
                await ApiClient.instance.createTransportRoute({
                  'branch_id': widget.branchId,
                  'route_name': nameCtrl.text.trim(),
                  'driver_name': driverCtrl.text.trim(),
                  'driver_phone': phoneCtrl.text.trim(),
                  'vehicle_plate': plateCtrl.text.trim(),
                  'monthly_fee': double.tryParse(feeCtrl.text) ?? 0,
                  'currency_code': currency,
                });
                if (ctx.mounted) Navigator.pop(ctx, true);
              } catch (e) {
                if (ctx.mounted) ScaffoldMessenger.of(ctx).showSnackBar(SnackBar(content: Text(e.toString())));
              }
            },
            child: const Text('حفظ الخط'),
          ),
        ],
      ),
    );
    if (ok == true) _load();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('إدارة خطوط الترحيل والباصات')),
      floatingActionButton: FloatingActionButton.extended(
        backgroundColor: ReviewPalette.of(context).skyPrimary,
        foregroundColor: ReviewPalette.of(context).onPrimaryAction,
        onPressed: _showAddDialog,
        icon: const Icon(Icons.directions_bus_outlined),
        label: const Text('إضافة خط ترحيل'),
      ),
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : _error != null
              ? Center(child: Text(_error!))
              : _routes.isEmpty
                  ? const Center(child: Text('لا توجد خطوط ترحيل مسجلة لهذا الفرع بعد.'))
                  : ListView.separated(
                      padding: const EdgeInsets.all(20),
                      itemCount: _routes.length,
                      separatorBuilder: (_, __) => const SizedBox(height: 12),
                      itemBuilder: (context, i) {
                        final r = _routes[i];
                        return Card(
                          child: ListTile(
                            leading: CircleAvatar(
                              backgroundColor: ReviewPalette.of(context).hrBg,
                              child: Icon(Icons.directions_bus_outlined, color: ReviewPalette.of(context).hrFg),
                            ),
                            title: Text('${r['route_name']} (${r['vehicle_plate']})'),
                            subtitle: Text('السائق: ${r['driver_name']} • ${r['driver_phone']} • الاشتراك: ${r['monthly_fee']} ${r['currency_code']}'),
                          ),
                        );
                      },
                    ),
    );
  }
}
