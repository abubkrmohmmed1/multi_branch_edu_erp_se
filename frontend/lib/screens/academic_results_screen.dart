import 'package:flutter/material.dart';

import '../services/api_client.dart';

const _states = {
  'draft': 'مسودة، ما منشورة',
  'submitted': 'بانتظار المراجعة',
  'approved': 'معتمد، ما منشور',
  'published': 'منشور',
};

List<Map<String, dynamic>> _rows(dynamic value) =>
    List<Map<String, dynamic>>.from(value as List? ?? const []);
Map<String, dynamic> _map(dynamic value) =>
    Map<String, dynamic>.from(value as Map? ?? const {});
String _label(dynamic state) => _states[state] ?? 'لسه ما اتفتح كشف';
String _date(DateTime date) => date.toIso8601String().substring(0, 10);

void _message(BuildContext context, Object text) =>
    ScaffoldMessenger.of(context).showSnackBar(SnackBar(
        content: Text(text.toString().replaceFirst('Exception: ', ''))));

Widget _card(Widget child) =>
    Card(child: Padding(padding: const EdgeInsets.all(14), child: child));

Widget _column(List<Widget> children) =>
    Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: children);

Widget _resultPage(String title, Future<Map<String, dynamic>> future,
        Widget Function(Map<String, dynamic>) ready, VoidCallback refresh,
        {bool loading = false}) =>
    Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
        appBar: AppBar(title: Text(title), actions: [
          IconButton(
              tooltip: 'تحديث',
              onPressed: loading ? null : refresh,
              icon: const Icon(Icons.refresh))
        ]),
        body: FutureBuilder<Map<String, dynamic>>(
          future: future,
          builder: (context, snapshot) {
            if (snapshot.connectionState != ConnectionState.done)
              return const Center(child: CircularProgressIndicator());
            if (!snapshot.hasData)
              return Center(
                  child: Column(mainAxisSize: MainAxisSize.min, children: [
                Padding(
                    padding: const EdgeInsets.all(16),
                    child: Text(
                        '${snapshot.error}'.replaceFirst('Exception: ', ''),
                        textAlign: TextAlign.center)),
                TextButton(
                    onPressed: refresh,
                    child: const Text('تعذر جلب الكشف. حاول تاني.')),
              ]));
            return ready(snapshot.requireData);
          },
        ),
      ),
    );

Future<bool> _confirm(
        BuildContext context, String title, String body, String action) async =>
    await showDialog<bool>(
      context: context,
      builder: (context) => Directionality(
          textDirection: TextDirection.rtl,
          child: AlertDialog(title: Text(title), content: Text(body), actions: [
            TextButton(
                onPressed: () => Navigator.pop(context, false),
                child: const Text('إلغاء')),
            FilledButton(
                onPressed: () => Navigator.pop(context, true),
                child: Text(action)),
          ])),
    ) ??
    false;

class TeacherResultsScreen extends StatefulWidget {
  const TeacherResultsScreen(
      {super.key, required this.section, required this.subject, this.load});
  final int section;
  final int subject;
  final Future<Map<String, dynamic>> Function()? load;

  @override
  State<TeacherResultsScreen> createState() => _TeacherResultsScreenState();
}

class _TeacherResultsScreenState extends State<TeacherResultsScreen> {
  late Future<Map<String, dynamic>> _future = _load();
  bool _busy = false;
  Future<Map<String, dynamic>> _load() =>
      widget.load?.call() ??
      ApiClient.instance.fetchTeacherResults(widget.section, widget.subject);
  void _refresh() => setState(() {
        _future = _load();
      });

  Future<void> _open(int id) async {
    await Navigator.of(context).push(MaterialPageRoute(
        builder: (_) => ResultSheetScreen(
            section: widget.section, subject: widget.subject, assessment: id)));
    if (mounted) _refresh();
  }

