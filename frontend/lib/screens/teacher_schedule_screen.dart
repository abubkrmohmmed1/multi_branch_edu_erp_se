import 'dart:async';

import 'package:flutter/material.dart';

import '../services/api_client.dart';

const lessonWeekdays = {
  1: 'الاثنين',
  2: 'الثلاثاء',
  3: 'الأربعاء',
  4: 'الخميس',
  5: 'الجمعة',
  6: 'السبت',
  7: 'الأحد',
};
const lessonStatuses = {
  'present': 'حاضر',
  'absent': 'غائب',
  'late': 'متأخر',
  'excused': 'بعذر'
};

class TeacherScheduleScreen extends StatefulWidget {
  const TeacherScheduleScreen(
      {super.key,
      required this.section,
      required this.subject,
      this.loadSchedule});
  final int section;
  final int subject;
  final Future<Map<String, dynamic>> Function()? loadSchedule;

  @override
  State<TeacherScheduleScreen> createState() => _TeacherScheduleScreenState();
}

class _TeacherScheduleScreenState extends State<TeacherScheduleScreen>
    with WidgetsBindingObserver {
  late Future<Map<String, dynamic>> _future = _load();
  Future<Map<String, dynamic>> _load() =>
      widget.loadSchedule?.call() ??
      ApiClient.instance.fetchTeacherSchedule(widget.section, widget.subject);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) unawaited(_refresh());
  }

  Future<void> _refresh() async {
    final next = _load();
    setState(() {
      _future = next;
    });
    try {
      await next;
    } catch (_) {/* Do not display the old schedule if access changed. */}
  }

  Future<void> _open(Map slot, String date) async {
    await Navigator.of(context).push(MaterialPageRoute(
        builder: (_) => LessonPlanScreen(
              section: widget.section,
              subject: widget.subject,
              slot: slot['id'] as int,
              date: date,
            )));
    if (mounted) unawaited(_refresh());
  }

  Future<void> _pick(Map slot) async {
    final last = DateTime.parse(slot['latest_lesson_date'] as String);
    final a = DateTime.parse(slot['starts_on'] as String);
    final b = DateTime.parse(slot['assigned_from'] as String);
    final first = a.isAfter(b) ? a : b;
    final choice = await showDatePicker(
        context: context,
        initialDate: last,
        firstDate: first,
        lastDate: last,
        selectableDayPredicate: (d) => d.weekday == slot['weekday'],
        helpText: 'تاريخ الحصة');
    if (choice != null && mounted)
      await _open(slot, choice.toIso8601String().split('T').first);
  }

  String _clock(Object? time) => time.toString().substring(0, 5);

  @override
  Widget build(BuildContext context) => Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
        appBar: AppBar(title: const Text('الجدول ودرس الحصة')),
        body: FutureBuilder<Map<String, dynamic>>(
            future: _future,
            builder: (context, snapshot) {
              if (snapshot.connectionState != ConnectionState.done)
                return const Center(child: CircularProgressIndicator());
              if (snapshot.hasError)
                return Center(
                    child: TextButton(
                        onPressed: _refresh,
                        child: const Text('الجدول غير متاح. حاول من جديد.')));
              final data = snapshot.requireData;
              final pair = data['pair'] as Map;
              final slots = data['slots'] as List;
              return RefreshIndicator(
                  onRefresh: _refresh,
                  child: ListView(
                    padding: const EdgeInsets.all(16),
                    physics: const AlwaysScrollableScrollPhysics(),
                    children: [
                      Text(
                          '${pair['grade']} · ${pair['section']} · ${pair['subject']}',
                          style: Theme.of(context).textTheme.titleLarge),
                      Text('${pair['branch']}'),
                      const Text(
                          'اختار الحصة عشان تحدد درس اليوم. حضور الطلاب بيتسجل مرة واحدة في اليوم.'),
                      const SizedBox(height: 12),
                      if (slots.isEmpty)
                        const ListTile(
                            title: Text('لسه ما في حصص متجدولة للمادة دي.')),
                      for (final raw in slots) ...[
                        Builder(builder: (context) {
                          final slot = raw as Map;
                          final date = slot['latest_lesson_date'] as String?;
                          return Card(
                              child: Padding(
                                  padding: const EdgeInsets.all(16),
                                  child: Column(
                                      crossAxisAlignment:
                                          CrossAxisAlignment.start,
                                      children: [
                                        Text(
                                            '${lessonWeekdays[slot['weekday']]} · الحصة ${slot['period_number']}',
                                            style: Theme.of(context)
                                                .textTheme
                                                .titleMedium),
                                        Text(
                                            '\u2066${_clock(slot['starts_at'])} - ${_clock(slot['ends_at'])}\u2069${slot['room'] == null ? '' : ' · ${slot['room']}'}'),
                                        if ((slot['ends_before'] as String)
                                                .compareTo(
                                                    data['today'] as String) <=
                                            0)
                                          const Text('فترة سابقة'),
                                        if (data['canLesson'] == true &&
                                            date != null)
                                          Wrap(
                                              spacing: 6,
                                              runSpacing: 4,
                                              children: [
                                                FilledButton(
                                                    onPressed: () =>
                                                        _open(slot, date),
                                                    child: Text(
                                                        'درس الحصة · \u2066$date\u2069')),
                                                TextButton(
                                                    onPressed: () =>
                                                        _pick(slot),
                                                    child: const Text(
                                                        'درس بتاريخ تاني')),
                                              ]),
                                      ])));
                        }),
                      ],
                    ],
                  ));
            }),
      ));
}

