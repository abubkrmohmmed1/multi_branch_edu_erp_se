import 'package:flutter/material.dart';

import '../services/api_client.dart';
import 'admin_academic_schedule_screen.dart';
import 'admissions_screen.dart';

typedef AcademicSetupLoad = Future<Map<String, dynamic>> Function(
    Map<String, dynamic>);
typedef AcademicSetupWrite = Future<Map<String, dynamic>> Function(
    String, Map<String, dynamic>);

typedef _Row = Map<String, dynamic>;

class AcademicSetupScreen extends StatefulWidget {
  const AcademicSetupScreen({super.key, this.branchId, this.load, this.write});

  final int? branchId;
  final AcademicSetupLoad? load;
  final AcademicSetupWrite? write;

  @override
  State<AcademicSetupScreen> createState() => _AcademicSetupScreenState();
}

class _AcademicSetupScreenState extends State<AcademicSetupScreen> {
  static const _steps = [
    'المراحل',
    'الصفوف',
    'السنة والفترات',
    'الفصول',
    'المواد',
    'الإسناد',
    'المراجعة والتفعيل'
  ];
  static const _statuses = {
    'draft': 'مسودة',
    'active': 'مفعّلة',
    'closed': 'مقفولة'
  };
  _Row _data = {};
  int? _branch, _year, _section, _stage, _grade;
  int _step = 0, _request = 0, _assignmentPage = 1;
  bool _loading = true, _saving = false, _ready = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    _branch = widget.branchId;
    _reload();
  }

  static int? _id(Object? raw) => raw == null ? null : int.tryParse('$raw');
  static _Row _object(Object? raw) => raw is Map ? _Row.from(raw) : {};
  static List<_Row> _rows(Object? raw) =>
      raw is List ? raw.map(_object).toList() : [];
  int? _rowId(_Row row) => _id(row['id']);
  List<_Row> _list(String key) => _rows(_data[key]);
  String _text(_Row row, String key) => row[key]?.toString() ?? '';
  bool _flag(_Row row, String key) => row[key] == true || row[key] == 1;
  bool _can(String key) => _flag(_object(_data['access']), key);
  bool get _teaching => _step == 4 || _step == 5;
  _Row get _yearRow => _object(_data['year']);
  bool get _yearWritable => _year != null && _yearRow['state'] != 'closed';
  List<_Row> get _scopedGrades => _list('grades')
      .where((g) => _stage == null || _id(g['academic_stage_id']) == _stage)
      .toList();
  List<_Row> get _scopedSections => _list('sections')
      .where((s) =>
          !_flag(s, 'archived') &&
          (_grade != null
              ? _id(s['grade_id']) == _grade
              : (_stage == null || _id(s['academic_stage_id']) == _stage)))
      .toList();
  _Row get _sectionRow => _scopedSections
      .firstWhere((s) => _rowId(s) == _section, orElse: () => {});
  List<int> get _allowedSteps => [
        0,
        1,
        2,
        3,
        if (_can('teach')) ...[4, 5],
        if (_can('settings')) 6
      ];

  _Row _scope() => {
        if (_branch != null) 'branch_id': _branch,
        if (_year != null) 'year': _year,
        if (_section != null && _teaching) 'section': _section,
        'tab': _teaching ? 'teaching' : 'setup',
        if (_teaching && _assignmentPage > 1) 'page': _assignmentPage,
      };

  Future<void> _reload() async {
    final request = ++_request;
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final data = await (widget.load ??
          ApiClient.instance.fetchAcademicSetup)(_scope());
      if (!mounted || request != _request) return;
      setState(() {
        _data = data;
        _ready = true;
        _branch = _id(data['branch']);
        _year = _rowId(_yearRow);
        if (_teaching) {
          final first =
              _scopedSections.isEmpty ? null : _rowId(_scopedSections.first);
          final response = _id(data['sectionId']);
          if (_scopedSections.any((row) => _rowId(row) == response)) {
            _section = response;
          } else if (_section == null && first != null) {
            _section = first;
          }
        }
        _loading = false;
      });
      if (_teaching && _section != null && _section != _id(data['sectionId'])) {
        await _reload();
      }
    } catch (e) {
      if (!mounted || request != _request) return;
      setState(() {
        _loading = false;
        _error = _message(e);
      });
    }
  }

  Future<void> _navigate(int step) async {
    final wasTeaching = _teaching;
    setState(() {
      _step = step;
      if (_teaching && !_scopedSections.any((row) => _rowId(row) == _section)) {
        _section =
            _scopedSections.isEmpty ? null : _rowId(_scopedSections.first);
      }
    });
    if (_teaching != wasTeaching) await _reload();
  }

  String _message(Object error) =>
      error.toString().replaceFirst('Exception: ', '');
  void _note(String text) =>
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(content: Text(text)));

  Future<void> _commit(String action, _Row payload) async {
    if (_saving || _loading || _error != null || _branch == null) return;
    setState(() => _saving = true);
    try {
      final scope = _scope()..remove('page');
      final result =
          await (widget.write ?? ApiClient.instance.changeAcademicSetup)(
              action, {...scope, ...payload});
      if (!mounted) return;
      final target = _object(result['context']);
      if (action == 'year') {
        _year = _id(target['year']);
        _section = null;
      }
      if (action == 'archive') _section = null;
      _note(result['message']?.toString() ?? 'اتحفظ التغيير.');
      await _reload();
    } catch (e) {
      if (mounted) _note(_message(e));
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  Future<void> _editor(String title, String action, List<_Input> fields,
      {_Row constants = const {}}) async {
    final values = await showDialog<_Row>(
        context: context,
        builder: (_) => _SetupDialog(title: title, fields: fields));
    if (mounted && values != null) {
      await _commit(action, {...constants, ...values});
    }
  }

  Future<void> _confirm(String title, String body, String action,
      {_Row constants = const {}}) async {
    final accepted = await showDialog<bool>(
        context: context,
        builder: (dialog) => Directionality(
              textDirection: TextDirection.rtl,
              child: AlertDialog(
                  title: Text(title),
                  content: Text(body),
                  actions: [
                    TextButton(
                        onPressed: () => Navigator.pop(dialog, false),
                        child: const Text('رجوع')),
                    FilledButton(
                        onPressed: () => Navigator.pop(dialog, true),
                        child: Text(title)),
                  ]),
            ));
    if (mounted && accepted == true) await _commit(action, constants);
  }

  Widget _selector(
      String title, int? value, List<_Row> rows, ValueChanged<int?> onChange,
      {String key = 'name', String? empty}) {
    final valid = rows.any((row) => _rowId(row) == value);
    return DropdownButtonFormField<int>(
      key: ValueKey('$title-$value-${rows.length}'),
      isExpanded: true,
      initialValue: valid ? value : null,
      hint: Text(empty ?? 'اختار $title', overflow: TextOverflow.ellipsis),
      decoration: InputDecoration(labelText: title),
      items: rows
          .map((r) => DropdownMenuItem<int>(
              value: _rowId(r),
              child: Text(_text(r, key), overflow: TextOverflow.ellipsis)))
          .toList(),
      onChanged: _loading || _saving || rows.isEmpty ? null : onChange,
    );
  }

  Widget _panel(String title, List<Widget> children,
          {Widget? action, String? note}) =>
      Card(
        margin: const EdgeInsets.only(bottom: 12),
        child: Padding(
            padding: const EdgeInsets.all(14),
            child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Wrap(
                      alignment: WrapAlignment.spaceBetween,
                      crossAxisAlignment: WrapCrossAlignment.center,
                      spacing: 8,
                      runSpacing: 6,
                      children: [
                        Text(title,
                            style: Theme.of(context).textTheme.titleLarge),
                        if (action != null) action,
                      ]),
                  if (note != null)
                    Padding(
                        padding: const EdgeInsets.only(top: 8),
                        child: Text(note)),
                  if (children.isNotEmpty) const SizedBox(height: 10),
                  ...children,
                ])),
      );

  List<Widget> _stageStep() => [
        _panel(
            'المراحل الدراسية',
            [
              for (final stage in _list('stages'))
                ListTile(
                  contentPadding: EdgeInsets.zero,
                  title: Text(_text(stage, 'name')),
                  subtitle: Text(
                      '${_list('grades').where((g) => _id(g['academic_stage_id']) == _rowId(stage)).length} صف في الفرع'),
                  trailing: const Icon(Icons.chevron_left),
                  onTap: () {
                    setState(() {
                      _stage = _rowId(stage);
                      _grade = null;
                      _section = null;
                    });
                    _navigate(1);
                  },
                ),
            ],
            action: _can('global')
                ? FilledButton.tonalIcon(
                    icon: const Icon(Icons.add),
                    label: const Text('إضافة مرحلة'),
                    onPressed: () => _editor('إضافة مرحلة للمؤسسة', 'stage',
                        const [_Input('stage_name', 'اسم المرحلة', limit: 60)]))
                : null,
            note:
                'نفس المراحل لكل الفروع. الصفوف والفصول والإسناد تخص الفرع المختار.')
      ];

  List<Widget> _gradeStep() {
    final stages = _list('stages');
    final entries =
        stages.map((s) => MapEntry(_rowId(s)!, _text(s, 'name'))).toList();
    return [
      _panel(
          'الصفوف داخل المرحلة',
          [
            _selector(
                'المرحلة',
                _stage,
                stages,
                (id) => setState(() {
                      _stage = id;
                      _grade = null;
                      _section = null;
                    })),
            if (_stage != null)
              Align(
                  alignment: AlignmentDirectional.centerStart,
                  child: TextButton(
                      onPressed: () => setState(() {
                            _stage = null;
                            _grade = null;
                            _section = null;
                          }),
                      child: const Text('عرض كل الصفوف'))),
            if (_scopedGrades.isEmpty)
              const Padding(
                  padding: EdgeInsets.symmetric(vertical: 12),
                  child: Text('ما في صفوف هنا لسه.')),
            for (final grade in _scopedGrades)
              Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
                ListTile(
                    contentPadding: EdgeInsets.zero,
                    title: Text(_text(grade, 'name')),
                    subtitle: Text(grade['academic_stage_id'] == null
                        ? 'بدون تصنيف · ${_text(grade, 'stage')}'
                        : _text(grade, 'stage')),
                    trailing: const Icon(Icons.chevron_left),
                    onTap: () {
                      setState(() {
                        _grade = _rowId(grade);
                        _section = null;
                      });
                      _navigate(3);
                    }),
                if (_can('settings'))
                  TextButton(
                      onPressed: () =>
                          _editor('تحديد مرحلة الصف', 'classify-grade', [
                            _Input('academic_stage_id', 'المرحلة',
                                choices: entries,
                                initial: _id(grade['academic_stage_id']))
                          ], constants: {
                            'grade_id': _rowId(grade)
                          }),
                      child: const Text('تحديد المرحلة')),
                const Divider(height: 10),
              ]),
          ],
          action: _can('settings') && stages.isNotEmpty
              ? FilledButton.tonalIcon(
                  icon: const Icon(Icons.add),
                  label: const Text('إضافة صف'),
                  onPressed: () => _editor('إضافة صف دراسي', 'grade', [
                        const _Input('grade_name', 'اسم الصف', limit: 80),
                        _Input('academic_stage_id', 'المرحلة',
                            choices: entries, initial: _stage),
                      ]))
              : null)
    ];
  }

  List<_Input> _dateFields({_Row values = const {}}) => [
        _Input('starts_on', 'البداية',
            text: _text(values, 'starts_on'), date: true),
        _Input('ends_on', 'النهاية',
            text: _text(values, 'ends_on'), date: true),
      ];

  List<Widget> _yearStep() => [
        _panel(
            'السنة والفترات الدراسية',
            [
              if (_year == null) const Text('لسه ما في سنة متجهزة للفرع.'),
              if (_year != null) ...[
                Text(
                    '${_text(_yearRow, 'starts_on')} ← ${_text(_yearRow, 'ends_on')}',
                    textDirection: TextDirection.ltr,
                    textAlign: TextAlign.right),
                if (_can('settings') && _yearRow['state'] == 'draft')
                  OutlinedButton(
                      onPressed: () => _editor('تعديل التواريخ', 'year-dates',
                          _dateFields(values: _yearRow)),
                      child: const Text('تعديل تواريخ المسودة')),
                if (_list('periods').isEmpty)
                  const Text('لسه ما في فترات دراسية.'),
                for (final period in _list('periods'))
                  ListTile(
                      contentPadding: EdgeInsets.zero,
                      title: Text(_text(period, 'name')),
                      subtitle: Text(
                          '${_text(period, 'starts_on')} – ${_text(period, 'ends_on')}',
                          textDirection: TextDirection.ltr,
                          textAlign: TextAlign.right)),
                if (_can('settings') && _yearWritable)
                  OutlinedButton.icon(
                      icon: const Icon(Icons.add),
                      onPressed: () => _editor('إضافة فترة دراسية', 'period', [
                            const _Input('name', 'اسم الفترة', limit: 80),
                            ..._dateFields()
                          ]),
                      label: const Text('إضافة فترة')),
              ],
            ],
            action: _can('settings')
                ? FilledButton.tonalIcon(
                    icon: const Icon(Icons.add),
                    label: const Text('تجهيز سنة'),
                    onPressed: () => _editor('تجهيز سنة للفرع', 'year', [
                          const _Input('name', 'اسم السنة (مثال: 2026-2027)',
                              limit: 16),
                          ..._dateFields()
                        ]))
                : null,
            note: 'التجهيز ما بفعّل السنة. تقدر ترجع للخطوات حسب الحاجة.')
      ];

  List<Widget> _sectionStep() => [
        _panel(
            'الفصول في السنة',
            [
              if (_year == null)
                const Text('جهّز السنة أول في خطوة السنة والفترات.')
              else ...[
                _selector(
                    'الصف',
                    _grade,
                    _scopedGrades,
                    (id) => setState(() {
                          _grade = id;
                          _section = null;
                        })),
                if (_grade != null)
                  TextButton(
                      onPressed: () => setState(() {
                            _grade = null;
                            _section = null;
                          }),
                      child: const Text('كل فصول المرحلة')),
                if (_scopedSections.isEmpty)
                  const Padding(
                      padding: EdgeInsets.symmetric(vertical: 10),
                      child: Text('ما في فصول هنا لسه.')),
                for (final section in _scopedSections)
                  ListTile(
                    contentPadding: EdgeInsets.zero,
                    title: Text(
                        '${_text(section, 'grade')} · ${_text(section, 'name')}'),
                    subtitle: Text(_text(section, 'grade_stage')),
                    onTap: _can('teach')
                        ? () {
                            _section = _rowId(section);
                            _navigate(4);
                          }
                        : null,
                    trailing: _can('settings') && _yearWritable
                        ? IconButton(
                            tooltip: 'أرشفة الفصل',
                            icon: const Icon(Icons.archive_outlined),
                            onPressed: () => _confirm(
                                'أرشفة الفصل',
                                'حيختفي الفصل من الإعداد النشط، من غير حذف سجله. النظام بيرفض الأرشفة لو في قيد أو إسناد لسه مربوط بيه.',
                                'archive',
                                constants: {'section': _rowId(section)}))
                        : _can('teach')
                            ? const Icon(Icons.chevron_left)
                            : null,
                  ),
              ],
            ],
            action: _can('settings') &&
                    _yearWritable &&
                    _scopedGrades.isNotEmpty
                ? FilledButton.tonalIcon(
                    icon: const Icon(Icons.add),
                    label: const Text('إضافة فصل'),
                    onPressed: () => _editor('إضافة فصل', 'section', [
                          _Input('grade_id', 'الصف',
                              initial: _grade,
                              choices: _scopedGrades
                                  .map((r) =>
                                      MapEntry(_rowId(r)!, _text(r, 'name')))
                                  .toList()),
                          const _Input('name', 'اسم الفصل', limit: 48),
                        ]))
                : null,
            note: 'الفصل بيأخذ مرحلة الصف، وما بتختار المرحلة تاني.')
      ];

  List<Widget> _teachingStep({required bool assignments}) {
    final selected = _sectionRow;
    final subjects = selected.isEmpty ? <_Row>[] : _list('subjects');
    final teachers = selected.isEmpty ? <_Row>[] : _list('teachers');
    final canWrite = _yearWritable && selected.isNotEmpty;
    final results = _object(_data['assignments']);
    final rows = selected.isEmpty ? <_Row>[] : _rows(results['data']);
    return [
      _panel(
          assignments ? 'إسناد المعلمين' : 'المواد لكل صف',
          [
            _selector(
                'الفصل',
                _section,
                _scopedSections
                    .map((s) => {
                          ...s,
                          'label': '${_text(s, 'grade')} · ${_text(s, 'name')}'
                        })
                    .toList(), (id) {
              _section = id;
              _assignmentPage = 1;
              _reload();
            }, key: 'label'),
            if (selected.isEmpty)
              const Padding(
                  padding: EdgeInsets.only(top: 12),
                  child: Text('اختار فصل من السنة والصف المعروضين.')),
            if (!assignments) ...[
              if (selected.isNotEmpty && subjects.isEmpty)
                const Padding(
                    padding: EdgeInsets.only(top: 12),
                    child: Text('ما في مواد لهذا الصف والسنة.')),
              for (final subject in subjects)
                ListTile(
                    contentPadding: EdgeInsets.zero,
                    title: Text(_text(subject, 'name'))),
            ] else ...[
              if (selected.isNotEmpty && rows.isEmpty)
                const Padding(
                    padding: EdgeInsets.only(top: 12),
                    child: Text('ما في إسناد لهذا الفصل.')),
              for (final assignment in rows)
                ListTile(
                  contentPadding: EdgeInsets.zero,
                  title: Text(
                      '${_text(assignment, 'subject')} · ${_text(assignment, 'full_name')}'),
                  subtitle: Text(
                      '${_text(assignment, 'starts_on')} إلى قبل ${_text(assignment, 'ends_before')}${_flag(assignment, 'has_teacher_login') ? '' : '\nما في حساب معلم مرتبط بملف الموظف.'}'),
                  trailing: canWrite &&
                          _text(assignment, 'ends_before')
                                  .compareTo(_text(_data, 'today')) >
                              0
                      ? IconButton(
                          tooltip: 'إنهاء الإسناد بتاريخ',
                          icon: const Icon(Icons.event_busy),
                          onPressed: () => _editor('إنهاء الإسناد بتاريخ',
                                  'end-assignment', const [
                                _Input('ends_before', 'أول يوم بدون إسناد',
                                    date: true)
                              ], constants: {
                                'assignment': _rowId(assignment)
                              }))
                      : null,
                ),
              if (_assignmentPage > 1 || results['next_page_url'] != null)
                Wrap(spacing: 10, children: [
                  if (_assignmentPage > 1)
                    TextButton(
                        onPressed: () {
                          _assignmentPage--;
                          _reload();
                        },
                        child: const Text('السابق')),
                  if (results['next_page_url'] != null)
                    TextButton(
                        onPressed: () {
                          _assignmentPage++;
                          _reload();
                        },
                        child: const Text('المزيد')),
                ]),
              if (_can('global') &&
                  canWrite &&
                  _list('otherTeachers').isNotEmpty)
                OutlinedButton(
                    onPressed: () =>
                        _editor('إتاحة معلم للفرع', 'teacher-branch', [
                          _Input('employee', 'المعلم',
                              choices: _list('otherTeachers')
                                  .map((r) => MapEntry(_rowId(r)!,
                                      '${_text(r, 'full_name')} · ${_text(r, 'branch')}'))
                                  .toList()),
                        ]),
                    child: const Text('إتاحة معلم من فرع تاني')),
            ],
          ],
          note: assignments
              ? 'الإسناد للفصل والمادة، خلال المدة المحددة.'
              : 'المادة تُجهّز لكل فصول الصف في السنة دي.',
          action: canWrite &&
                  (!assignments || (subjects.isNotEmpty && teachers.isNotEmpty))
              ? FilledButton.tonalIcon(
                  icon: const Icon(Icons.add),
                  label: Text(assignments ? 'إضافة إسناد' : 'إضافة مادة'),
                  onPressed: () => assignments
                      ? _editor('إسناد معلم للمادة', 'assign', [
                          _Input('subject', 'المادة',
                              choices: subjects
                                  .map((r) =>
                                      MapEntry(_rowId(r)!, _text(r, 'name')))
                                  .toList()),
                          _Input('employee', 'المعلم',
                              choices: teachers
                                  .map((r) => MapEntry(_rowId(r)!,
                                      '${_text(r, 'full_name')} · ${_text(r, 'employee_code')}'))
                                  .toList()),
                          const _Input('starts_on', 'بداية الإسناد',
                              date: true),
                          const _Input('ends_before', 'أول يوم بدون إسناد',
                              date: true),
                        ])
                      : _editor('إضافة مادة للصف', 'subject',
                          const [_Input('name', 'اسم المادة', limit: 120)]),
                )
              : null)
    ];
  }

  List<Widget> _activationStep() {
    final review = _object(_data['reviewState']);
    const impact =
        'التفعيل يخص الفرع ده. السنة السابقة بتتقفل ويتثبّت القيد المجهّز، من غير ترفيع تلقائي لبقية الطلاب. سنة الرسوم ما بتتغيّر هنا.';
    return [
      _panel('راجع قبل تفعيل السنة', [
        Text(
            'الفصول غير المؤرشفة: ${_list('sections').where((s) => !_flag(s, 'archived')).length}'),
        Text('القيود المجهزة: ${_data['plansCount'] ?? 0}'),
        if ((_id(review['unlinked_assignments']) ?? 0) > 0)
          TextButton(
              onPressed: () => _navigate(5),
              child: Text(
                  'راجع ${review['unlinked_assignments']} إسناد بدون حساب معلم مرتبط')),
        const SizedBox(height: 8),
        const Text(impact),
        const SizedBox(height: 8),
        if (_yearRow['state'] == 'active') ...[
          const Text('السنة دي مفعّلة للفرع.'),
          if (_branch != null &&
              ApiClient.instance.hasPermission('students.admit'))
            OutlinedButton(
                onPressed: () => Navigator.of(context).push(MaterialPageRoute(
                    builder: (_) => AdmissionsScreen(
                        branchId: _branch!, branches: _list('branches')))),
                child: const Text('القيد والتسجيل')),
          if (_branch != null &&
              ApiClient.instance.hasPermission('timetable.manage'))
            OutlinedButton(
                onPressed: () => Navigator.of(context).push(MaterialPageRoute(
                    builder: (_) =>
                        AdminAcademicScheduleScreen(initialBranch: _branch))),
                child: const Text('الجدول والحضور')),
        ] else if (!_flag(review, 'eligible'))
          Text(_text(review, 'reason')),
        if (_flag(review, 'eligible') && _can('settings'))
          FilledButton(
              onPressed: () => _confirm('تفعيل السنة', impact, 'activate',
                  constants: {'confirm': true}),
              child: const Text('مراجعة التفعيل')),
      ])
    ];
  }

  @override
  Widget build(BuildContext context) {
    final stepIndex = _allowedSteps.indexOf(_step);
    return Directionality(
        textDirection: TextDirection.rtl,
        child: Scaffold(
          appBar: AppBar(title: const Text('الإعداد الأكاديمي')),
          body: SafeArea(
              child: RefreshIndicator(
                  onRefresh: _reload,
                  child: ListView(
                      padding: const EdgeInsets.all(14),
                      physics: const AlwaysScrollableScrollPhysics(),
                      children: [
                        if (_loading || _saving)
                          const LinearProgressIndicator(),
                        if (_error != null)
                          _panel('ما قدرنا نحمّل الإعداد', [
                            Text(_error!),
                            OutlinedButton(
                                onPressed: _reload,
                                child: const Text('حاول تاني'))
                          ]),
                        if (_ready && _error == null) ...[
                          _panel('نطاق العمل', [
                            _selector('الفرع', _branch, _list('branches'),
                                (id) {
                              _branch = id;
                              _year = null;
                              _grade = null;
                              _section = null;
                              _assignmentPage = 1;
                              _reload();
                            }),
                            const SizedBox(height: 8),
                            _selector(
                                'السنة المعروضة',
                                _year,
                                _list('years')
                                    .map((y) => {
                                          ...y,
                                          'label':
                                              '\u2066${_text(y, 'name')}\u2069 · ${_statuses[y['state']] ?? ''}'
                                        })
                                    .toList(), (id) {
                              _year = id;
                              _section = null;
                              _assignmentPage = 1;
                              _reload();
                            }, key: 'label', empty: 'ما في سنة متجهزة'),
                          ]),
                          _selector(
                              'خطوة الإعداد',
                              _step,
                              _allowedSteps
                                  .map((i) => {
                                        'id': i,
                                        'name': '${i + 1}. ${_steps[i]}'
                                      })
                                  .toList(), (step) {
                            if (step != null) _navigate(step);
                          }),
                          const SizedBox(height: 12),
                          if (!_loading && !_saving) ...[
                            ...switch (_step) {
                              0 => _stageStep(),
                              1 => _gradeStep(),
                              2 => _yearStep(),
                              3 => _sectionStep(),
                              4 => _teachingStep(assignments: false),
                              5 => _teachingStep(assignments: true),
                              _ => _activationStep()
                            },
                            Wrap(
                                alignment: WrapAlignment.spaceBetween,
                                spacing: 8,
                                runSpacing: 8,
                                children: [
                                  if (stepIndex > 0)
                                    OutlinedButton(
                                        onPressed: () => _navigate(
                                            _allowedSteps[stepIndex - 1]),
                                        child: Text(
                                            'السابق: ${_steps[_allowedSteps[stepIndex - 1]]}')),
                                  if (stepIndex >= 0 &&
                                      stepIndex < _allowedSteps.length - 1)
                                    FilledButton(
                                        onPressed: () => _navigate(
                                            _allowedSteps[stepIndex + 1]),
                                        child: Text(
                                            'التالي: ${_steps[_allowedSteps[stepIndex + 1]]}')),
                                ]),
                          ],
                        ],
                      ]))),
        ));
  }
}

