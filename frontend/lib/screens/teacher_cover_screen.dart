import 'package:flutter/material.dart';

import '../services/api_client.dart';

const _states = {
  'pending': 'بانتظار رد المعلم',
  'awaiting_admin': 'بانتظار اعتماد المشرف',
  'confirmed': 'مؤكد',
  'declined': 'مرفوض',
  'withdrawn': 'مسحوب',
  'cancelled': 'ملغى',
  'superseded': 'اتقفل بطلب آخر',
};
const _labels = {
  'accept': 'قبول الطلب',
  'decline': 'رفض الطلب',
  'withdraw': 'سحب الطلب',
  'approve': 'اعتماد التغطية',
  'cancel': 'إلغاء التغطية'
};

Map<String, dynamic> _map(dynamic object) =>
    Map<String, dynamic>.from(object as Map? ?? const {});
List<Map<String, dynamic>> _rows(dynamic object) =>
    List<Map<String, dynamic>>.from(object as List? ?? const []);
String _time(dynamic object) => object == null ? '' : '$object'.substring(0, 5);
String _state(Map<String, dynamic> item) =>
    item['expired'] == true ? 'فات وقت الحصة' : (_states[item['state']] ?? '');
String _type(dynamic kind) =>
    kind == 'swap' ? 'تبديل حصتين' : 'تغطية نفس المادة';
String _class(Map<String, dynamic> lesson) =>
    '${lesson['grade']} · ${lesson['section']} · ${lesson['effective_subject'] ?? lesson['subject']}';
String _when(Map<String, dynamic> lesson) =>
    '${lesson['branch']} · الحصة ${lesson['period_number']} · \u2066${_time(lesson['starts_at'])}\u2069';
String _dateLabel(DateTime day) => day.toIso8601String().substring(0, 10);

Widget _card(List<Widget> children) => Card(
    child: Padding(
        padding: const EdgeInsets.all(15),
        child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: children)));
Widget _heading(BuildContext context, String text) =>
    Text(text, style: Theme.of(context).textTheme.titleMedium);
void _notice(BuildContext context, Object err) =>
    ScaffoldMessenger.of(context).showSnackBar(SnackBar(
        content: Text(err.toString().replaceFirst('Exception: ', ''))));

Widget _page(String title, Future<Map<String, dynamic>> data,
        VoidCallback reload, Widget Function(Map<String, dynamic>) ready,
        {bool disabled = false}) =>
    Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
          appBar: AppBar(title: Text(title), actions: [
            IconButton(
                onPressed: disabled ? null : reload,
                icon: const Icon(Icons.refresh),
                tooltip: 'تحديث')
          ]),
          body: FutureBuilder<Map<String, dynamic>>(
              future: data,
              builder: (context, snapshot) {
                if (snapshot.connectionState != ConnectionState.done) {
                  return const Center(child: CircularProgressIndicator());
                }
                if (!snapshot.hasData) {
                  return Center(
                      child: TextButton(
                          onPressed: reload,
                          child: const Text('تعذر فتح الطلب. حاول تاني.')));
                }
                return ready(snapshot.requireData);
              })),
    );

class TeacherCoverScreen extends StatefulWidget {
  const TeacherCoverScreen(
      {super.key, this.staff = false, this.initialBranch, this.load});
  final bool staff;
  final int? initialBranch;
  final Future<Map<String, dynamic>> Function()? load;
  @override
  State<TeacherCoverScreen> createState() => _TeacherCoverScreenState();
}

class _TeacherCoverScreenState extends State<TeacherCoverScreen> {
  late int? _branch = widget.initialBranch;
  String? _day;
  int _pageNumber = 1;
  late Future<Map<String, dynamic>> _data = _load();
  Future<Map<String, dynamic>> _load() =>
      widget.load?.call() ??
      ApiClient.instance.fetchCover(
          staff: widget.staff, date: _day, branch: _branch, page: _pageNumber);
  void _refresh() => setState(() {
        _data = _load();
      });