class DailyAttendanceScreen extends StatefulWidget {
  const DailyAttendanceScreen(
      {super.key,
      required this.section,
      required this.date,
      this.duty = false,
      this.read,
      this.write});
  final int section;
  final String date;
  final bool duty;
  final Future<Map<String, dynamic>> Function()? read;
  final Future<void> Function(int revision, List<Map<String, dynamic>> marks)?
      write;

  @override
  State<DailyAttendanceScreen> createState() => _DailyAttendanceScreenState();
}

class _DailyAttendanceScreenState extends State<DailyAttendanceScreen> {
  late Future<Map<String, dynamic>> _future = _load();
  final _changed = <int, String>{};
  bool _saving = false;
  Future<Map<String, dynamic>> _load() =>
      widget.read?.call() ??
      ApiClient.instance
          .fetchDailyAttendance(widget.section, widget.date, duty: widget.duty);

  Future<void> _reload() async {
    final next = _load();
    setState(() {
      _future = next;
      _changed.clear();
    });
    try {
      await next;
    } catch (_) {/* Current response controls access. */}
  }

  Future<void> _save(int revision) async {
    if (_saving || _changed.isEmpty) return;
    setState(() => _saving = true);
    final marks = [
      for (final pair in _changed.entries)
        {'student_id': pair.key, 'status': pair.value}
    ];
    try {
      await (widget.write?.call(revision, marks) ??
          ApiClient.instance.saveDailyAttendance(
              widget.section, widget.date, revision, marks,
              duty: widget.duty));
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
          const SnackBar(content: Text('تم حفظ الحضور. ما اتبعت أي إشعارات.')));
      await _reload();
    } catch (error) {
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(
          content: Text(error.toString().replaceFirst('Exception: ', ''))));
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) => Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
        appBar: AppBar(title: const Text('كشف حضور اليوم'), actions: [
          IconButton(
              onPressed: _saving ? null : _reload,
              icon: const Icon(Icons.refresh),
              tooltip: 'تحديث الكشف')
        ]),
        body: FutureBuilder<Map<String, dynamic>>(
            future: _future,
            builder: (context, snapshot) {
              if (snapshot.connectionState != ConnectionState.done)
                return const Center(child: CircularProgressIndicator());
              if (snapshot.hasError)
                return Center(
                    child: TextButton(
                        onPressed: _reload,
                        child: const Text('الكشف غير متاح. حاول من جديد.')));
              final data = snapshot.requireData;
              final ctx = data['ctx'] as Map;
              final roster = data['students'] as List;
              final write = data['writable'] == true;
              return ListView(padding: const EdgeInsets.all(16), children: [
                Text('${ctx['grade']} · ${ctx['section']} · ${ctx['branch']}',
                    style: Theme.of(context).textTheme.titleLarge),
                Text(
                    '\u2066${widget.date}\u2069 · تسجيل واحد للطالب في اليوم.'),
                if (!write) const Text('الكشف للعرض فقط.'),
                if (write && data['correctionsOnly'] == true)
                  const Text('الإدارة بتراجع وبتصحح الحضور المسجل من المكلّف.'),
                const SizedBox(height: 16),
                if (roster.isEmpty)
                  const Text('ما في طلاب مقيدين في التاريخ ده.'),
                for (final raw in roster)
                  Builder(builder: (context) {
                    final student = raw as Map;
                    final id = student['id'] as int;
                    final status = student['status'] as String?;
                    return Card(
                        child: Padding(
                            padding: const EdgeInsets.all(12),
                            child: Column(
                                crossAxisAlignment: CrossAxisAlignment.stretch,
                                children: [
                                  Text('${student['full_name']}',
                                      style: Theme.of(context)
                                          .textTheme
                                          .titleMedium),
                                  Text(
                                      '\u2066${student['academic_code']}\u2069'),
                                  if (write && student['editable'] == true)
                                    DropdownButton<String>(
                                      value: _changed[id] ?? status ?? '',
                                      isExpanded: true,
                                      items: [
                                        if (status == null)
                                          const DropdownMenuItem(
                                              value: '',
                                              child: Text('ما اتسجل')),
                                        for (final item
                                            in lessonStatuses.entries)
                                          DropdownMenuItem(
                                              value: item.key,
                                              child: Text(item.value))
                                      ],
                                      onChanged: _saving
                                          ? null
                                          : (value) => setState(() {
                                                if (value == null ||
                                                    value.isEmpty ||
                                                    value == status) {
                                                  _changed.remove(id);
                                                } else {
                                                  _changed[id] = value;
                                                }
                                              }),
                                    )
                                  else
                                    Text(
                                        '${lessonStatuses[status] ?? 'ما اتسجل'}${student['locked_mark'] == true ? ' · محفوظ مسبقاً' : ''}'),
                                ])));
                  }),
                if (write && roster.any((s) => s['editable'] == true)) ...[
                  const Text('ما بنسجل حالة لأي طالب تلقائياً.'),
                  FilledButton(
                      onPressed: _changed.isEmpty || _saving
                          ? null
                          : () => _save(data['revision'] as int),
                      child: Text(_saving ? 'جاري الحفظ…' : 'حفظ الحضور')),
                ],
              ]);
            }),
      ));
}