class _Input {
  const _Input(this.key, this.label,
      {this.limit,
      this.choices,
      this.initial,
      this.text = '',
      this.date = false});
  final String key, label, text;
  final int? limit, initial;
  final List<MapEntry<int, String>>? choices;
  final bool date;
}

class _SetupDialog extends StatefulWidget {
  const _SetupDialog({required this.title, required this.fields});
  final String title;
  final List<_Input> fields;
  @override
  State<_SetupDialog> createState() => _SetupDialogState();
}

class _SetupDialogState extends State<_SetupDialog> {
  final _form = GlobalKey<FormState>();
  final _controllers = <String, TextEditingController>{};
  final _values = <String, dynamic>{};

  @override
  void initState() {
    super.initState();
    for (final f in widget.fields) {
      if (f.choices == null) {
        _controllers[f.key] = TextEditingController(text: f.text);
      } else if (f.choices!.any((item) => item.key == f.initial)) {
        _values[f.key] = f.initial;
      }
    }
  }

  @override
  void dispose() {
    for (final c in _controllers.values) {
      c.dispose();
    }
    super.dispose();
  }

  Future<void> _pick(_Input field) async {
    final c = _controllers[field.key]!;
    final date = await showDatePicker(
        context: context,
        initialDate: DateTime.tryParse(c.text) ?? DateTime.now(),
        firstDate: DateTime(2000),
        lastDate: DateTime(2201));
    if (mounted && date != null) {
      c.text = date.toIso8601String().substring(0, 10);
    }
  }

