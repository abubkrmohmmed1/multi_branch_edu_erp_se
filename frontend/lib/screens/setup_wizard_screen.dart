import 'dart:convert';
import 'package:file_picker/file_picker.dart';
import 'package:flutter/material.dart';
import '../services/api_client.dart';
import '../theme/app_theme.dart';
import '../widgets/institution_logo.dart';
import 'dashboard_screen.dart';

class SetupWizardScreen extends StatefulWidget {
  final bool initialOnboarding;
  const SetupWizardScreen({super.key, this.initialOnboarding = false});

  @override
  State<SetupWizardScreen> createState() => _SetupWizardScreenState();
}

class _SetupWizardScreenState extends State<SetupWizardScreen> with SingleTickerProviderStateMixin {
  late final TabController _tabCtrl;
  final _nameCtrl = TextEditingController();
  final _logoCtrl = TextEditingController();
  final _headerSubCtrl = TextEditingController();
  Map<String, String> _coreFeatures = {};
  Map<String, bool> _enabledAddons = {};
  List<Map<String, dynamic>> _roles = [];
  List<String> _allPermissions = [];
  bool _loading = true;
  bool _saving = false;
  String? _error;

  final Map<String, String> _addonLabels = const {
    'courses': 'المواد والمقررات والواجبات (PDF + دروس)',
    'behavior': 'سجل السلوك وتنبيهات الأسرة',
    'question_bank': 'بنك الأسئلة للاختبارات',
    'transport': 'إدارة خطوط الترحيل والباصات',
    'inventory': 'المخازن الفرعية والعهد الشخصية',
    'hr_payroll': 'شؤون الموظفين والحضور بالباركود والرواتب',
    'fiscal_closing': 'إغلاق السنة المالية وترحيل الأرصدة',
    'guardian_portal': 'تطبيق وبوابة ولي الأمر',
    'student_portal': 'تطبيق وبوابة الطالب',
    'ai_assistant': 'المساعد التعليمي بالذكاء الاصطناعي (AI + PDF)',
  };

  final Map<String, String> _permLabels = const {
    'setup.manage': 'إدارة إعدادات المؤسسة والأدوار',
    'branches.view': 'عرض الأفرع',
    'branches.manage': 'إضافة وتعديل الأفرع',
    'students.view': 'عرض سجل الطلاب',
    'students.admit': 'قبول وتسجيل الطلاب',
    'students.transfer': 'نقل الطلاب بين الأفرع',
    'fees.manage': 'إدارة هياكل الرسوم',
    'invoices.view': 'عرض الفواتير والأقساط',
    'invoices.manage': 'إصدار الفواتير وتحصيل الأقساط',
    'payments.reconcile': 'المطابقة البنكية واعتماد إشعارات بنكك',
    'notices.submit': 'رفع إشعارات التحويل البنكي',
    'fiscal.close': 'إغلاق السنة المالية',
    'attendance.manage': 'رصد حضور وغياب الطلاب',
    'timetable.manage': 'إدارة الجداول الدراسية',
    'exams.manage': 'إنشاء الامتحانات وإعداد الأسئلة ورصد الدرجات',
    'exams.print': 'طباعة وحفظ أوراق الامتحانات (مكتب الامتحانات)',
    'courses.manage': 'إدارة المواد والمقررات وملفات PDF',
    'behavior.manage': 'تسجيل السلوك الطلابي',
    'questions.manage': 'إدارة بنك الأسئلة',
    'hr.manage': 'إدارة ملفات الموظفين والعقود',
    'hr.attendance': 'إدارة حضور الموظفين ونظام الباركود',
    'payroll.manage': 'إصدار مسيرات الرواتب',
    'inventory.manage': 'إدارة المخازن والعهد',
    'transport.manage': 'إدارة خطوط الترحيل',
    'ai.use': 'استخدام المساعد الذكي (AI)',
    'reports.view': 'عرض التقارير والشهادات',
    'portal.access': 'دخول بوابة الأسرة والطالب',
  };

  @override
  void initState() {
    super.initState();
    _tabCtrl = TabController(length: 2, vsync: this);
    _load();
  }