class AttendanceDutiesScreen extends StatefulWidget {
  const AttendanceDutiesScreen({super.key});
  @override
  State<AttendanceDutiesScreen> createState() => _AttendanceDutiesScreenState();
}

class _AttendanceDutiesScreenState extends State<AttendanceDutiesScreen> {
  late Future<Map<String, dynamic>> _data =
      ApiClient.instance.fetchAttendanceDuties();

  Future<void> _reload() async {
    final next = ApiClient.instance.fetchAttendanceDuties();
    setState(() {
      _data = next;
    });
    try {
      await next;
    } catch (_) {}
  }

  Future<void> _open(Map section, bool pick) async {
    final today = DateTime.parse(section['today'] as String);
    final choice = pick
        ? await showDatePicker(
            context: context,
            initialDate: today,
            firstDate: DateTime.parse(section['starts_on'] as String),
            lastDate: today)
        : today;
    if (choice == null || !mounted) return;
    await Navigator.of(context).push(MaterialPageRoute(
        builder: (_) => DailyAttendanceScreen(
            section: section['id'] as int,
            date: choice.toIso8601String().split('T').first,
            duty: true)));
    if (mounted) unawaited(_reload());
  }

  @override
  Widget build(BuildContext context) => Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
        appBar: AppBar(title: const Text('فصول التحضير المكلّف بيها')),
        body: FutureBuilder<Map<String, dynamic>>(
            future: _data,
            builder: (context, snapshot) {
              if (snapshot.connectionState != ConnectionState.done)
                return const Center(child: CircularProgressIndicator());
              if (snapshot.hasError)
                return Center(
                    child: TextButton(
                        onPressed: _reload,
                        child:
                            const Text('تعذر جلب التكليفات. حاول من جديد.')));
              final sections = snapshot.requireData['sections'] as List;
              return RefreshIndicator(
                  onRefresh: _reload,
                  child: ListView(
                      physics: const AlwaysScrollableScrollPhysics(),
                      padding: const EdgeInsets.all(16),
                      children: [
                        if (sections.isEmpty)
                          const Text('لسه ما عندك تكليف بالحضور اليومي.'),
                        for (final row in sections)
                          Card(
                              child: Padding(
                                  padding: const EdgeInsets.all(12),
                                  child: Column(
                                      crossAxisAlignment:
                                          CrossAxisAlignment.start,
                                      children: [
                                        Text(
                                            '${row['grade']} · ${row['section']}',
                                            style: Theme.of(context)
                                                .textTheme
                                                .titleMedium),
                                        Text('${row['branch']}'),
                                        Wrap(spacing: 8, children: [
                                          FilledButton(
                                              onPressed: () =>
                                                  _open(row as Map, false),
                                              child: const Text('حضور اليوم')),
                                          TextButton(
                                              onPressed: () =>
                                                  _open(row as Map, true),
                                              child: const Text('تاريخ تاني'))
                                        ]),
                                      ]))),
                      ]));
            }),
      ));
}