  Future<void> _selectDay(String current, String today) async {
    final base = DateTime.parse(today);
    final chosen = await showDatePicker(
        context: context,
        firstDate: base.subtract(const Duration(days: 365)),
        lastDate: base.add(const Duration(days: 365)),
        initialDate: DateTime.parse(current));
    if (!mounted || chosen == null) {
      return;
    }
    _day = _dateLabel(chosen);
    _pageNumber = 1;
    _refresh();
  }

  Future<void> _open(Widget screen) async {
    await Navigator.of(context).push(MaterialPageRoute(builder: (_) => screen));
    if (mounted) {
      _refresh();
    }
  }

  @override
  Widget build(BuildContext context) => _page(
          widget.staff ? 'سجل تغطية وتبديل الحصص' : 'تغطية وتبديل الحصص',
          _data,
          _refresh, (data) {
        final today = data['today'] as String? ?? _dateLabel(DateTime.now());
        final day = data['day'] as String? ?? today;
        final branches = _rows(data['branches']);
        final requests = _map(data['requests']);
        final list = _rows(requests['data']);
        return ListView(padding: const EdgeInsets.all(16), children: [
          _card([
            _heading(
                context, widget.staff ? 'المتابعة والاعتماد' : 'طلبات الحصص'),
            const Text(
                'تغطية نفس المادة: قبول المعلم البديل ثم اعتماد المشرف. تبديل حصتين لنفس الفصل: قبول الزميل يكفي.'),
            const SizedBox(height: 10),
            if (widget.staff && branches.isNotEmpty)
              DropdownButtonFormField<int>(
                  key: ValueKey(data['branch']),
                  initialValue: data['branch'] as int?,
                  isExpanded: true,
                  decoration: const InputDecoration(labelText: 'الفرع'),
                  items: [
                    for (final b in branches)
                      DropdownMenuItem(
                          value: b['id'] as int, child: Text('${b['name']}'))
                  ],
                  onChanged: (v) {
                    _branch = v;
                    _pageNumber = 1;
                    _refresh();
                  }),
            if (!widget.staff)
              OutlinedButton.icon(
                  onPressed: () => _selectDay(day, today),
                  icon: const Icon(Icons.event_outlined),
                  label: Text('عرض حصص تاريخ \u2066$day\u2069')),
          ]),
          if (!widget.staff) ...[
            const SizedBox(height: 10),
            _card([
              _heading(context, 'حصصي في التاريخ المختار'),
              if (_rows(data['slots']).isEmpty)
                const Text('ما في حصص أصلية في التاريخ ده.'),
              for (final lesson in _rows(data['slots']))
                ListTile(
                    contentPadding: EdgeInsets.zero,
                    title: Text(_class(lesson)),
                    subtitle: Text(lesson['cover'] == null
                        ? _when(lesson)
                        : '${_when(lesson)}\nالمعلم البديل: ${_map(lesson['cover'])['teacher']} · ${_map(lesson['cover'])['subject']}'),
                    trailing: lesson['requestable'] == true
                        ? IconButton(
                            icon: const Icon(Icons.swap_horiz),
                            tooltip: 'طلب تغطية أو تبديل',
                            onPressed: () => _open(_CoverOptions(
                                slot: lesson['slot_id'] as int, date: day)))
                        : null),
            ]),
            _card([
              _heading(context, 'حصص حأقدّمها بدل زميل'),
              if (_rows(data['covers']).isEmpty)
                const Text('ما في تغطية أو تبديل مؤكد في التاريخ ده.'),
              for (final lesson in _rows(data['covers']))
                ListTile(
                    contentPadding: EdgeInsets.zero,
                    title: Text(_class(lesson)),
                    subtitle: Text(_when(lesson)),
                    trailing: IconButton(
                        icon: const Icon(Icons.menu_book_outlined),
                        tooltip: 'فتح درس الحصة',
                        onPressed: () => _open(_CoverLesson(
                            slot: lesson['slot_id'] as int, date: day)))),
            ]),
          ],
          const SizedBox(height: 10),
          _card([
            _heading(context,
                widget.staff ? 'الطلبات المسجّلة' : 'طلباتي والطلبات الواردة'),
            if (list.isEmpty) const Text('لسه ما في طلبات.'),
            for (final item in list)
              ListTile(
                  contentPadding: EdgeInsets.zero,
                  title: Text('${_type(item['kind'])} · ${_state(item)}'),
                  subtitle: Text(
                      '${item['from_teacher']} ← ${item['to_teacher']}\n${_class(_map(item['first']))}'),
                  trailing: const Icon(Icons.chevron_left),
                  onTap: () => _open(CoverRequestScreen(
                      id: item['id'] as int, staff: widget.staff))),
            Wrap(children: [
              if (requests['prev_page_url'] != null)
                TextButton(
                    onPressed: () {
                      _pageNumber--;
                      _refresh();
                    },
                    child: const Text('السابق')),
              if (requests['next_page_url'] != null)
                TextButton(
                    onPressed: () {
                      _pageNumber++;
                      _refresh();
                    },
                    child: const Text('التالي')),
            ]),
          ]),
        ]);
      });
}

