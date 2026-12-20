import 'dart:async';
import 'dart:math';

import 'package:flutter/material.dart';

import '../services/api_client.dart';
import '../widgets/catalog_dialogs.dart';

String _requestId() {
  final random = Random.secure();
  final bytes = List.generate(16, (_) => random.nextInt(256));
  bytes[6] = (bytes[6] & 0x0f) | 0x40;
  bytes[8] = (bytes[8] & 0x3f) | 0x80;
  final hex =
      bytes.map((byte) => byte.toRadixString(16).padLeft(2, '0')).join();
  return '${hex.substring(0, 8)}-${hex.substring(8, 12)}-${hex.substring(12, 16)}-${hex.substring(16, 20)}-${hex.substring(20)}';
}

class AdmissionsScreen extends StatefulWidget {
  final int branchId;
  final List<Map<String, dynamic>> branches;
  const AdmissionsScreen({
    super.key,
    required this.branchId,
    required this.branches,
  });

  @override
  State<AdmissionsScreen> createState() => _AdmissionsScreenState();
}

class _AdmissionsScreenState extends State<AdmissionsScreen> {
  final _form = GlobalKey<FormState>();
  final _studentName = TextEditingController();
  final _studentIdentity = TextEditingController();
  final _previews = <String, bool?>{};
  GlobalKey<_ParentCardState> _father = GlobalKey<_ParentCardState>();
  GlobalKey<_ParentCardState> _mother = GlobalKey<_ParentCardState>();
  late int _branch = widget.branchId;
  List<String> _grades = [];
  String? _grade;
  String? _catalogError;
  bool _loading = true;
  int _catalogVersion = 0;
  bool _saving = false;
  String? _error;
  Map<String, dynamic>? _pending;
  Map<String, dynamic>? _registered;

  @override
  void initState() {
    super.initState();
    _loadGrades();
  }

  Future<void> _loadGrades({String? preferred}) async {
    final version = ++_catalogVersion;
    final branch = _branch;
    setState(() {
      _loading = true;
      _catalogError = null;
    });
    try {
      final grades = await ApiClient.instance.fetchAdmissionGrades(branch);
      if (!mounted || version != _catalogVersion) return;
      setState(() {
        _grades = grades.toSet().toList();
        final desired = preferred ?? _grade;
        _grade = _grades.contains(desired) ? desired : null;
        _loading = false;
      });
    } catch (error) {
      if (!mounted || version != _catalogVersion) return;
      setState(() {
        _catalogError = error is AdmissionApiError
            ? error.message
            : 'تعذر جلب الصفوف الدراسية.';
        _loading = false;
      });
    }
  }

  void _resetParents() {
    _father = GlobalKey<_ParentCardState>();
    _mother = GlobalKey<_ParentCardState>();
    _previews.clear();
  }