class LessonPlanScreen extends StatefulWidget {
  const LessonPlanScreen(
      {super.key,
      required this.section,
      required this.subject,
      required this.slot,
      required this.date,
      this.read,
      this.write});
  final int section, subject, slot;
  final String date;
  final Future<Map<String, dynamic>> Function()? read;
  final Future<void> Function(Map<String, dynamic>)? write;

  @override
  State<LessonPlanScreen> createState() => _LessonPlanScreenState();
}

class _LessonPlanScreenState extends State<LessonPlanScreen> {
  final _title = TextEditingController();
  final _notes = TextEditingController();
  bool _saving = false;
  String _state = 'planned';
  late Future<Map<String, dynamic>> _data = _load();

  Future<Map<String, dynamic>> _load() async {
    final result = await (widget.read?.call() ??
        ApiClient.instance.fetchTeacherLesson(
            widget.section, widget.subject, widget.slot, widget.date));
    if (mounted) {
      final lesson = result['lesson'] as Map?;
      _title.text = lesson?['title'] as String? ?? '';
      _notes.text = lesson?['notes'] as String? ?? '';
      _state = lesson?['state'] as String? ?? 'planned';
    }
    return result;
  }

  @override
  void dispose() {
    _title.dispose();
    _notes.dispose();
    super.dispose();
  }

