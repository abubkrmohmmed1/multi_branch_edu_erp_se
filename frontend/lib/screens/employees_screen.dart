import 'package:madar_ui/madar_ui.dart';
import 'package:flutter/material.dart';
import '../services/api_client.dart';

class EmployeesScreen extends StatefulWidget {
  final int branchId;
  const EmployeesScreen({super.key, required this.branchId});

  @override
  State<EmployeesScreen> createState() => _EmployeesScreenState();
}

class _EmployeesScreenState extends State<EmployeesScreen> {
  List<Map<String, dynamic>> _employees = [];
  List<Map<String, dynamic>> _roles = [];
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
      final list = await ApiClient.instance.fetchEmployees(branchId: widget.branchId);
      final roles = await ApiClient.instance.fetchAssignableRoles();
      if (mounted) {
        setState(() {
          _employees = list;
          _roles = roles;
        });
      }
    } catch (e) {
      if (mounted) setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _showAddDialog() async {
    final nameCtrl = TextEditingController();
    final emailCtrl = TextEditingController();
    final jobCtrl = TextEditingController();
    final salaryCtrl = TextEditingController();
    final currency = ApiClient.instance.currentUser?['branch_currency']?.toString() ?? 'SDG';

    String contractType = 'full_time';
    bool createLogin = false;
    final availableRoles = _roles.where((r) => ApiClient.instance.isSuperAdmin || r['code'] != 'super_admin').toList();
    String selectedRole = availableRoles.isNotEmpty ? availableRoles.first['code'].toString() : 'teacher';

    Map<String, dynamic>? created;
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, setDialogState) => AlertDialog(
          title: const Text('إضافة ملف موظف وعقد'),
          content: SingleChildScrollView(
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                TextField(controller: nameCtrl, decoration: const InputDecoration(labelText: 'الاسم الكامل')),
                const SizedBox(height: 10),
                TextField(
                  controller: emailCtrl,
                  keyboardType: TextInputType.emailAddress,
                  decoration: const InputDecoration(labelText: 'البريد الإلكتروني (يظهر في القائمة)'),
                ),
                const SizedBox(height: 10),
                TextField(controller: jobCtrl, decoration: const InputDecoration(labelText: 'المسمى الوظيفي')),
                const SizedBox(height: 10),
                DropdownButtonFormField<String>(
                  initialValue: contractType,
                  decoration: const InputDecoration(labelText: 'نوع العقد'),
                  items: const [
                    DropdownMenuItem(value: 'full_time', child: Text('دوام كامل')),
                    DropdownMenuItem(value: 'part_time', child: Text('دوام جزئي')),
                    DropdownMenuItem(value: 'contract', child: Text('عقد مؤقت / بالساعة')),
                  ],
                  onChanged: (v) => contractType = v ?? contractType,
                ),
                const SizedBox(height: 10),
                TextField(
                  controller: salaryCtrl,
                  keyboardType: TextInputType.number,
                  decoration: InputDecoration(labelText: 'الراتب الأساسي ($currency)'),
                ),
                const SizedBox(height: 8),
                CheckboxListTile(
                  contentPadding: EdgeInsets.zero,
                  title: const Text('إنشاء حساب دخول للنظام وتعيين الدور'),
                  value: createLogin,
                  onChanged: (v) => setDialogState(() => createLogin = v == true),
                ),
                if (createLogin) ...[
                  DropdownButtonFormField<String>(
                    initialValue: selectedRole,
                    decoration: const InputDecoration(labelText: 'الدور والصلاحيات'),
                    items: availableRoles
                        .map((r) => DropdownMenuItem<String>(
                              value: r['code'].toString(),
                              child: Text('${r['display_name_ar']}'),
                            ))
                        .toList(),
                    onChanged: (v) => selectedRole = v ?? selectedRole,
                  ),
                  const SizedBox(height: 10),
                  const Text('النظام حيولّد رمز دعوة صالح لمدة 72 ساعة. سلّمه للموظف بطريقة خاصة.'),
                ],
              ],
            ),
          ),
          actions: [
            TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('إلغاء')),
            FilledButton(
              onPressed: () async {
                try {
                  created = await ApiClient.instance.createEmployee({
                    'branch_id': widget.branchId,
                    'full_name': nameCtrl.text.trim(),
                    if (emailCtrl.text.trim().isNotEmpty) 'email': emailCtrl.text.trim(),
                    'job_title': jobCtrl.text.trim(),
                    'contract_type': contractType,
                    'basic_salary': double.tryParse(salaryCtrl.text) ?? 0,
                    'currency_code': currency,
                    'hire_date': DateTime.now().toIso8601String().split('T').first,
                    if (createLogin) ...{
                      'create_login': true,
                      'role': selectedRole,
                    },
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
              child: const Text('حفظ'),
            ),
          ],
        ),
      ),
    );
    final invite = created?['invitation_code'] as String?;
    if (ok == true && invite != null && mounted) {
      await showDialog<void>(
        context: context,
        builder: (ctx) => AlertDialog(
          title: const Text('دعوة الموظف'),
          content: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              const Text('الرمز ده بيظهر مرة واحدة وصالح لمدة 72 ساعة. سلّمه للموظف بطريقة خاصة. يستخدمه مكان كلمة المرور عند أول دخول.'),
              const SizedBox(height: 12),
              SelectableText(invite, textDirection: TextDirection.ltr),
            ],
          ),
          actions: [TextButton(onPressed: () => Navigator.pop(ctx), child: const Text('تم'))],
        ),
      );
    }
    if (ok == true) _load();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('ملفات الموظفين والعقود')),
      floatingActionButton: FloatingActionButton.extended(
        backgroundColor: ReviewPalette.of(context).skyPrimary,
        foregroundColor: ReviewPalette.of(context).onPrimaryAction,
        onPressed: _showAddDialog,
        icon: const Icon(Icons.person_add_outlined),
        label: const Text('إضافة موظف'),
      ),
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : _error != null
              ? Center(child: Text(_error!))
              : _employees.isEmpty
                  ? const Center(child: Text('لا يوجد موظفون مسجلون في هذا الفرع بعد.'))
                  : ListView.separated(
                      padding: const EdgeInsets.all(20),
                      itemCount: _employees.length,
                      separatorBuilder: (_, __) => const SizedBox(height: 12),
                      itemBuilder: (context, i) {
                        final e = _employees[i];
                        final email = e['email']?.toString() ?? 'بدون بريد مسجل';
                        final roleAr = e['role_name_ar']?.toString();
                        return Card(
                          child: ListTile(
                            leading: CircleAvatar(
                              backgroundColor: ReviewPalette.of(context).hrBg,
                              child: Icon(Icons.badge_outlined, color: ReviewPalette.of(context).hrFg),
                            ),
                            title: Text('${e['full_name']} (${e['employee_code']})'),
                            subtitle: Text(
                              '$email\n${e['job_title']}${roleAr != null ? ' ($roleAr)' : ''} • الراتب: ${e['basic_salary']} ${e['currency_code']} • ${e['branch_name']}',
                            ),
                            isThreeLine: true,
                          ),
                        );
                      },
                    ),
    );
  }
}