class _CoverOptions extends StatefulWidget {
  const _CoverOptions({required this.slot, required this.date});
  final int slot;
  final String date;
  @override
  State<_CoverOptions> createState() => _CoverOptionsState();
}

class _CoverOptionsState extends State<_CoverOptions> {
  String? _swapDate;
  int? _teacher, _other;
  bool _busy = false;
  final _note = TextEditingController();
  late Future<Map<String, dynamic>> _data = _load();
  Future<Map<String, dynamic>> _load() => ApiClient.instance
      .fetchCoverOptions(widget.slot, widget.date, swapDate: _swapDate);
  void _refresh() => setState(() {
        _teacher = null;
        _other = null;
        _data = _load();
      });
  @override
  void dispose() {
    _note.dispose();
    super.dispose();
  }

  Future<void> _pick(String day, String today) async {
    final base = DateTime.parse(today);
    final chosen = await showDatePicker(
        context: context,
        firstDate: base,
        lastDate: base.add(const Duration(days: 365)),
        initialDate: DateTime.parse(day));
    if (!mounted || chosen == null) {
      return;
    }
    _swapDate = _dateLabel(chosen);
    _refresh();
  }

  Future<void> _send(String kind, String swapDay) async {
    setState(() => _busy = true);
    try {
      final id = await ApiClient.instance.createCover({
        'kind': kind,
        'slot': widget.slot,
        'date': widget.date,
        'note': _note.text.trim(),
        if (kind == 'cover')
          'teacher': _teacher
        else ...{'swap_slot': _other, 'swap_date': swapDay},
      });
      if (mounted)
        await Navigator.of(context).pushReplacement(
            MaterialPageRoute(builder: (_) => CoverRequestScreen(id: id)));
    } catch (e) {
      if (mounted) _notice(context, e);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) =>
      _page('طلب تغطية أو تبديل', _data, _refresh, (data) {
        final first = _map(data['first']);
        final teachers = _rows(data['teachers']);
        final swaps = _rows(data['swaps']);
        final swapDay = data['swapDate'] as String? ?? widget.date;
        return ListView(padding: const EdgeInsets.all(16), children: [
          _card([
            _heading(context, _class(first)),
            Text('${_when(first)} · \u2066${widget.date}\u2069'),
            const SizedBox(height: 10),
            TextField(
                controller: _note,
                enabled: !_busy,
                maxLength: 320,
                maxLines: 2,
                decoration:
                    const InputDecoration(labelText: 'ملاحظة للزميل (اختياري)'))
          ]),
          _card([
            _heading(context, 'تغطية نفس المادة'),
            const Text(
                'المعلم البديل يقبل الطلب أول، وبعده المشرف يعتمد التغطية.'),
            const SizedBox(height: 10),
            if (teachers.isEmpty)
              const Text('ما في معلم متاح لنفس المادة في الزمن ده.')
            else ...[
              DropdownButtonFormField<int>(
                  initialValue: _teacher,
                  isExpanded: true,
                  decoration: const InputDecoration(labelText: 'المعلم البديل'),
                  items: [
                    for (final t in teachers)
                      DropdownMenuItem(
                          value: t['id'] as int,
                          child: Text('${t['full_name']}'))
                  ],
                  onChanged:
                      _busy ? null : (v) => setState(() => _teacher = v)),
              const SizedBox(height: 10),
              FilledButton(
                  onPressed: _busy || _teacher == null
                      ? null
                      : () => _send('cover', swapDay),
                  child: const Text('إرسال طلب التغطية')),
            ],
          ]),
          _card([
            _heading(context, 'تبديل حصتين'),
            const Text(
                'كل معلم يقدّم مادته لنفس الفصل في وقت زميله. قبول الزميل بيأكد التبديل.'),
            const SizedBox(height: 10),
            OutlinedButton(
                onPressed: _busy
                    ? null
                    : () => _pick(swapDay, data['today'] as String),
                child: Text('تاريخ الحصة التانية: \u2066$swapDay\u2069')),
            if (swaps.isEmpty)
              const Text('ما في حصة قابلة للتبديل في اليوم المختار.')
            else ...[
              DropdownButtonFormField<int>(
                  key: ValueKey(swapDay),
                  initialValue: _other,
                  isExpanded: true,
                  decoration: const InputDecoration(labelText: 'الحصة التانية'),
                  items: [
                    for (final s in swaps)
                      DropdownMenuItem(
                          value: s['slot_id'] as int,
                          child: Text(
                              '${s['subject']} · ${s['teacher']} · ${_time(s['starts_at'])}',
                              overflow: TextOverflow.ellipsis))
                  ],
                  onChanged: _busy ? null : (v) => setState(() => _other = v)),
              const SizedBox(height: 10),
              FilledButton(
                  onPressed: _busy || _other == null
                      ? null
                      : () => _send('swap', swapDay),
                  child: const Text('إرسال طلب التبديل')),
            ],
          ]),
        ]);
      }, disabled: _busy);
}

class CoverRequestScreen extends StatefulWidget {
  const CoverRequestScreen(
      {super.key, required this.id, this.staff = false, this.load, this.write});
  final int id;
  final bool staff;
  final Future<Map<String, dynamic>> Function()? load;
  final Future<void> Function(String, int, String?)? write;
  @override
  State<CoverRequestScreen> createState() => _CoverRequestScreenState();
}

class _CoverRequestScreenState extends State<CoverRequestScreen> {
  bool _busy = false;
  late Future<Map<String, dynamic>> _data = _load();
  Future<Map<String, dynamic>> _load() =>
      widget.load?.call() ??
      ApiClient.instance.fetchCoverRequest(widget.id, staff: widget.staff);
  void _refresh() => setState(() {
        _data = _load();
      });