  Future<void> _save(int rev) async {
    if (_saving) return;
    if (_title.text.trim().isEmpty) {
      ScaffoldMessenger.of(context)
          .showSnackBar(const SnackBar(content: Text('اكتب عنوان الدرس.')));
      return;
    }
    setState(() => _saving = true);
    try {
      final fields = {
        'title': _title.text.trim(),
        'notes': _notes.text.trim(),
        'state': _state,
        'revision': rev
      };
      await (widget.write?.call(fields) ??
          ApiClient.instance.saveTeacherLesson(widget.section, widget.subject,
              widget.slot, widget.date, fields));
      if (!mounted) return;
      ScaffoldMessenger.of(context)
          .showSnackBar(const SnackBar(content: Text('تم حفظ درس الحصة.')));
      final next = _load();
      setState(() {
        _data = next;
      });
      try {
        await next;
      } catch (_) {}
    } catch (error) {
      if (mounted)
        ScaffoldMessenger.of(context).showSnackBar(SnackBar(
            content: Text(error.toString().replaceFirst('Exception: ', ''))));
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) => Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
        appBar: AppBar(title: const Text('درس الحصة')),
        body: FutureBuilder<Map<String, dynamic>>(
            future: _data,
            builder: (context, snapshot) {
              if (snapshot.connectionState != ConnectionState.done)
                return const Center(child: CircularProgressIndicator());
              if (snapshot.hasError)
                return Center(
                    child: TextButton(
                        onPressed: () {
                          final next = _load();
                          setState(() {
                            _data = next;
                          });
                        },
                        child:
                            const Text('درس الحصة غير متاح. حاول من جديد.')));
              final data = snapshot.requireData;
              final slot = data['slot'] as Map;
              final lesson = data['lesson'] as Map?;
              final students = data['students'] as List;
              final effectiveCover = data['effectiveCover'] as Map?;
              return ListView(padding: const EdgeInsets.all(16), children: [
                Text(
                    '${slot['grade']} · ${slot['section']} · ${slot['subject']}',
                    style: Theme.of(context).textTheme.titleLarge),
                Text(
                    '${lessonWeekdays[slot['weekday']]} · الحصة ${slot['period_number']} · \u2066${widget.date}\u2069'),
                if (lesson?['actual_teacher'] != null)
                  Text('المعلم المنفّذ: ${lesson!['actual_teacher']}'),
                if (effectiveCover != null)
                  Padding(
                      padding: const EdgeInsets.symmetric(vertical: 12),
                      child: Text(
                          'الحصة دي فيها تغطية أو تبديل مؤكد: ${effectiveCover['teacher']} · ${effectiveCover['subject']}. التسجيل من حساب المعلم البديل.'))
                else ...[
                  const SizedBox(height: 14),
                  TextField(
                      controller: _title,
                      maxLength: 160,
                      decoration:
                          const InputDecoration(labelText: 'عنوان الدرس')),
                  TextField(
                      controller: _notes,
                      maxLength: 1000,
                      maxLines: 3,
                      decoration: const InputDecoration(
                          labelText: 'ملاحظات (اختياري)')),
                  DropdownButtonFormField<String>(
                      initialValue: _state,
                      key: ValueKey(data['revision']),
                      decoration:
                          const InputDecoration(labelText: 'حالة الحصة'),
                      items: [
                        if (lesson?['state'] != 'taught')
                          const DropdownMenuItem(
                              value: 'planned', child: Text('مجهّزة')),
                        const DropdownMenuItem(
                            value: 'taught', child: Text('اتقدّمت')),
                      ],
                      onChanged: _saving
                          ? null
                          : (value) => _state = value ?? 'planned'),
                  FilledButton(
                      onPressed:
                          _saving ? null : () => _save(data['revision'] as int),
                      child: const Text('حفظ درس الحصة')),
                ],
                if (students.isNotEmpty) ...[
                  const SizedBox(height: 12),
                  Text('حضور اليوم (عرض فقط)',
                      style: Theme.of(context).textTheme.titleMedium),
                  for (final student in students)
                    ListTile(
                        title: Text('${student['full_name']}'),
                        trailing: Text(
                            lessonStatuses[student['status']] ?? 'ما اتسجل')),
                ],
              ]);
            }),
      ));
}
