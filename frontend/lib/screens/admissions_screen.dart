import 'package:madar_ui/madar_ui.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import '../services/api_client.dart';
import '../widgets/catalog_dialogs.dart';

class AdmissionsScreen extends StatefulWidget {
  final int branchId;
  final List<Map<String, dynamic>> branches;
  const AdmissionsScreen({super.key, required this.branchId, required this.branches});

  @override
  State<AdmissionsScreen> createState() => _AdmissionsScreenState();
}

class _AdmissionsScreenState extends State<AdmissionsScreen> {
  final _formKey = GlobalKey<FormState>();
  final _studentNameCtrl = TextEditingController();
  final _studentNationalIdCtrl = TextEditingController();
  final _studentEmailCtrl = TextEditingController();
  final _nationalIdCtrl = TextEditingController();
  final _guardianNameCtrl = TextEditingController();
  final _guardianEmailCtrl = TextEditingController();
  final _phoneCtrl = TextEditingController();

  late int _selectedBranchId;
  List<String> _grades = [];
  List<Map<String, dynamic>> _guardians = [];
  int? _selectedExistingGuardianId;
  String? _selectedGrade;
  bool _loadingCatalog = true;
  bool _createPortalAccounts = true;
  bool _isSubmitting = false;
  Map<String, dynamic>? _matchResult;
  Map<String, dynamic>? _portalAccounts;

  @override
  void initState() {
    super.initState();
    _selectedBranchId = widget.branchId;
    _loadCatalog();
  }

  Future<void> _loadCatalog() async {
    setState(() => _loadingCatalog = true);
    try {
      final cat = await ApiClient.instance.fetchAcademicCatalog(branchId: _selectedBranchId);
      final rawGrades = List<Map<String, dynamic>>.from(cat['grades'] as List? ?? []);
      final names = rawGrades.map((g) => g['name'].toString()).toList();
      final guardians = List<Map<String, dynamic>>.from(cat['guardians'] as List? ?? []);
      if (mounted) {
        setState(() {
          _grades = names;
          _guardians = guardians;
          if (_selectedGrade == null || !_grades.contains(_selectedGrade)) {
            _selectedGrade = _grades.isNotEmpty ? _grades.first : null;
          }
        });
      }
    } catch (_) {
    } finally {
      if (mounted) setState(() => _loadingCatalog = false);
    }
  }

  @override
  void dispose() {
    _studentNameCtrl.dispose();
    _studentNationalIdCtrl.dispose();
    _studentEmailCtrl.dispose();
    _nationalIdCtrl.dispose();
    _guardianNameCtrl.dispose();
    _guardianEmailCtrl.dispose();
    _phoneCtrl.dispose();
    super.dispose();
  }