  Future<void> _decide(String action, int revision, bool swap) async {
    final reason = action == 'cancel'
        ? await showDialog<String>(
            context: context, builder: (_) => const _CancelReason())
        : null;
    if (!mounted || action == 'cancel' && reason == null) {
      return;
    }
    if (action == 'accept' || action == 'approve') {
      final info = action == 'approve'
          ? 'الاعتماد حيغير التعيين للحصة المحددة.'
          : swap
              ? 'القبول حيأكد تبديل الحصتين مع بعض.'
              : 'قبولك بيتبعو اعتماد المشرف قبل تغيير الحصة.';
      final confirmed = await showDialog<bool>(
          context: context,
          builder: (c) => Directionality(
              textDirection: TextDirection.rtl,
              child: AlertDialog(
                  title: Text(_labels[action]!),
                  content: Text(info),
                  actions: [
                    TextButton(
                        onPressed: () => Navigator.pop(c, false),
                        child: const Text('رجوع')),
                    FilledButton(
                        onPressed: () => Navigator.pop(c, true),
                        child: const Text('تأكيد'))
                  ])));
      if (!mounted || confirmed != true) {
        return;
      }
    }
    setState(() => _busy = true);
    try {
      await (widget.write?.call(action, revision, reason) ??
          ApiClient.instance.decideCover(widget.id, action, revision,
              staff: widget.staff, reason: reason));
      if (mounted) _refresh();
    } catch (e) {
      if (mounted) _notice(context, e);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) =>
      _page('تفاصيل طلب الحصة', _data, _refresh, (data) {
        final item = _map(data['cover']);
        final actions = _map(data['actions']);
        final first = _map(item['first']);
        final second = _map(item['second']);
        final swap = item['kind'] == 'swap';
        final confirmed = item['state'] == 'confirmed';
        final mine = data['mine'];
        Widget slot(Map<String, dynamic> o, String label, dynamic owner,
                dynamic replacement, dynamic subject, bool open) =>
            _card([
              _heading(context, label),
              Text(_class(o)),
              Text('${_when(o)} · \u2066${o['date']}\u2069'),
              Text('في الجدول: $owner'),
              Text(
                  '${confirmed ? 'المعلم بعد التغيير' : 'المعلم المقترح'}: $replacement · $subject'),
              if (o['actual_teacher'] != null)
                Text('المعلم المنفّذ: ${o['actual_teacher']}'),
              if (open)
                OutlinedButton(
                    onPressed: () => Navigator.of(context).push(
                        MaterialPageRoute(
                            builder: (_) => _CoverLesson(
                                slot: o['slot_id'] as int,
                                date: o['date'] as String))),
                    child: const Text('فتح درس الحصة')),
            ]);
        return ListView(padding: const EdgeInsets.all(16), children: [
          _card([
            _heading(context, _type(item['kind'])),
            Text(_state(item)),
            if (item['note'] != null) Text('الملاحظة: ${item['note']}'),
            if (item['resolution_note'] != null)
              Text('سبب الإلغاء: ${item['resolution_note']}')
          ]),
          slot(
              first,
              swap ? 'الحصة الأولى' : 'الحصة المطلوب تغطيتها',
              item['from_teacher'],
              item['to_teacher'],
              swap ? second['subject'] : first['subject'],
              !widget.staff && confirmed && mine == item['to_employee_id']),
          if (swap)
            slot(
                second,
                'الحصة التانية',
                item['to_teacher'],
                item['from_teacher'],
                first['subject'],
                !widget.staff && confirmed && mine == item['from_employee_id']),
          _card([
            Text(swap
                ? 'التبديل بيتأكد بقبول الزميل، والمشرف بيشوفه للمتابعة.'
                : 'موافقة الزميل ما بتغير الجدول قبل اعتماد المشرف.'),
            if (actions.values.contains(true)) const SizedBox(height: 8),
            for (final label in _labels.entries)
              if (actions[label.key] == true)
                if (label.key == 'accept' || label.key == 'approve')
                  FilledButton(
                      onPressed: _busy
                          ? null
                          : () =>
                              _decide(label.key, item['revision'] as int, swap),
                      child: Text(label.value))
                else
                  OutlinedButton(
                      onPressed: _busy
                          ? null
                          : () =>
                              _decide(label.key, item['revision'] as int, swap),
                      child: Text(label.value)),
          ]),
        ]);
      }, disabled: _busy);
}

class _CancelReason extends StatefulWidget {
  const _CancelReason();
  @override
  State<_CancelReason> createState() => _CancelReasonState();
}

class _CancelReasonState extends State<_CancelReason> {
  final _text = TextEditingController();
  @override
  void dispose() {
    _text.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => Directionality(
      textDirection: TextDirection.rtl,
      child: AlertDialog(
          title: const Text('إلغاء التغطية'),
          content: TextField(
              controller: _text,
              maxLength: 320,
              maxLines: 2,
              onChanged: (_) => setState(() {}),
              decoration: const InputDecoration(labelText: 'سبب الإلغاء')),
          actions: [
            TextButton(
                onPressed: () => Navigator.pop(context),
                child: const Text('رجوع')),
            FilledButton(
                onPressed: _text.text.trim().isEmpty
                    ? null
                    : () => Navigator.pop(context, _text.text.trim()),
                child: const Text('إلغاء التغطية'))
          ]));
}

class _CoverLesson extends StatefulWidget {
  const _CoverLesson({required this.slot, required this.date});
  final int slot;
  final String date;
  @override
  State<_CoverLesson> createState() => _CoverLessonState();
}

class _CoverLessonState extends State<_CoverLesson> {
  final _title = TextEditingController();
  final _notes = TextEditingController();
  String _state = 'planned';
  bool _busy = false;
  late Future<Map<String, dynamic>> _data = _load();
  Future<Map<String, dynamic>> _load() async {
    final data =
        await ApiClient.instance.fetchCoverLesson(widget.slot, widget.date);
    final lesson = _map(data['lesson']);
    if (mounted) {
      _title.text = lesson['title']?.toString() ?? '';
      _notes.text = lesson['notes']?.toString() ?? '';
      _state = lesson['state']?.toString() ?? 'planned';
    }
    return data;
  }