  Future<void> _submit() async {
    if (_saving || _registered != null) return;
    final retryingUncertain = _pending != null;
    if (_pending == null) {
      if (!_form.currentState!.validate() || _grade == null) return;
      final father = _father.currentState?.payload;
      final mother = _mother.currentState?.payload;
      if (father == null ||
          mother == null ||
          father['mode'] == 'unavailable' && mother['mode'] == 'unavailable') {
        setState(
          () => _error =
              'اختر أو أضف ملفاً لأحد الوالدين على الأقل، وسجّل سبب غياب الآخر عند الحاجة.',
        );
        return;
      }
      _pending = {
        'branch_id': _branch,
        'full_name': _studentName.text.trim(),
        if (_studentIdentity.text.trim().isNotEmpty)
          'student_national_id': _studentIdentity.text.trim(),
        'grade_level': _grade,
        'request_key': _requestId(),
        'parents': {'father': father, 'mother': mother},
      };
    }
    setState(() {
      _saving = true;
      _error = null;
    });
    try {
      final result = await ApiClient.instance.admitStudent(_pending!);
      if (result['student_id'] is! int ||
          result['created'] is! bool ||
          result['academic_code'] is! String ||
          result['has_siblings'] is! bool) {
        throw const FormatException('Invalid admission result');
      }
      if (!mounted) return;
      setState(() {
        _registered = result;
        _pending = null;
      });
    } catch (error) {
      if (!mounted) return;
      setState(() {
        if (error is AdmissionApiError &&
            (error.statusCode == 422 ||
                !retryingUncertain &&
                    const [400, 401, 403, 404, 429]
                        .contains(error.statusCode))) {
          _pending = null;
          _error = error.message;
        } else {
          _error =
              'لم نتأكد من نتيجة الحفظ. أعد المحاولة بنفس البيانات لتفادي التسجيل المكرر.';
        }
      });
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  void dispose() {
    _studentName.dispose();
    _studentIdentity.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final chooseBranch =
        ApiClient.instance.isSuperAdmin && widget.branches.length > 1;
    final locked = _pending != null || _registered != null;
    final preview = _previews.values;
    final theme = Theme.of(context);
    return Scaffold(
      appBar: AppBar(title: const Text('القبول والتسجيل')),
      body: SafeArea(
        child: Center(
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 720),
            child: SingleChildScrollView(
              keyboardDismissBehavior: ScrollViewKeyboardDismissBehavior.onDrag,
              padding: const EdgeInsets.fromLTRB(16, 12, 16, 24),
              child: Form(
                key: _form,
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  spacing: 16,
                  children: [
                    Text(
                      'تسجيل طالب جديد',
                      style: theme.textTheme.headlineSmall,
                    ),
                    if (_registered == null) ...[
                      if (chooseBranch)
                        DropdownButtonFormField<int>(
                          initialValue: _branch,
                          isExpanded: true,
                          decoration: const InputDecoration(labelText: 'الفرع'),
                          items: widget.branches
                              .map(
                                (branch) => DropdownMenuItem(
                                  value: int.parse(branch['id'].toString()),
                                  child: Text(
                                    branch['name'].toString(),
                                    overflow: TextOverflow.ellipsis,
                                  ),
                                ),
                              )
                              .toList(),
                          onChanged: locked
                              ? null
                              : (value) {
                                  if (value == null || value == _branch) return;
                                  setState(() {
                                    _branch = value;
                                    _grade = null;
                                    _grades = [];
                                    _error = null;
                                    _resetParents();
                                  });
                                  _loadGrades();
                                },
                        ),
                      TextFormField(
                        key: const ValueKey('student-name'),
                        enabled: !locked,
                        controller: _studentName,
                        maxLength: 180,
                        decoration: const InputDecoration(
                          labelText: 'اسم الطالب',
                          counterText: '',
                        ),
                        validator: (v) => (v ?? '').trim().length < 4
                            ? 'أدخل اسم الطالب كاملاً.'
                            : null,
                      ),
                      TextFormField(
                        enabled: !locked,
                        controller: _studentIdentity,
                        maxLength: 32,
                        keyboardType: TextInputType.number,
                        decoration: const InputDecoration(
                          labelText: 'الرقم الوطني للطالب (اختياري)',
                          counterText: '',
                        ),
                      ),
                      if (_loading) const LinearProgressIndicator(),
                      if (_catalogError != null)
                        Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(_catalogError!),
                            TextButton(
                              onPressed: _loadGrades,
                              child: const Text('إعادة جلب الصفوف'),
                            ),
                          ],
                        ),
                      if (!_loading && _catalogError == null)
                        Row(
                          children: [
                            Expanded(
                              child: DropdownButtonFormField<String>(
                                key: ValueKey(
                                    'grades-$_branch-$_catalogVersion'),
                                initialValue: _grade,
                                isExpanded: true,
                                decoration: const InputDecoration(
                                  labelText: 'الصف',
                                ),
                                items: _grades
                                    .map(
                                      (grade) => DropdownMenuItem(
                                        value: grade,
                                        child: Text(
                                          grade,
                                          overflow: TextOverflow.ellipsis,
                                        ),
                                      ),
                                    )
                                    .toList(),
                                onChanged: locked
                                    ? null
                                    : (value) => setState(() => _grade = value),
                                validator: (value) =>
                                    value == null ? 'اختر الصف.' : null,
                              ),
                            ),
                            if (ApiClient.instance
                                .hasPermission('students.admit'))
                              IconButton(
                                tooltip: 'إضافة صف جديد',
                                onPressed: locked
                                    ? null
                                    : () async {
                                        final branch = _branch;
                                        final grade =
                                            await showQuickAddGradeDialog(
                                          context,
                                          branch,
                                        );
                                        if (mounted &&
                                            branch == _branch &&
                                            grade != null) {
                                          await _loadGrades(preferred: grade);
                                        }
                                      },
                                icon: const Icon(Icons.add_circle_outline),
                              ),
                          ],
                        ),
                      for (final (role, label, key) in [
                        ('father', 'الأب', _father),
                        ('mother', 'الأم', _mother),
                      ])
                        _ParentCard(
                          key: key,
                          branch: _branch,
                          role: role,
                          label: label,
                          locked: locked,
                          onPreview: (value) => setState(() {
                            if (value == null) {
                              _previews.remove(role);
                            } else {
                              _previews[role] = value;
                            }
                          }),
                        ),
                      if (_registered == null && preview.contains(true))
                        const _AdmissionNotice('يوجد إخوة مسجلون في المؤسسة.'),
                      if (_error != null)
                        _AdmissionNotice(_error!, error: true),
                    ],
                    if (_registered case final result?) ...[
                      _AdmissionNotice(
                        result['created'] == true
                            ? 'تم تسجيل الطالب.'
                            : 'الطالب مسجّل بالفعل.',
                      ),
                      SelectableText(
                        result['academic_code'] as String,
                        textDirection: TextDirection.ltr,
                      ),
                      if (result['has_siblings'] == true)
                        const _AdmissionNotice('يوجد إخوة مسجلون في المؤسسة.'),
                      const Text(
                        'اختيار الأب أو الأم لا يفتح حساباً في بوابة الأسرة.',
                      ),
                      OutlinedButton(
                        onPressed: () {
                          setState(() {
                            _studentName.clear();
                            _studentIdentity.clear();
                            _registered = null;
                            _error = null;
                            _resetParents();
                          });
                        },
                        child: const Text('تسجيل طالب آخر'),
                      ),
                    ] else
                      FilledButton(
                        onPressed: _saving || _loading || _catalogError != null
                            ? null
                            : _submit,
                        child: Text(
                          _saving
                              ? 'جاري الحفظ…'
                              : _pending != null
                                  ? 'إعادة محاولة الحفظ'
                                  : 'تسجيل الطالب',
                        ),
                      ),
                  ],
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }
}

class _AdmissionNotice extends StatelessWidget {
  const _AdmissionNotice(this.message, {this.error = false});
  final String message;
  final bool error;

  @override
  Widget build(BuildContext context) {
    final colors = Theme.of(context).colorScheme;
    return Semantics(
      liveRegion: true,
      child: DecoratedBox(
        decoration: BoxDecoration(
          color: error ? colors.errorContainer : colors.secondaryContainer,
          borderRadius: BorderRadius.circular(12),
        ),
        child: Padding(
          padding: const EdgeInsets.all(12),
          child: Text(
            message,
            style: TextStyle(
              color:
                  error ? colors.onErrorContainer : colors.onSecondaryContainer,
            ),
          ),
        ),
      ),
    );
  }
}

class _ParentCard extends StatefulWidget {
  const _ParentCard({
    super.key,
    required this.branch,
    required this.role,
    required this.label,
    required this.locked,
    required this.onPreview,
  });
  final int branch;
  final String role;
  final String label;
  final bool locked;
  final ValueChanged<bool?> onPreview;

  @override
  State<_ParentCard> createState() => _ParentCardState();
}

class _ParentCardState extends State<_ParentCard> {
  static const _kinds = {
    'name': 'الاسم',
    'identity': 'الرقم الوطني',
    'phone': 'الهاتف',
    'email': 'البريد',
  };
  static const _reasons = {
    'deceased': 'متوفي',
    'separated': 'منفصلين',
    'other': 'أخرى',
  };
  static const _signals = {
    'name_prefix': 'تطابق بالاسم، راجع الصلة قبل الاختيار',
    'similar_name': 'اسم شبيه، راجع الصلة قبل الاختيار',
    'identity': 'مطابقة مؤكدة بالرقم الوطني',
    'identity_legacy':
        'تطابق الرقم الوطني في سجل سابق بلا بلد موثّق؛ راجع الوثيقة',
    'identity_review': 'الرقم الوطني مطابق لأكثر من سجل ويحتاج مراجعة',
    'phone': 'تطابق كامل في رقم الهاتف',
    'partial_phone': 'هاتف ناقص أو تطابق جزئي، راجع الرقم الكامل',
    'email': 'تطابق بالبريد الإلكتروني',
  };
  final _query = TextEditingController();
  final _country = TextEditingController(text: 'SD');
  final _name = TextEditingController();
  final _identity = TextEditingController();
  final _phone = TextEditingController();
  final _email = TextEditingController();
  final _reason = TextEditingController();
  String _kind = 'name';
  String? _mode;
  String? _choice;
  Map<String, dynamic>? _selected;
  List<Map<String, dynamic>> _results = [];
  String? _searchStatus;
  String? _previewError;
  bool _completePhone = false;
  int _lookupVersion = 0;
  int _selectionVersion = 0;
  Timer? _debounce;

  String get _countryCode =>
      _country.text.trim().isEmpty ? 'SD' : _country.text.trim().toUpperCase();

  Map<String, dynamic>? get payload => switch (_mode) {
        'existing' => {
            'mode': 'existing',
            'token': _selected!['token'],
            if (_completePhone) ...{
              'complete_phone': true,
              'phone': _phone.text.trim(),
            },
          },
        'new' => {
            'mode': 'new',
            'country': _countryCode,
            'name': _name.text.trim(),
            if (_identity.text.trim().isNotEmpty)
              'national_id': _identity.text.trim(),
            if (_phone.text.trim().isNotEmpty) 'phone': _phone.text.trim(),
            if (_email.text.trim().isNotEmpty) 'email': _email.text.trim(),
          },
        'unavailable' => {
            'mode': 'unavailable',
            'reason_choice': _choice,
            if (_choice == 'other') 'reason': _reason.text.trim(),
          },
        _ => null,
      };

  void _setMode(String? mode, [Map<String, dynamic>? row]) {
    _debounce?.cancel();
    _lookupVersion++;
    final version = ++_selectionVersion;
    setState(() {
      _mode = mode;
      _selected = row;
      _results = [];
      _searchStatus = null;
      _previewError = null;
      _completePhone = false;
      _phone.clear();
      _choice = null;
      _reason.clear();
      if (mode == 'new' && _name.text.isEmpty && _kind == 'name') {
        _name.text = _query.text.trim();
      }
    });
    widget.onPreview(null);
    if (row != null) _preview(row['token'] as String, version);
  }

  Future<void> _preview(String token, int version) async {
    try {
      final result = await ApiClient.instance.previewAdmissionSiblings(
        branch: widget.branch,
        relationship: widget.role,
        token: token,
      );
      if (mounted && version == _selectionVersion) widget.onPreview(result);
    } catch (_) {
      if (mounted && version == _selectionVersion) {
        setState(
          () => _previewError =
              'تعذر التحقق من وجود إخوة الآن. سيُعاد التحقق عند الحفظ.',
        );
      }
    }
  }

  void _search() {
    _setMode(null);
    final version = _lookupVersion;
    final query = _query.text.trim();
    final kind = _kind;
    final country = _countryCode;
    if (query.length < (kind == 'name' ? 3 : 4)) return;
    if (!RegExp(r'^[A-Z]{2}$').hasMatch(country)) {
      setState(() => _searchStatus = 'اكتب رمز بلد من حرفين، مثل SD.');
      return;
    }
    setState(() => _searchStatus = 'جاري البحث…');
    _debounce = Timer(const Duration(milliseconds: 350), () async {
      try {
        final rows = await ApiClient.instance.searchAdmissionGuardians(
          branch: widget.branch,
          kind: kind,
          query: query,
          country: country,
        );
        if (!mounted || widget.locked || version != _lookupVersion) return;
        setState(() {
          _results = rows.take(8).toList();
          _searchStatus = rows.isEmpty
              ? 'ما لقينا ملف مطابق. جرّب كتابة أخرى أو اختار «تسجيل جديد».'
              : 'راجع النتائج واختار الملف المطابق.';
        });
      } catch (error) {
        if (!mounted || widget.locked || version != _lookupVersion) return;
        setState(
          () => _searchStatus = error is AdmissionApiError
              ? error.message
              : 'تعذر البحث. حاول مرة أخرى.',
        );
      }
    });
  }

  @override
  void dispose() {
    _debounce?.cancel();
    for (final controller in [
      _query,
      _country,
      _name,
      _identity,
      _phone,
      _email,
      _reason,
    ]) {
      controller.dispose();
    }
    super.dispose();
  }

  Widget _field(
    TextEditingController controller,
    String label,
    int limit, {
    TextInputType? keyboard,
    String? Function(String?)? validate,
    Key? key,
  }) =>
      TextFormField(
        key: key,
        enabled: !widget.locked,
        controller: controller,
        maxLength: limit,
        keyboardType: keyboard,
        textDirection: keyboard == TextInputType.phone ||
                keyboard == TextInputType.emailAddress ||
                keyboard == TextInputType.number
            ? TextDirection.ltr
            : null,
        autovalidateMode: AutovalidateMode.onUserInteraction,
        decoration: InputDecoration(labelText: label, counterText: ''),
        validator: validate,
      );

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Card.outlined(
      margin: EdgeInsets.zero,
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          spacing: 12,
          children: [
            Text(widget.label, style: theme.textTheme.titleLarge),
            if (_mode == null) ...[
              TextField(
                key: ValueKey('${widget.role}-search'),
                enabled: !widget.locked,
                controller: _query,
                maxLength: 180,
                keyboardType: switch (_kind) {
                  'phone' => TextInputType.phone,
                  'identity' => TextInputType.number,
                  'email' => TextInputType.emailAddress,
                  _ => TextInputType.name,
                },
                onChanged: (_) => _search(),
                decoration: InputDecoration(
                  labelText: 'البحث: ${_kinds[_kind]}',
                  counterText: '',
                  prefixIcon: const Icon(Icons.search),
                ),
              ),
              ExpansionTile(
                tilePadding: EdgeInsets.zero,
                childrenPadding: const EdgeInsets.only(bottom: 4),
                title: const Text('خيارات البحث'),
                children: [
                  DropdownButtonFormField<String>(
                    initialValue: _kind,
                    isExpanded: true,
                    decoration: const InputDecoration(
                      labelText: 'البحث باستخدام',
                    ),
                    items: _kinds.entries
                        .map(
                          (entry) => DropdownMenuItem(
                            value: entry.key,
                            child: Text(entry.value),
                          ),
                        )
                        .toList(),
                    onChanged: widget.locked
                        ? null
                        : (value) {
                            if (value == null || value == _kind) return;
                            setState(() => _kind = value);
                            _search();
                          },
                  ),
                  if (_kind != 'name') ...[
                    const SizedBox(height: 10),
                    TextField(
                      enabled: !widget.locked,
                      controller: _country,
                      maxLength: 2,
                      textCapitalization: TextCapitalization.characters,
                      textDirection: TextDirection.ltr,
                      onChanged: (_) => _search(),
                      decoration: const InputDecoration(
                        labelText: 'رمز البلد',
                        hintText: 'SD',
                        counterText: '',
                      ),
                    ),
                  ],
                ],
              ),
              if (_searchStatus != null)
                Semantics(liveRegion: true, child: Text(_searchStatus!)),
              for (final row in _results)
                OutlinedButton(
                  onPressed: !widget.locked &&
                          row['token'] is String &&
                          (row['token'] as String).isNotEmpty &&
                          row['reason'] != 'identity_review'
                      ? () => _setMode('existing', row)
                      : null,
                  style: OutlinedButton.styleFrom(
                    alignment: AlignmentDirectional.centerStart,
                    padding: const EdgeInsets.all(12),
                    shape: RoundedRectangleBorder(
                        borderRadius: BorderRadius.circular(12)),
                  ),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    spacing: 4,
                    children: [
                      Text(row['name']?.toString() ?? ''),
                      if (_signals[row['reason']] case final signal?)
                        Text(signal),
                      if (row['phone_end'] is String &&
                          (row['phone_end'] as String).length == 3)
                        Text('هاتف ينتهي بـ ${row['phone_end']}'),
                      if (row['identity_end'] is String &&
                          (row['identity_end'] as String).length == 3)
                        Text('هوية تنتهي بـ ${row['identity_end']}'),
                    ],
                  ),
                ),
              Wrap(
                spacing: 8,
                runSpacing: 4,
                children: [
                  OutlinedButton(
                    onPressed: widget.locked ? null : () => _setMode('new'),
                    child: const Text('تسجيل جديد'),
                  ),
                  TextButton(
                    onPressed:
                        widget.locked ? null : () => _setMode('unavailable'),
                    child: const Text('لا يوجد'),
                  ),
                ],
              ),
            ] else ...[
              if (_mode == 'existing') ...[
                _AdmissionNotice(
                  'تم اختيار ${_selected!['name']}. راجع الصلة قبل الحفظ.',
                ),
                if (_previewError != null) Text(_previewError!),
                CheckboxListTile(
                  contentPadding: EdgeInsets.zero,
                  title: const Text('الرقم ناقص، تأكيد الرقم الكامل'),
                  value: _completePhone,
                  onChanged: widget.locked
                      ? null
                      : (value) =>
                          setState(() => _completePhone = value == true),
                ),
                if (_completePhone)
                  _field(
                    _phone,
                    'الرقم الكامل',
                    30,
                    keyboard: TextInputType.phone,
                    validate: (v) =>
                        (v ?? '').trim().isEmpty ? 'اكتب الرقم الكامل.' : null,
                  ),
              ],
              if (_mode == 'new') ...[
                const _AdmissionNotice('تسجيل جديد'),
                _field(
                  _name,
                  'الاسم الكامل',
                  180,
                  validate: (v) =>
                      (v ?? '').trim().isEmpty ? 'اكتب الاسم الكامل.' : null,
                ),
                _field(
                  _identity,
                  'الرقم الوطني (اختياري)',
                  32,
                  keyboard: TextInputType.number,
                ),
                _field(
                  _phone,
                  'الهاتف (اختياري)',
                  30,
                  keyboard: TextInputType.phone,
                ),
                ExpansionTile(
                  tilePadding: EdgeInsets.zero,
                  title: const Text('مزيد'),
                  children: [
                    _field(
                      _email,
                      'البريد الإلكتروني (اختياري)',
                      150,
                      keyboard: TextInputType.emailAddress,
                    ),
                    const SizedBox(height: 12),
                    _field(
                      _country,
                      'رمز البلد',
                      2,
                      validate: (_) =>
                          RegExp(r'^[A-Z]{2}$').hasMatch(_countryCode)
                              ? null
                              : 'اكتب رمز بلد من حرفين.',
                    ),
                  ],
                ),
              ],
              if (_mode == 'unavailable') ...[
                DropdownButtonFormField<String>(
                  key: ValueKey('${widget.role}-reason'),
                  initialValue: _choice,
                  isExpanded: true,
                  decoration: const InputDecoration(labelText: 'السبب'),
                  items: _reasons.entries
                      .map(
                        (entry) => DropdownMenuItem(
                          value: entry.key,
                          child: Text(entry.value),
                        ),
                      )
                      .toList(),
                  onChanged: widget.locked
                      ? null
                      : (value) => setState(() {
                            _choice = value;
                            if (value != 'other') _reason.clear();
                          }),
                  validator: (value) => value == null ? 'اختر السبب.' : null,
                ),
                if (_choice == 'other')
                  _field(
                    _reason,
                    'اكتب السبب',
                    180,
                    validate: (v) =>
                        (v ?? '').trim().length < 2 ? 'اكتب السبب.' : null,
                  ),
              ],
              if (!widget.locked)
                Align(
                  alignment: AlignmentDirectional.centerStart,
                  child: TextButton(
                    onPressed: () => _setMode(null),
                    child: const Text('تغيير الاختيار'),
                  ),
                ),
            ],
          ],
        ),
      ),
    );
  }
}