  Future<void> _create(
      Map<String, dynamic> data, List<Map<String, dynamic>> rounds) async {
    final fields = await showDialog<Map<String, dynamic>>(
        context: context,
        builder: (_) => _AssessmentForm(
            rounds: rounds,
            sources: _rows(data['sources']),
            today: data['today'] as String));
    if (fields == null || !mounted) return;
    setState(() => _busy = true);
    try {
      final id = await ApiClient.instance
          .createResultAssessment(widget.section, widget.subject, fields);
      if (mounted) await _open(id);
    } catch (e) {
      if (mounted) _message(context, e);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) =>
      _resultPage('درجات المادة', _future, (data) {
        final pair = _map(data['pair']);
        final rounds = _rows(data['rounds']);
        final items = _rows(data['items']);
        return ListView(padding: const EdgeInsets.all(16), children: [
          _card(_column([
            Text('${pair['grade']} · ${pair['section']} · ${pair['subject']}',
                style: Theme.of(context).textTheme.titleLarge),
            Text('${pair['branch']} · \u2066${pair['school_year']}\u2069'),
            const SizedBox(height: 12),
            if (rounds.isEmpty)
              const Text('ما في دورة امتحانات مفتوحة للمادة دي.')
            else
              FilledButton(
                  onPressed: _busy ? null : () => _create(data, rounds),
                  child: const Text('إنشاء كشف للرصد')),
          ])),
          if (items.isEmpty)
            const Padding(
                padding: EdgeInsets.all(14),
                child: Text('لسه ما في كشف درجات للمادة دي.')),
          for (final item in items)
            Card(
                child: ListTile(
              title: Text('${item['title']}'),
              subtitle: Text(
                  '${item['round']} · \u2066${item['assessed_on']}\u2069\n${_label(item['state'])}'),
              trailing: const Icon(Icons.chevron_left),
              onTap: _busy ? null : () => _open(item['id'] as int),
            )),
        ]);
      }, _refresh, loading: _busy);
}

class _AssessmentForm extends StatefulWidget {
  const _AssessmentForm(
      {required this.rounds, required this.sources, required this.today});
  final List<Map<String, dynamic>> rounds, sources;
  final String today;
  @override
  State<_AssessmentForm> createState() => _AssessmentFormState();
}

class _AssessmentFormState extends State<_AssessmentForm> {
  late int _round = widget.rounds.first['id'] as int;
  int? _source;
  String? _examDate;
  final _title = TextEditingController();
  final _score = TextEditingController();
  @override
  void dispose() {
    _title.dispose();
    _score.dispose();
    super.dispose();
  }

  Future<void> _pickDate() async {
    final round = widget.rounds.firstWhere((r) => r['id'] == _round);
    final start = DateTime.parse(round['starts_on'] as String);
    final end = DateTime.parse(
        (round['ends_on'] as String).compareTo(widget.today) <= 0
            ? round['ends_on'] as String
            : widget.today);
    final picked = await showDatePicker(
        context: context,
        firstDate: start,
        lastDate: end,
        initialDate: _examDate == null ? end : DateTime.parse(_examDate!));
    if (mounted && picked != null) setState(() => _examDate = _date(picked));
  }

  @override
  Widget build(BuildContext context) => Directionality(
      textDirection: TextDirection.rtl,
      child: AlertDialog(
        title: const Text('كشف درجات جديد'),
        content: SizedBox(
            width: 460,
            child: SingleChildScrollView(
                child: _column([
              DropdownButtonFormField<int>(
                initialValue: _round,
                isExpanded: true,
                decoration: const InputDecoration(labelText: 'دورة الامتحانات'),
                items: [
                  for (final r in widget.rounds)
                    DropdownMenuItem(
                        value: r['id'] as int,
                        child: Text('${r['name']} · ${r['period']}',
                            overflow: TextOverflow.ellipsis))
                ],
                onChanged: (id) => setState(() {
                  if (id != null) _round = id;
                  _examDate = null;
                }),
              ),
              const SizedBox(height: 10),
              OutlinedButton.icon(
                  onPressed: _pickDate,
                  icon: const Icon(Icons.calendar_today_outlined),
                  label: Text(_examDate == null
                      ? 'اختار تاريخ الامتحان'
                      : 'تاريخ الامتحان: \u2066$_examDate\u2069')),
              if (widget.sources.isNotEmpty)
                DropdownButtonFormField<int>(
                    initialValue: 0,
                    isExpanded: true,
                    decoration: const InputDecoration(
                        labelText: 'امتحان من مساحة المعلم (اختياري)'),
                    items: [
                      const DropdownMenuItem(value: 0, child: Text('بدون ربط')),
                      for (final source in widget.sources)
                        DropdownMenuItem(
                            value: source['id'] as int,
                            child: Text('${source['title']}',
                                overflow: TextOverflow.ellipsis)),
                    ],
                    onChanged: (v) =>
                        setState(() => _source = v == 0 ? null : v)),
              if (_source == null) ...[
                TextField(
                    controller: _title,
                    decoration:
                        const InputDecoration(labelText: 'عنوان الامتحان'),
                    maxLength: 150,
                    onChanged: (_) => setState(() {})),
                TextField(
                    controller: _score,
                    decoration:
                        const InputDecoration(labelText: 'الدرجة العظمى'),
                    keyboardType:
                        const TextInputType.numberWithOptions(decimal: true),
                    onChanged: (_) => setState(() {})),
              ],
            ]))),
        actions: [
          TextButton(
              onPressed: () => Navigator.pop(context),
              child: const Text('إلغاء')),
          FilledButton(
              onPressed: _examDate == null ||
                      (_source == null &&
                          (_title.text.trim().isEmpty ||
                              _score.text.trim().isEmpty))
                  ? null
                  : () => Navigator.pop(context, <String, dynamic>{
                        'round_id': _round,
                        'assessed_on': _examDate,
                        if (_source != null)
                          'source_item_id': _source
                        else ...{
                          'title': _title.text.trim(),
                          'max_score': _score.text.trim()
                        },
                      }),
              child: const Text('إنشاء الكشف')),
        ],
      ));
}

class ResultSheetScreen extends StatefulWidget {
  const ResultSheetScreen(
      {super.key,
      required this.section,
      required this.subject,
      required this.assessment,
      this.admin = false,
      this.load,
      this.write});
  final int section, subject, assessment;
  final bool admin;
  final Future<Map<String, dynamic>> Function()? load;
  final Future<void> Function(String action, Map<String, dynamic> payload)?
      write;
  @override
  State<ResultSheetScreen> createState() => _ResultSheetScreenState();
}

class _ResultSheetScreenState extends State<ResultSheetScreen> {
  late Future<Map<String, dynamic>> _future = _load();
  final _changes = <int, Map<String, dynamic>>{};
  bool _busy = false;
  Future<Map<String, dynamic>> _load() =>
      widget.load?.call() ??
      ApiClient.instance.fetchResultSheet(
          widget.section, widget.subject, widget.assessment,
          admin: widget.admin);
  void _refresh() => setState(() {
        _changes.clear();
        _future = _load();
      });