  Future<void> _submitAdmission() async {
    if (!_formKey.currentState!.validate()) return;
    if (_selectedGrade == null || _selectedGrade!.isEmpty) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('يرجى اختيار أو إضافة الصف الدراسي أولاً.')),
      );
      return;
    }
    setState(() {
      _isSubmitting = true;
      _matchResult = null;
      _portalAccounts = null;
    });

    try {
      final data = await ApiClient.instance.admitStudent({
        'branch_id': _selectedBranchId,
        'student_national_id': _studentNationalIdCtrl.text.trim().isEmpty ? null : _studentNationalIdCtrl.text.trim(),
        if (_studentEmailCtrl.text.trim().isNotEmpty) 'student_email': _studentEmailCtrl.text.trim(),
        'full_name': _studentNameCtrl.text.trim(),
        'grade_level': _selectedGrade,
        'guardian_national_id': _nationalIdCtrl.text.trim(),
        'guardian_name': _guardianNameCtrl.text.trim(),
        if (_guardianEmailCtrl.text.trim().isNotEmpty) 'guardian_email': _guardianEmailCtrl.text.trim(),
        'guardian_phone': _phoneCtrl.text.trim(),
        'create_portal_accounts': _createPortalAccounts,
      });
      if (mounted) {
        setState(() {
          _matchResult = data['sibling_match'] as Map<String, dynamic>?;
          _portalAccounts = data['portal_accounts'] as Map<String, dynamic>?;
        });
      }
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(e.toString().replaceFirst('Exception: ', ''))),
        );
      }
    } finally {
      if (mounted) setState(() => _isSubmitting = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final canChooseBranch = ApiClient.instance.isSuperAdmin && widget.branches.length > 1;

    return Scaffold(
      appBar: AppBar(title: const Text('بوابة القبول والتسجيل')),
      body: Center(
        child: ConstrainedBox(
          constraints: const BoxConstraints(maxWidth: 720),
          child: SingleChildScrollView(
            padding: const EdgeInsets.all(24),
            child: Card(
              child: Padding(
                padding: const EdgeInsets.all(24),
                child: Form(
                  key: _formKey,
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      Text('تسجيل طالب جديد', style: Theme.of(context).textTheme.headlineMedium),
                      const SizedBox(height: 6),
                      const Text('أدخل بيانات الطالب وولي الأمر لربط السجل الأكاديمي والمالي وإنشاء حسابات البوابة.'),
                      const SizedBox(height: 24),
                      if (canChooseBranch) ...[
                        DropdownButtonFormField<int>(
                          initialValue: _selectedBranchId,
                          decoration: const InputDecoration(labelText: 'الفرع'),
                          items: widget.branches
                              .map((b) => DropdownMenuItem<int>(
                                    value: int.parse(b['id'].toString()),
                                    child: Text('${b['name']} (${b['currency_code']})'),
                                  ))
                              .toList(),
                          onChanged: (v) {
                            setState(() {
                              _selectedBranchId = v ?? widget.branchId;
                              _selectedGrade = null;
                            });
                            _loadCatalog();
                          },
                        ),
                        const SizedBox(height: 16),
                      ],
                      TextFormField(
                        controller: _studentNameCtrl,
                        decoration: const InputDecoration(labelText: 'اسم الطالب الرباعي'),
                        validator: (v) => (v == null || v.trim().split(RegExp(r'\s+')).length < 2)
                            ? 'أدخل الاسم الثنائي على الأقل'
                            : null,
                      ),
                      const SizedBox(height: 16),
                      TextFormField(
                        controller: _studentNationalIdCtrl,
                        keyboardType: TextInputType.number,
                        decoration: const InputDecoration(labelText: 'الرقم الوطني للطالب'),
                      ),
                      const SizedBox(height: 16),
                      TextFormField(
                        controller: _studentEmailCtrl,
                        keyboardType: TextInputType.emailAddress,
                        decoration: const InputDecoration(labelText: 'بريد الطالب لحساب البوابة (اختياري — يولّد تلقائياً إن تُرك فارغاً)'),
                      ),
                      const SizedBox(height: 16),
                      if (_guardians.isNotEmpty) ...[
                        DropdownButtonFormField<int?>(
                          initialValue: _selectedExistingGuardianId,
                          decoration: const InputDecoration(labelText: 'اختيار ولي أمر مسجل مسبقاً للأشقاء (اختياري)'),
                          items: [
                            const DropdownMenuItem<int?>(value: null, child: Text('ولي أمر جديد (إدخال يدوي بالأسفل)')),
                            ..._guardians.map((g) => DropdownMenuItem<int?>(
                                  value: int.parse(g['id'].toString()),
                                  child: Text('${g['full_name']} (${g['national_id']})'),
                                )),
                          ],
                          onChanged: (gid) {
                            setState(() {
                              _selectedExistingGuardianId = gid;
                              if (gid != null) {
                                final g = _guardians.firstWhere((e) => int.parse(e['id'].toString()) == gid);
                                _nationalIdCtrl.text = g['national_id']?.toString() ?? '';
                                _guardianNameCtrl.text = g['full_name']?.toString() ?? '';
                                _phoneCtrl.text = g['phone']?.toString() ?? '';
                              }
                            });
                          },
                        ),
                        const SizedBox(height: 16),
                      ],
                      TextFormField(
                        controller: _nationalIdCtrl,
                        keyboardType: TextInputType.number,
                        decoration: const InputDecoration(labelText: 'الرقم الوطني لولي الأمر'),
                        validator: (v) => (v == null || v.trim().length < 6) ? 'أدخل رقماً وطنياً صحيحاً' : null,
                      ),
                      const SizedBox(height: 16),
                      TextFormField(
                        controller: _guardianNameCtrl,
                        decoration: const InputDecoration(labelText: 'اسم ولي الأمر'),
                        validator: (v) => (v == null || v.trim().isEmpty) ? 'اسم ولي الأمر مطلوب' : null,
                      ),
                      const SizedBox(height: 16),
                      TextFormField(
                        controller: _guardianEmailCtrl,
                        keyboardType: TextInputType.emailAddress,
                        decoration: const InputDecoration(labelText: 'بريد ولي الأمر لحساب البوابة (اختياري — يولّد تلقائياً)'),
                      ),
                      const SizedBox(height: 16),
                      TextFormField(
                        controller: _phoneCtrl,
                        keyboardType: TextInputType.phone,
                        decoration: const InputDecoration(labelText: 'رقم الهاتف / واتساب'),
                      ),
                      const SizedBox(height: 16),
                      Row(
                        children: [
                          Expanded(
                            child: _loadingCatalog
                                ? const LinearProgressIndicator()
                                : DropdownButtonFormField<String>(
                                    initialValue: _selectedGrade,
                                    decoration: const InputDecoration(labelText: 'المرحلة / الصف الدراسي'),
                                    items: _grades
                                        .map((g) => DropdownMenuItem<String>(value: g, child: Text(g)))
                                        .toList(),
                                    onChanged: (v) => setState(() => _selectedGrade = v),
                                    validator: (v) => (v == null || v.isEmpty) ? 'اختر الصف الدراسي' : null,
                                  ),
                          ),
                          const SizedBox(width: 8),
                          IconButton(
                            tooltip: 'إضافة صف جديد',
                            icon: Icon(Icons.add_circle_outline, color: ReviewPalette.of(context).skyPrimary),
                            onPressed: () async {
                              final added = await showQuickAddGradeDialog(context, _selectedBranchId);
                              if (added != null) {
                                await _loadCatalog();
                                if (mounted) setState(() => _selectedGrade = added);
                              }
                            },
                          ),
                        ],
                      ),
                      const SizedBox(height: 12),
                      CheckboxListTile(
                        contentPadding: EdgeInsets.zero,
                        title: const Text('إنشاء حسابات دخول تطبيق بوابة الأسرة والطالب تلقائياً'),
                        value: _createPortalAccounts,
                        onChanged: (v) => setState(() => _createPortalAccounts = v == true),
                      ),
                      const SizedBox(height: 16),
                      FilledButton(
                        onPressed: _isSubmitting ? null : _submitAdmission,
                        style: FilledButton.styleFrom(padding: const EdgeInsets.symmetric(vertical: 14)),
                        child: _isSubmitting
                            ? SizedBox(
                                height: 20,
                                width: 20,
                                child: CircularProgressIndicator(strokeWidth: 2, color: ReviewPalette.of(context).onPrimaryAction),
                              )
                            : const Text('تسجيل الطالب'),
                      ),
                      if (_matchResult != null) ...[
                        const SizedBox(height: 20),
                        _buildMatchCard(_matchResult!),
                      ],
                      if (_portalAccounts != null) ...[
                        const SizedBox(height: 12),
                        _buildPortalAccountsCard(_portalAccounts!),
                      ],
                    ],
                  ),
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }

  Widget _buildPortalAccountsCard(Map<String, dynamic> accounts) {
    final g = Map<String, dynamic>.from(accounts['guardian'] as Map? ?? {});
    final s = Map<String, dynamic>.from(accounts['student'] as Map? ?? {});

    final summary = [
      'بيانات بوابة ولي الأمر:',
      'البريد: ${g['email']}',
      if (g['temporary_password'] != null) 'كلمة المرور المؤقتة: ${g['temporary_password']}' else '(حساب ولي الأمر مفعّل مسبقاً للأشقاء)',
      '',
      'بيانات بوابة الطالب:',
      'البريد: ${s['email']}',
      if (s['temporary_password'] != null) 'كلمة المرور المؤقتة: ${s['temporary_password']}',
    ].join('\n');

    return Container(
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: ReviewPalette.of(context).financeBg,
        borderRadius: BorderRadius.circular(12),
        border: Border.all(color: ReviewPalette.of(context).skyPrimary),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            mainAxisAlignment: MainAxisAlignment.spaceBetween,
            children: [
              Text(
                'تم إنشاء بيانات دخول تطبيق البوابة',
                style: TextStyle(fontWeight: FontWeight.w700, color: ReviewPalette.of(context).navyPrimary),
              ),
              TextButton.icon(
                onPressed: () async {
                  await Clipboard.setData(ClipboardData(text: summary));
                  if (mounted) {
                    ScaffoldMessenger.of(context).showSnackBar(
                      const SnackBar(content: Text('تم نسخ بيانات الدخول لإرسالها لولي الأمر والطالب.')),
                    );
                  }
                },
                icon: const Icon(Icons.copy, size: 16),
                label: const Text('نسخ'),
              ),
            ],
          ),
          Text(summary, style: const TextStyle(fontSize: 13)),
        ],
      ),
    );
  }

  Widget _buildMatchCard(Map<String, dynamic> result) {
    final status = result['status'] as String? ?? 'new_guardian';
    final Color bgColor;
    final Color borderColor;
    final IconData icon;

    if (status == 'exact_match') {
      bgColor = ReviewPalette.of(context).academicBg;
      borderColor = ReviewPalette.of(context).academicFg;
      icon = Icons.verified_user_outlined;
    } else if (status == 'needs_review') {
      bgColor = ReviewPalette.of(context).hrBg;
      borderColor = ReviewPalette.of(context).hrFg;
      icon = Icons.warning_amber_rounded;
    } else {
      bgColor = ReviewPalette.of(context).financeBg;
      borderColor = ReviewPalette.of(context).financeFg;
      icon = Icons.person_add_alt_1_outlined;
    }

    return Container(
      padding: const EdgeInsets.all(16),
      decoration: BoxDecoration(
        color: bgColor,
        borderRadius: BorderRadius.circular(12),
        border: Border.all(color: borderColor),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Icon(icon, color: borderColor),
          const SizedBox(width: 12),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  result['message']?.toString() ?? '',
                  style: TextStyle(fontWeight: FontWeight.w600, color: ReviewPalette.of(context).navyPrimary),
                ),
                const SizedBox(height: 6),
                Text(
                  'ولي الأمر: ${result['matched_guardian']} • عدد الأبناء المسجلين: ${result['siblings_count']}',
                  style: TextStyle(fontSize: 12, color: ReviewPalette.of(context).navySecondary),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}