  @override
  void dispose() {
    _tabCtrl.dispose();
    _nameCtrl.dispose();
    _logoCtrl.dispose();
    _headerSubCtrl.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final data = await ApiClient.instance.fetchSetupStatus();
      if (!mounted) return;
      setState(() {
        _nameCtrl.text = data['institution_name']?.toString() ?? '';
        _logoCtrl.text = data['logo_url']?.toString() ?? '';
        _headerSubCtrl.text = data['exam_header_subtitle']?.toString() ?? '';
        _coreFeatures = Map<String, String>.from(data['core_features'] as Map? ?? {});
        final rawAddons = Map<String, dynamic>.from(data['addon_features'] as Map? ?? {});
        _enabledAddons = {
          for (final e in rawAddons.entries)
            if (e.value == true) e.key: true,
        };
        _roles = List<Map<String, dynamic>>.from(data['roles'] as List? ?? []);
        _allPermissions = List<String>.from(data['available_permissions'] as List? ?? []);
      });
    } catch (e) {
      if (mounted) {
        setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
      }
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _pickLogoFromDevice() async {
    final file = await FilePicker.pickFile(
      type: FileType.image,
    );
    if (file == null) return;

    final bytes = await file.readAsBytes();
    if (bytes.isEmpty) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(content: Text('تعذر قراءة ملف الصورة المختار.')),
        );
      }
      return;
    }
    if (bytes.length > 1024 * 1024) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(content: Text('حجم صورة الشعار يجب ألا يتجاوز 1 ميجابايت.')),
        );
      }
      return;
    }

    final ext = (file.extension ?? 'png').toLowerCase();
    final mime = switch (ext) {
      'jpg' || 'jpeg' => 'image/jpeg',
      'webp' => 'image/webp',
      'gif' => 'image/gif',
      _ => 'image/png',
    };
    final dataUri = 'data:$mime;base64,${base64Encode(bytes)}';
    if (mounted) {
      setState(() => _logoCtrl.text = dataUri);
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text('تم إرفاق الشعار (${file.name}). اضغط حفظ الهوية لتثبيته.')),
      );
    }
  }

  Future<void> _saveSetup() async {
    if (_nameCtrl.text.trim().length < 3) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('يرجى إدخال اسم المؤسسة (3 أحرف على الأقل).')),
      );
      return;
    }

    setState(() => _saving = true);
    try {
      await ApiClient.instance.configureSetup(
        institutionName: _nameCtrl.text.trim(),
        logoUrl: _logoCtrl.text.trim(),
        examHeaderSubtitle: _headerSubCtrl.text.trim(),
      );
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('تم حفظ بيانات المؤسسة والترويسة بنجاح.')),
      );
      if (widget.initialOnboarding) {
        Navigator.of(context).pushReplacement(
          MaterialPageRoute(builder: (_) => const DashboardScreen()),
        );
      }
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
        );
      }
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  Future<void> _editRoleDialog(Map<String, dynamic> role) async {
    final selected = Set<String>.from(
      (role['permissions'] as List? ?? []).map((e) => e.toString()),
    );
    final roleCode = role['code'].toString();

    final saved = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, setDialogState) => AlertDialog(
          title: Text('تخصيص صلاحيات: ${role['display_name_ar']}'),
          content: SizedBox(
            width: 460,
            height: 380,
            child: ListView(
              children: _allPermissions.map((perm) {
                return CheckboxListTile(
                  dense: true,
                  title: Text(_permLabels[perm] ?? perm),
                  subtitle: Text(perm, style: const TextStyle(fontSize: 11, color: AppTheme.navySecondary)),
                  value: selected.contains(perm),
                  onChanged: (v) {
                    setDialogState(() {
                      if (v == true) {
                        selected.add(perm);
                      } else {
                        selected.remove(perm);
                      }
                    });
                  },
                );
              }).toList(),
            ),
          ),
          actions: [
            TextButton(onPressed: () => Navigator.pop(ctx, false), child: const Text('إلغاء')),
            FilledButton(
              onPressed: () async {
                try {
                  await ApiClient.instance.updateRolePermissions(roleCode, selected.toList());
                  await ApiClient.instance.refreshMe();
                  if (ctx.mounted) Navigator.pop(ctx, true);
                } catch (e) {
                  if (ctx.mounted) {
                    ScaffoldMessenger.of(ctx).showSnackBar(
                      SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
                    );
                  }
                }
              },
              child: const Text('حفظ الصلاحيات'),
            ),
          ],
        ),
      ),
    );
    if (saved == true) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(content: Text('تم تحديث صلاحيات الدور بنجاح.')),
        );
      }
      _load();
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text('تخصيص المؤسسة والهيكل الإداري'),
        bottom: TabBar(
          controller: _tabCtrl,
          labelColor: Colors.white,
          unselectedLabelColor: Colors.white70,
          indicatorColor: Colors.white,
          tabs: const [
            Tab(text: 'الهوية والميزات المفعّلة'),
            Tab(text: 'الهيكل الإداري والأدوار'),
          ],
        ),
      ),
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : _error != null
              ? Center(
                  child: Padding(
                    padding: const EdgeInsets.all(24),
                    child: Column(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        Text(_error!, textAlign: TextAlign.center, style: const TextStyle(color: AppTheme.error)),
                        const SizedBox(height: 12),
                        FilledButton.icon(onPressed: _load, icon: const Icon(Icons.refresh), label: const Text('إعادة المحاولة')),
                      ],
                    ),
                  ),
                )
              : TabBarView(
                  controller: _tabCtrl,
                  children: [
                    // Tab 1: Branding & Active Licensed Features ONLY (hidden disabled modules)
                    ListView(
                      padding: const EdgeInsets.all(20),
                      children: [
                        TextField(
                          controller: _nameCtrl,
                          decoration: const InputDecoration(labelText: 'اسم المؤسسة التعليمية (يظهر في الدخول والتطبيقات والترويسة)'),
                        ),
                        const SizedBox(height: 14),
                        Card(
                          child: Padding(
                            padding: const EdgeInsets.all(14),
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text('شعار المؤسسة (Logo)', style: Theme.of(context).textTheme.titleMedium),
                                const SizedBox(height: 10),
                                Row(
                                  children: [
                                    InstitutionLogo(logoUrl: _logoCtrl.text, size: 60),
                                    const SizedBox(width: 14),
                                    Expanded(
                                      child: Wrap(
                                        spacing: 8,
                                        runSpacing: 8,
                                        children: [
                                          FilledButton.tonalIcon(
                                            onPressed: _pickLogoFromDevice,
                                            icon: const Icon(Icons.upload_file_outlined),
                                            label: const Text('إرفاق صورة من الجهاز'),
                                          ),
                                          if (_logoCtrl.text.trim().isNotEmpty)
                                            OutlinedButton.icon(
                                              onPressed: () => setState(() => _logoCtrl.clear()),
                                              icon: const Icon(Icons.delete_outline),
                                              label: const Text('إزالة الشعار'),
                                            ),
                                        ],
                                      ),
                                    ),
                                  ],
                                ),
                                const SizedBox(height: 10),
                                TextField(
                                  controller: _logoCtrl,
                                  onChanged: (_) => setState(() {}),
                                  decoration: const InputDecoration(
                                    labelText: 'أو أدخل رابط الشعار (اختياري)',
                                    hintText: 'https://example.com/logo.png',
                                  ),
                                ),
                              ],
                            ),
                          ),
                        ),
                        const SizedBox(height: 12),
                        TextField(
                          controller: _headerSubCtrl,
                          decoration: const InputDecoration(
                            labelText: 'العنوان الفرعي لترويسة الامتحانات والشهادات',
                            hintText: 'إدارة الشؤون الأكاديمية ومكتب الامتحانات الموحد',
                          ),
                        ),
                        const SizedBox(height: 16),
                        FilledButton(
                          onPressed: _saving ? null : _saveSetup,
                          child: _saving
                              ? const SizedBox(height: 18, width: 18, child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white))
                              : Text(widget.initialOnboarding ? 'حفظ الهوية والانتقال للنظام' : 'حفظ الهوية والترويسة'),
                        ),
                        const SizedBox(height: 24),
                        if (ApiClient.instance.institution?['license'] is Map) ...[
                          Builder(
                            builder: (context) {
                              final lic = Map<String, dynamic>.from(
                                ApiClient.instance.institution!['license'] as Map,
                              );
                              final planLabel = lic['plan_label_ar']?.toString() ?? 'تخصيص يدوي';
                              final curBranches = lic['current_branches']?.toString() ?? '0';
                              final maxBranches = lic['max_branches']?.toString() ?? 'بلا حدود';
                              final curStudents = lic['current_students']?.toString() ?? '0';
                              final maxStudents = lic['max_students']?.toString() ?? 'بلا حدود';
                              final expiresAt = lic['license_expires_at']?.toString();
                              final isExpired = lic['is_expired'] == true;
                              return Card(
                                color: AppTheme.creamSurface,
                                child: Padding(
                                  padding: const EdgeInsets.all(14),
                                  child: Column(
                                    crossAxisAlignment: CrossAxisAlignment.start,
                                    children: [
                                      Row(
                                        children: [
                                          const Icon(Icons.workspace_premium_outlined, color: AppTheme.goldAccent),
                                          const SizedBox(width: 8),
                                          Text(
                                            'الباقة والحدود المرخّصة للمؤسسة',
                                            style: Theme.of(context).textTheme.titleMedium?.copyWith(color: AppTheme.forestPrimary),
                                          ),
                                          const Spacer(),
                                          Chip(
                                            backgroundColor: AppTheme.academicBg,
                                            label: Text(planLabel, style: const TextStyle(color: AppTheme.forestPrimary, fontWeight: FontWeight.w700)),
                                          ),
                                        ],
                                      ),
                                      const SizedBox(height: 8),
                                      Wrap(
                                        spacing: 12,
                                        runSpacing: 8,
                                        children: [
                                          Chip(label: Text('الأفرع: $curBranches / $maxBranches')),
                                          Chip(label: Text('الطلاب: $curStudents / $maxStudents')),
                                          Chip(
                                            label: Text(
                                              expiresAt == null || expiresAt.isEmpty
                                                  ? 'الترخيص: دائم'
                                                  : (isExpired ? 'منتهي ($expiresAt)' : 'صالح حتى: $expiresAt'),
                                            ),
                                          ),
                                        ],
                                      ),
                                    ],
                                  ),
                                ),
                              );
                            },
                          ),
                          const SizedBox(height: 18),
                        ],
                        Text('الميزات الأساسية في نظامك', style: Theme.of(context).textTheme.titleMedium),
                        const SizedBox(height: 8),
                        Wrap(
                          spacing: 8,
                          runSpacing: 8,
                          children: _coreFeatures.values
                              .map((label) => Chip(
                                    avatar: const Icon(Icons.check_circle_outline, size: 16, color: AppTheme.academicFg),
                                    label: Text(label),
                                  ))
                              .toList(),
                        ),
                        if (_enabledAddons.isNotEmpty) ...[
                          const SizedBox(height: 20),
                          Text('الوحدات الإضافية المفعّلة في باقتك (${_enabledAddons.length})',
                              style: Theme.of(context).textTheme.titleMedium),
                          const SizedBox(height: 8),
                          ..._enabledAddons.keys.map((key) => Card(
                                child: ListTile(
                                  leading: const Icon(Icons.verified_outlined, color: AppTheme.academicFg),
                                  title: Text(_addonLabels[key] ?? key),
                                  trailing: const Chip(
                                    backgroundColor: AppTheme.academicBg,
                                    label: Text('مفعّلة', style: TextStyle(fontSize: 12, color: AppTheme.academicFg)),
                                  ),
                                ),
                              )),
                        ],
                      ],
                    ),

                    // Tab 2: Customizable Roles & Permissions
                    _roles.isEmpty
                        ? const Center(child: Text('لا توجد أدوار مسجلة بعد.'))
                        : ListView.separated(
                            padding: const EdgeInsets.all(20),
                            itemCount: _roles.length,
                            separatorBuilder: (_, __) => const SizedBox(height: 10),
                            itemBuilder: (context, i) {
                              final r = _roles[i];
                              final perms = List<String>.from(r['permissions'] as List? ?? []);
                              return Card(
                                child: ListTile(
                                  title: Text('${r['display_name_ar']} (${r['display_name_en']})'),
                                  subtitle: Text('النطاق: ${r['scope']} • الصلاحيات الممنوحة: ${perms.length}'),
                                  trailing: OutlinedButton(
                                    onPressed: () => _editRoleDialog(r),
                                    child: const Text('تخصيص'),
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