  Future<void> _write(
      String action, Map<String, dynamic> payload, String message) async {
    setState(() => _busy = true);
    try {
      await (widget.write?.call(action, payload) ??
          ApiClient.instance.writeResultSheet(widget.section, widget.subject,
              widget.assessment, action, payload,
              admin: widget.admin));
      if (mounted) {
        _refresh();
        _message(context, message);
      }
    } catch (e) {
      if (mounted) _message(context, e);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _submit(int revision) async {
    if (!await _confirm(
            context,
            'إرسال للمراجعة',
            'بعد الإرسال ما بتقدر تعدل الكشف إلا بعد ما يرجع للتصحيح.',
            'إرسال الكشف') ||
        !mounted) return;
    await _write('submit', {'revision': revision}, 'الكشف اترسل للمراجعة.');
  }

  Future<void> _return(int revision) async {
    final note = await showDialog<String>(
        context: context, builder: (_) => const _ReviewNote());
    if (note != null && mounted)
      await _write('return', {'revision': revision, 'note': note},
          'الكشف رجع للمعلم للتصحيح.');
  }

  void _change(int student, String? status, [String? value]) => setState(() {
        if (status == null) {
          _changes.remove(student);
          return;
        }
        _changes[student] = {
          'student_id': student,
          'status': status,
          if (status == 'scored') 'score': value
        };
      });

  @override
  Widget build(BuildContext context) =>
      _resultPage('كشف درجات الامتحان', _future, (data) {
        final pair = _map(data['pair']);
        final a = _map(data['assessment']);
        final revision = a['revision'] as int;
        final students = _rows(data['students']);
        final editable =
            !widget.admin && a['state'] == 'draft' && data['writable'] == true;
        final review = widget.admin &&
            data['canReview'] != false &&
            ['submitted', 'approved'].contains(a['state']) &&
            data['writable'] == true;
        return ListView(padding: const EdgeInsets.all(16), children: [
          _card(_column([
            Text('${a['title']}',
                style: Theme.of(context).textTheme.titleLarge),
            Text(
                '${a['round']} · ${a['period']} · \u2066${pair['school_year']}\u2069'),
            Text('${pair['grade']} · ${pair['section']} · ${pair['subject']}'),
            Text('من \u2066${a['max_score']}\u2069 · ${_label(a['state'])}'),
            if (a['review_note'] != null)
              Text('ملاحظة المراجعة: ${a['review_note']}'),
          ])),
          if (editable)
            const Padding(
                padding: EdgeInsets.all(10),
                child: Text(
                    'الصفر لازم تكتبه صراحة. الغياب والخانة الفارغة ما بنحسبهم صفر.')),
          if (students.isEmpty)
            const ListTile(title: Text('ما في طلاب مقيدين في تاريخ الامتحان.')),
          for (final student in students) _row(student, revision, editable),
          if (editable && students.isNotEmpty)
            _card(_column([
              FilledButton(
                  onPressed: _busy || _changes.isEmpty
                      ? null
                      : () => _write(
                          'marks',
                          {
                            'revision': revision,
                            'marks': _changes.values.toList()
                          },
                          'الدرجات اتحفظت كمسودة.'),
                  child: const Text('حفظ الدرجات كمسودة')),
              OutlinedButton(
                  onPressed: _busy || _changes.isNotEmpty
                      ? null
                      : () => _submit(revision),
                  child: const Text('إرسال الكشف للمراجعة')),
            ])),
          if (review)
            _card(_column([
              const Text(
                  'الاعتماد ما بينشر الدرجات. نشر الدورة كاملة خطوة منفصلة.'),
              if (a['state'] == 'submitted')
                FilledButton(
                    onPressed: _busy
                        ? null
                        : () => _write('approve', {'revision': revision},
                            'الكشف اتعمد وما اتنشر.'),
                    child: const Text('اعتماد بدون نشر')),
              OutlinedButton(
                  onPressed: _busy ? null : () => _return(revision),
                  child: const Text('إرجاع للتصحيح')),
            ])),
        ]);
      }, _refresh, loading: _busy || _changes.isNotEmpty);

  Widget _row(Map<String, dynamic> student, int revision, bool editable) {
    final id = student['student_id'] as int;
    final change = _changes[id];
    final status = change?['status'] ?? student['status'];
    final score = change != null ? change['score'] : student['score'];
    final name = '${student['full_name']}';
    final saved =
        status == 'absent' ? 'غائب' : (score?.toString() ?? 'غير مرصود');
    if (!editable)
      return Card(
          child: ListTile(
              title: Text(name),
              subtitle: Text('${student['academic_code']}'),
              trailing: Text(saved)));
    if (student['outside_roster'] == true) {
      return _card(_column([
        Text(name),
        Text(status == 'clear'
            ? 'الدرجة حتتمسح عند الحفظ.'
            : 'القيد اتعدل بعد الرصد. امسح من الكشف ده.'),
        if (status != 'clear')
          TextButton(
              onPressed: _busy ? null : () => _change(id, 'clear'),
              child: const Text('مسح من الكشف ده')),
      ]));
    }
    return _card(_column([
      Text(name, style: Theme.of(context).textTheme.titleMedium),
      Text('${student['academic_code']} · $saved'),
      const SizedBox(height: 9),
      TextFormField(
        key: ValueKey(
            'score-$id-$revision-${status == 'absent' || status == 'clear'}'),
        initialValue: score?.toString(),
        enabled: !_busy && status != 'absent' && status != 'clear',
        decoration: InputDecoration(labelText: 'درجة $name'),
        keyboardType: const TextInputType.numberWithOptions(decimal: true),
        onChanged: (value) => value.trim().isEmpty
            ? _change(id, null)
            : _change(id, 'scored', value.trim()),
      ),
      Wrap(spacing: 8, children: [
        TextButton(
            onPressed: _busy ? null : () => _change(id, 'absent'),
            child: const Text('تسجيل غياب')),
        if (status == 'absent' || status == 'clear')
          TextButton(
              onPressed: _busy ? null : () => _change(id, 'scored', ''),
              child: const Text('إدخال درجة')),
        if (status != null && status != 'clear')
          TextButton(
              onPressed: _busy ? null : () => _change(id, 'clear'),
              child: const Text('مسح')),
      ]),
    ]));
  }
}

class _ReviewNote extends StatefulWidget {
  const _ReviewNote();
  @override
  State<_ReviewNote> createState() => _ReviewNoteState();
}

class _ReviewNoteState extends State<_ReviewNote> {
  final _note = TextEditingController();
  @override
  void dispose() {
    _note.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => Directionality(
      textDirection: TextDirection.rtl,
      child: AlertDialog(
        title: const Text('إرجاع الكشف للتصحيح'),
        content: TextField(
            controller: _note,
            maxLength: 400,
            maxLines: 3,
            decoration: const InputDecoration(labelText: 'سبب الإرجاع'),
            onChanged: (_) => setState(() {})),
        actions: [
          TextButton(
              onPressed: () => Navigator.pop(context),
              child: const Text('إلغاء')),
          FilledButton(
              onPressed: _note.text.trim().isEmpty
                  ? null
                  : () => Navigator.pop(context, _note.text.trim()),
              child: const Text('إرجاع للمعلم'))
        ],
      ));
}

class ExamRoundsScreen extends StatefulWidget {
  const ExamRoundsScreen(
      {super.key, this.initialBranch, this.load, this.publish});
  final int? initialBranch;
  final Future<Map<String, dynamic>> Function()? load;
  final Future<void> Function(int round, int revision)? publish;
  @override
  State<ExamRoundsScreen> createState() => _ExamRoundsScreenState();
}

class _ExamRoundsScreenState extends State<ExamRoundsScreen> {
  late int? _branch = widget.initialBranch;
  int? _year, _round, _section;
  int _page = 1;
  bool _busy = false;
  late Future<Map<String, dynamic>> _future = _load();
  Future<Map<String, dynamic>> _load() =>
      widget.load?.call() ??
      ApiClient.instance.fetchExamRounds(
          branch: _branch,
          year: _year,
          round: _round,
          section: _section,
          page: _page);
  void _refresh() => setState(() {
        _future = _load();
      });

  Future<void> _mutate(Future<void> Function() body, String done) async {
    if (!mounted) return;
    setState(() => _busy = true);
    try {
      await body();
      if (mounted) {
        _refresh();
        _message(context, done);
      }
    } catch (e) {
      if (mounted) _message(context, e);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _create(Map<String, dynamic> data) async {
    final fields = await showDialog<Map<String, dynamic>>(
        context: context,
        builder: (_) => _RoundEditor(
            periods: _rows(data['periods']),
            choices: _rows(data['choices']),
            selectAll: data['enforced'] == true));
    if (fields == null || !mounted) return;
    await _mutate(() async {
      _round = await ApiClient.instance.createExamRound(fields);
      _branch = data['branch'] as int;
      _year = _map(data['year'])['id'] as int;
      _section = null;
      _page = 1;
    }, 'دورة الامتحانات اتجهزت.');
  }

  Future<void> _edit(
      Map<String, dynamic> data, Map<String, dynamic> round) async {
    final planned = _rows(data['planned']);
    final choices = {
      for (final row in [...planned, ..._rows(data['choices'])])
        '${row['key']}': row
    }.values.toList();
    final fields = await showDialog<Map<String, dynamic>>(
        context: context,
        builder: (_) => _RoundEditor(
            periods: const [], choices: choices, planned: planned));
    if (fields == null || !mounted) return;
    await _mutate(
        () => ApiClient.instance.updateExamRound(round['id'] as int,
            fields['subjects'] as List<String>, round['revision'] as int),
        'خطة الدورة اتحفظت.');
  }

  Future<void> _publish(Map<String, dynamic> round, int total) async {
    if (!await _confirm(
            context,
            'نشر نتائج الدورة كاملة',
            'حنعرض كل الكشوف المعتمدة في «${round['name']}» ($total كشف) للطلاب وأولياء أمورهم. ما في إشعارات. النشر ما بيتأثر بتصفية الفصل.',
            'نشر كل النتائج') ||
        !mounted) return;
    await _mutate(
        () => (widget.publish ?? ApiClient.instance.publishExamRound)(
            round['id'] as int, round['revision'] as int),
        'الدورة كاملة اتنشرت.');
  }

  Future<void> _open(Map<String, dynamic> assessment) async {
    await Navigator.of(context).push(MaterialPageRoute(
        builder: (_) => ResultSheetScreen(
              section: assessment['section_id'] as int,
              subject: assessment['grade_subject_id'] as int,
              assessment: assessment['id'] as int,
              admin: true,
            )));
    if (mounted) _refresh();
  }

  Widget _filter(String label, int? selected,
          List<Map<String, dynamic>> choices, void Function(int?) change,
          {bool all = false}) =>
      Padding(
          padding: const EdgeInsets.only(top: 8, bottom: 8),
          child: DropdownButtonFormField<int>(
        key: ValueKey('$label-$selected'),
        initialValue: selected,
        isExpanded: true,
        decoration: InputDecoration(labelText: label),
        items: [
          if (all) const DropdownMenuItem(value: 0, child: Text('كل الفصول')),
          for (final item in choices)
            DropdownMenuItem(
                value: item['id'] as int,
                child: Text(
                    item['grade'] == null
                        ? '${item['name']}'
                        : '${item['grade']} · ${item['name']}',
                    overflow: TextOverflow.ellipsis))
        ],
        onChanged: _busy ? null : change,
      ));

  @override
  Widget build(BuildContext context) =>
      _resultPage('دورات الامتحانات والنتائج', _future, (data) {
        final branches = _rows(data['branches']);
        final years = _rows(data['years']);
        final rounds = _rows(data['rounds']);
        final round = _map(data['round']);
        final year = _map(data['year']);
        final sections = _rows(data['sections']);
        final a = _map(data['assessments']);
        final rows = _rows(a['data']);
        final pending = _rows(data['pending']);
        final total = data['totalPlanned'] as int? ?? 0;
        final published = round['published_at'] != null;
        final enforced = data['enforced'] == true;
        final canPlan = data['canPlan'] != false;
        final planned = <int, List<Map<String, dynamic>>>{};
        for (final row in _rows(data['planned'])) {
          if (row['section_id'] is int && row['subject'] != null) {
            planned.putIfAbsent(row['section_id'] as int, () => []).add(row);
          }
        }
        final selectedSection = _map(data['section'])['id'] as int?;
        final hasReport = selectedSection != null &&
            _rows(data['planned'])
                .any((row) => row['section_id'] == selectedSection);
        return ListView(padding: const EdgeInsets.all(16), children: [
          _card(_column([
            if (branches.isNotEmpty)
              _filter('الفرع', data['branch'] as int?, branches, (id) {
                _branch = id;
                _year = null;
                _round = null;
                _section = null;
                _page = 1;
                _refresh();
              }),
            if (years.isNotEmpty)
              _filter('السنة الدراسية', year['id'] as int?, years, (id) {
                _year = id;
                _round = null;
                _section = null;
                _page = 1;
                _refresh();
              }),
            if (rounds.isNotEmpty)
              _filter('الدورة', round['id'] as int?, rounds, (id) {
                _round = id;
                _section = null;
                _page = 1;
                _refresh();
              }),
            if (round.isNotEmpty && sections.isNotEmpty)
              _filter('تصفية الكشوف حسب الفصل',
                  _map(data['section'])['id'] as int? ?? 0, sections, (id) {
                _round = round['id'] as int;
                _section = id == 0 ? null : id;
                _page = 1;
                _refresh();
              }, all: true),
            if (data['canCreate'] == true &&
                _rows(data['periods']).isNotEmpty &&
                _rows(data['choices']).isNotEmpty) ...[
              const SizedBox(height: 12),
              OutlinedButton(
                  onPressed: _busy ? null : () => _create(data),
                  child: const Text('تجهيز دورة امتحانات جديدة')),
            ],
          ])),
          if (enforced && !canPlan)
            Padding(
                padding: const EdgeInsets.all(14),
                child: Text(
                    '${data['scoped'] == true ? 'بتشوف كشوف الفصول المسندة ليك بس.' : 'متابعة فقط. اعتماد الكشوف من مشرف الفصل.'} إنشاء الدورة ونشر النتائج من مكتب الامتحانات.')),
          for (final problem in List<String>.from(
              data['problems'] as List? ?? const []))
            Padding(
                padding:
                    const EdgeInsets.symmetric(horizontal: 14, vertical: 4),
                child: Text(problem,
                    style: TextStyle(
                        color: Theme.of(context).colorScheme.error))),
          if (planned.isNotEmpty)
            _card(_column([
              Text('طلاب ومواد الدورة',
                  style: Theme.of(context).textTheme.titleLarge),
              for (final entry in planned.entries)
                ListTile(
                    contentPadding: EdgeInsets.zero,
                    title: Text(
                        '${entry.value.first['grade']} · ${entry.value.first['section']}'),
                    subtitle: Text(
                        entry.value.map((r) => '${r['subject']}').join('، ')),
                    trailing: const Icon(Icons.people_outline),
                    onTap: () => Navigator.of(context).push(MaterialPageRoute(
                        builder: (_) => RoundStudentsScreen(
                            round: round['id'] as int, section: entry.key)))),
            ])),
          if (round.isEmpty)
            const Padding(
                padding: EdgeInsets.all(14),
                child: Text('لسه ما في دورة امتحانات في السنة المختارة.'))
          else ...[
            _card(_column([
              Text(canPlan ? 'نشر الدورة كاملة' : 'حالة الكشوف',
                  style: Theme.of(context).textTheme.titleLarge),
              if (published) ...[
                Text(
                    'الدورة منشورة للطلاب وأولياء الأمور. عدد الكشوف: $total.'),
                if (hasReport)
                  OutlinedButton(
                      onPressed: () => Navigator.of(context).push(
                          MaterialPageRoute(
                              builder: (_) => _RoundReport(
                                  round: round['id'] as int,
                                  section: selectedSection))),
                      child: const Text('عرض تقرير الفصل'))
                else
                  const Text('اختار فصل من القائمة عشان تفتح تقريره.'),
              ] else ...[
                Text(
                    'الكشوف المعتمدة: ${data['approved']} من $total. ${data['scoped'] == true ? 'ده عدد فصولك.' : 'ده عدد كل فصول الدورة.'}'),
                if (pending.isNotEmpty)
                  ExpansionTile(
                      tilePadding: EdgeInsets.zero,
                      title: const Text('الكشوف المتبقية'),
                      children: [
                        for (final p in pending)
                          ListTile(
                              title: Text(
                                  '${p['grade']} · ${p['section']} · ${p['subject']}'),
                              subtitle: Text(_label(p['state'])))
                      ]),
                if (data['canCreate'] == true)
                  OutlinedButton(
                      onPressed: _busy ? null : () => _edit(data, round),
                      child: const Text('تعديل خطة الدورة')),
                if (canPlan)
                  FilledButton(
                    onPressed: !_busy && data['canPublish'] == true
                        ? () => _publish(round, total)
                        : null,
                    child: const Text('نشر نتائج الدورة كاملة')),
              ],
            ])),
            if (rows.isEmpty)
              const ListTile(title: Text('لسه ما في كشوف للفصول المعروضة.')),
            for (final row in rows)
              Card(
                  child: ListTile(
                      title: Text(
                          '${row['grade']} · ${row['section']} · ${row['subject']}'),
                      subtitle:
                          Text('${row['title']} · ${_label(row['state'])}'),
                      trailing: const Icon(Icons.chevron_left),
                      onTap: _busy ? null : () => _open(row))),
            Wrap(spacing: 10, children: [
              if (a['prev_page_url'] != null)
                TextButton(
                    onPressed: _busy
                        ? null
                        : () {
                            _page--;
                            _refresh();
                          },
                    child: const Text('السابق')),
              if (a['next_page_url'] != null)
                TextButton(
                    onPressed: _busy
                        ? null
                        : () {
                            _page++;
                            _refresh();
                          },
                    child: const Text('التالي')),
            ]),
          ],
        ]);
      }, _refresh, loading: _busy);
}

class _RoundEditor extends StatefulWidget {
  const _RoundEditor(
      {required this.periods,
      required this.choices,
      this.planned,
      this.selectAll = false});
  final bool selectAll;
  final List<Map<String, dynamic>> periods, choices;
  final List<Map<String, dynamic>>? planned;
  @override
  State<_RoundEditor> createState() => _RoundEditorState();
}

class _RoundEditorState extends State<_RoundEditor> {
  final _name = TextEditingController();
  late final _chosen = {
    for (final item in widget.planned ??
        (widget.selectAll ? widget.choices : const <Map<String, dynamic>>[]))
      '${item['key']}'
  };
  late final _locked = {
    for (final item in widget.planned ?? const <Map<String, dynamic>>[])
      if (item['assessment_id'] != null) '${item['key']}'
  };
  late int? _period =
      widget.periods.isEmpty ? null : widget.periods.first['id'] as int;
  String? _from, _to;
  bool get _editing => widget.planned != null;
  @override
  void dispose() {
    _name.dispose();
    super.dispose();
  }

  Future<void> _pick(bool first) async {
    final period = widget.periods.firstWhere((p) => p['id'] == _period);
    final start = DateTime.parse(period['starts_on'] as String);
    final end = DateTime.parse(period['ends_on'] as String);
    final min = first || _from == null ? start : DateTime.parse(_from!);
    final selected = await showDatePicker(
        context: context, firstDate: min, lastDate: end, initialDate: min);
    if (mounted && selected != null)
      setState(() {
        if (first) {
          _from = _date(selected);
          if (_to != null && _to!.compareTo(_from!) < 0) _to = null;
        } else {
          _to = _date(selected);
        }
      });
  }

  @override
  Widget build(BuildContext context) {
    final grouped = <String, List<Map<String, dynamic>>>{};
    for (final row in widget.choices) {
      grouped
          .putIfAbsent('${row['grade']} · ${row['section']}', () => [])
          .add(row);
    }
    return Directionality(
        textDirection: TextDirection.rtl,
        child: AlertDialog(
          title: Text(
              _editing ? 'المواد الداخلة في الدورة' : 'تجهيز دورة امتحانات'),
          content: SizedBox(
              width: 480,
              child: SingleChildScrollView(
                  child: _column([
                if (!_editing) ...[
                  TextField(
                      controller: _name,
                      maxLength: 100,
                      decoration:
                          const InputDecoration(labelText: 'اسم الدورة'),
                      onChanged: (_) => setState(() {})),
                  DropdownButtonFormField<int>(
                      initialValue: _period,
                      isExpanded: true,
                      decoration:
                          const InputDecoration(labelText: 'الفترة الدراسية'),
                      items: [
                        for (final p in widget.periods)
                          DropdownMenuItem(
                              value: p['id'] as int,
                              child: Text('${p['name']}'))
                      ],
                      onChanged: (id) => setState(() {
                            _period = id;
                            _from = null;
                            _to = null;
                          })),
                  OutlinedButton(
                      onPressed: () => _pick(true),
                      child: Text('أول يوم: ${_from ?? 'اختار التاريخ'}')),
                  OutlinedButton(
                      onPressed: () => _pick(false),
                      child: Text('آخر يوم: ${_to ?? 'اختار التاريخ'}')),
                ],
                Text('الفصول والمواد المختارة: ${_chosen.length}'),
                for (final group in grouped.entries)
                  ExpansionTile(
                      title: Text(group.key),
                      subtitle: Text(
                          '${group.value.where((row) => _chosen.contains(row['key'])).length} من ${group.value.length}'),
                      children: [
                        for (final row in group.value)
                          CheckboxListTile(
                              title: Text('${row['subject']}'),
                              value: _chosen.contains(row['key']),
                              onChanged: _locked.contains(row['key'])
                                  ? null
                                  : (active) => setState(() {
                                        if (active == true) {
                                          _chosen.add('${row['key']}');
                                        } else {
                                          _chosen.remove('${row['key']}');
                                        }
                                      })),
                      ]),
              ]))),
          actions: [
            TextButton(
                onPressed: () => Navigator.pop(context),
                child: const Text('إلغاء')),
            FilledButton(
                onPressed: _chosen.isEmpty ||
                        (!_editing &&
                            (_name.text.trim().isEmpty ||
                                _from == null ||
                                _to == null))
                    ? null
                    : () => Navigator.pop(context, <String, dynamic>{
                          'subjects': _chosen.toList(),
                          if (!_editing) ...{
                            'name': _name.text.trim(),
                            'period_id': _period,
                            'starts_on': _from,
                            'ends_on': _to
                          },
                        }),
                child: Text(_editing ? 'حفظ خطة الدورة' : 'تجهيز الدورة'))
          ],
        ));
  }
}

class _RoundReport extends StatefulWidget {
  const _RoundReport({required this.round, required this.section});
  final int round, section;
  @override
  State<_RoundReport> createState() => _RoundReportState();
}

class _RoundReportState extends State<_RoundReport> {
  late Future<Map<String, dynamic>> _data = _load();
  Future<Map<String, dynamic>> _load() =>
      ApiClient.instance.fetchExamRoundReport(widget.round, widget.section);
  @override
  Widget build(BuildContext context) =>
      _resultPage('تقرير نتائج دورة الامتحانات', _data, (data) {
        final round = _map(data['round']);
        final section = _map(data['section']);
        return ListView(padding: const EdgeInsets.all(16), children: [
          _card(_column([
            Text('${round['name']}',
                style: Theme.of(context).textTheme.titleLarge),
            Text(
                '${round['period']} · ${section['grade']} · ${section['name']}'),
            const Text('درجات الامتحانات المنشورة، بدون مجموع أو نجاح ورسوب.')
          ])),
          for (final student in _rows(data['students']))
            _card(_column([
              Text('${student['name']}',
                  style: Theme.of(context).textTheme.titleMedium),
              Text('${student['academic_code']}'),
              for (final result in _rows(student['results']))
                ListTile(
                    contentPadding: EdgeInsets.zero,
                    title: Text('${result['subject']}'),
                    trailing: Text(result['status'] == 'absent'
                        ? 'غائب'
                        : '\u2066${result['score']} / ${result['max_score']}\u2069')),
            ])),
        ]);
      },
          () => setState(() {
                _data = _load();
              }));
}

/// Read-only class list of one planned section: no guardian or contact data.
class RoundStudentsScreen extends StatefulWidget {
  const RoundStudentsScreen(
      {super.key, required this.round, required this.section, this.load});
  final int round, section;
  final Future<Map<String, dynamic>> Function()? load;
  @override
  State<RoundStudentsScreen> createState() => _RoundStudentsScreenState();
}

class _RoundStudentsScreenState extends State<RoundStudentsScreen> {
  late Future<Map<String, dynamic>> _future = _load();
  Future<Map<String, dynamic>> _load() =>
      widget.load?.call() ??
      ApiClient.instance.fetchExamRoundStudents(widget.round, widget.section);

  @override
  Widget build(BuildContext context) =>
      _resultPage('طلاب الفصل', _future, (data) {
        final section = _map(data['section']);
        final students = _rows(data['students']);
        final subjects = List<String>.from(data['subjects'] as List? ?? []);
        return ListView(padding: const EdgeInsets.all(16), children: [
          _card(_column([
            Text('${section['grade']} · ${section['name']}',
                style: Theme.of(context).textTheme.titleLarge),
            Text('${_map(data['round'])['name']} · قراءة فقط'),
            Text('المواد: ${subjects.join('، ')}'),
            Text('عدد الطلاب: ${students.length}'),
          ])),
          if (students.isEmpty)
            const ListTile(title: Text('ما في طلاب مقيدين في الفصل حالياً.')),
          for (final student in students)
            Card(
                child: ListTile(
                    title: Text('${student['full_name']}'),
                    subtitle: Text('${student['academic_code']}'))),
        ]);
      }, () => setState(() {
            _future = _load();
          }));
}