  void _refresh() => setState(() {
        _data = _load();
      });
  @override
  void dispose() {
    _title.dispose();
    _notes.dispose();
    super.dispose();
  }

  Future<void> _save(int revision) async {
    setState(() => _busy = true);
    try {
      await ApiClient.instance.saveCoverLesson(widget.slot, widget.date, {
        'title': _title.text.trim(),
        'notes': _notes.text.trim(),
        'state': _state,
        'revision': revision
      });
      if (mounted) {
        _refresh();
        _notice(context, 'تم حفظ درس الحصة البديلة.');
      }
    } catch (e) {
      if (mounted) _notice(context, e);
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) =>
      _page('درس الحصة البديلة', _data, _refresh, (data) {
        final slot = _map(data['slot']);
        final lesson = _map(data['lesson']);
        return ListView(padding: const EdgeInsets.all(16), children: [
          _card([
            _heading(context, _class(slot)),
            Text('${_when(slot)} · \u2066${widget.date}\u2069'),
            if (lesson['actual_teacher'] != null)
              Text('المعلم المنفّذ: ${lesson['actual_teacher']}'),
            const Text('الوصول للدرس ده بس. حضور الطلاب الرسمي ما بيتغير.')
          ]),
          _card([
            TextField(
                controller: _title,
                enabled: !_busy,
                maxLength: 160,
                onChanged: (_) => setState(() {}),
                decoration: const InputDecoration(labelText: 'عنوان الدرس')),
            TextField(
                controller: _notes,
                enabled: !_busy,
                maxLength: 1000,
                maxLines: 3,
                decoration:
                    const InputDecoration(labelText: 'ملاحظات (اختياري)')),
            DropdownButtonFormField<String>(
                initialValue: _state,
                decoration: const InputDecoration(labelText: 'حالة الحصة'),
                items: [
                  if (lesson['state'] != 'taught')
                    const DropdownMenuItem(
                        value: 'planned', child: Text('مجهّزة')),
                  if (data['canMarkTaught'] == true)
                    const DropdownMenuItem(
                        value: 'taught', child: Text('اتقدّمت')),
                ],
                onChanged: _busy
                    ? null
                    : (v) => setState(() => _state = v ?? 'planned')),
            const SizedBox(height: 12),
            FilledButton(
                onPressed: _busy || _title.text.trim().isEmpty
                    ? null
                    : () => _save(data['revision'] as int),
                child: const Text('حفظ درس الحصة البديلة')),
          ]),
        ]);
      }, disabled: _busy);
}