  @override
  Widget build(BuildContext context) => Directionality(
      textDirection: TextDirection.rtl,
      child: AlertDialog(
        title: Text(widget.title),
        content: SizedBox(
            width: 440,
            child: Form(
                key: _form,
                child: SingleChildScrollView(
                    child: Column(mainAxisSize: MainAxisSize.min, children: [
                  for (final f in widget.fields)
                    Padding(
                      padding: const EdgeInsets.only(bottom: 12),
                      child: f.choices != null
                          ? DropdownButtonFormField<int>(
                              isExpanded: true,
                              initialValue: _values[f.key] as int?,
                              decoration: InputDecoration(labelText: f.label),
                              items: f.choices!
                                  .map((x) => DropdownMenuItem<int>(
                                      value: x.key,
                                      child: Text(x.value,
                                          overflow: TextOverflow.ellipsis)))
                                  .toList(),
                              validator: (value) =>
                                  value == null ? 'اختار ${f.label}' : null,
                              onChanged: (value) => _values[f.key] = value)
                          : TextFormField(
                              controller: _controllers[f.key],
                              maxLength: f.limit,
                              readOnly: f.date,
                              textDirection: f.date
                                  ? TextDirection.ltr
                                  : TextDirection.rtl,
                              onTap: f.date ? () => _pick(f) : null,
                              decoration: InputDecoration(
                                  labelText: f.label,
                                  suffixIcon: f.date
                                      ? const Icon(Icons.calendar_month)
                                      : null),
                              validator: (value) => (value ?? '').trim().isEmpty
                                  ? 'الحقل مطلوب'
                                  : null),
                    ),
                ])))),
        actions: [
          TextButton(
              onPressed: () => Navigator.pop(context),
              child: const Text('إلغاء')),
          FilledButton(
              onPressed: () {
                if (_form.currentState?.validate() == true) {
                  Navigator.pop(context, {
                    ..._values,
                    for (final entry in _controllers.entries)
                      entry.key: entry.value.text.trim()
                  });
                }
              },
              child: const Text('حفظ'))
        ],
      ));
}
