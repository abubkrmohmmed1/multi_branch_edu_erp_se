import 'package:flutter/material.dart';

import '../services/api_client.dart';
import 'teacher_schedule_screen.dart';

class AdminAcademicScheduleScreen extends StatefulWidget {
  const AdminAcademicScheduleScreen({super.key, this.initialBranch});
  final int? initialBranch;

  @override
  State<AdminAcademicScheduleScreen> createState() =>
      _AdminAcademicScheduleScreenState();
}

class _AdminAcademicScheduleScreenState
    extends State<AdminAcademicScheduleScreen> {
  final api = ApiClient.instance;
  late int? _branch = widget.initialBranch;
  int? _year;
  int? _section;
  late Future<Map<String, dynamic>> _data = _load();

  Future<Map<String, dynamic>> _load() =>
      api.fetchAdminSchedule(branch: _branch, year: _year, section: _section);

  Future<void> _refresh() async {
    if (!mounted) return;
    final next = _load();
    setState(() {
      _data = next;
    });
    try {
      await next;
    } catch (_) {/* FutureBuilder shows the error. */}
  }

  Future<void> _attendance(Map data) async {
    final year = data['selectedYear'] as Map;
    final today = data['today'] as String;
    final last = DateTime.parse(today.compareTo(year['ends_on'] as String) > 0
        ? year['ends_on'] as String
        : today);
    final date = await showDatePicker(
        context: context,
        initialDate: last,
        firstDate: DateTime.parse(year['starts_on'] as String),
        lastDate: last,
        helpText: 'تاريخ حضور اليوم');
    if (date == null || !mounted) return;
    await Navigator.of(context).push(MaterialPageRoute(
        builder: (_) => DailyAttendanceScreen(
            section: data['section'] as int, date: _iso(date))));
  }

  Future<void> _assignDuty(Map data) async {
    final year = data['selectedYear'] as Map;
    final choices =
        ((data['dutyOptions'] as Map)['officers'] as List).cast<Map>();
    final today = data['today'] as String;
    final from = DateTime.parse(today.compareTo(year['starts_on'] as String) < 0
        ? year['starts_on'] as String
        : today);
    final until =
        DateTime.parse(year['ends_on'] as String).add(const Duration(days: 1));
    final saved = await showDialog<bool>(
        context: context,
        barrierDismissible: false,
        builder: (_) => _DutyDialog(
              choices: choices,
              from: from,
              until: until,
              save: (fields) =>
                  api.assignAttendanceDuty(data['section'] as int, fields),
            ));
    if (saved == true) await _refresh();
  }

  Future<void> _endDuty(Map duty, String today) async {
    final first = DateTime.parse(
        today.compareTo(duty['starts_on'] as String) < 0
            ? duty['starts_on'] as String
            : today);
    final last = DateTime.parse(duty['ends_before'] as String)
        .subtract(const Duration(days: 1));
    if (last.isBefore(first)) return;
    final date = await showDatePicker(
        context: context,
        initialDate: first,
        firstDate: first,
        lastDate: last,
        helpText: 'أول يوم بدون التكليف');
    if (date == null || !mounted) return;
    final ends = _iso(date);
    final approved = await showDialog<bool>(
        context: context,
        builder: (ctx) => AlertDialog(
                title: const Text('إنهاء التكليف'),
                content:
                    Text('إنهاء تكليف ${duty['name']} من \u2066$ends\u2069؟'),
                actions: [
                  TextButton(
                      onPressed: () => Navigator.pop(ctx, false),
                      child: const Text('إلغاء')),
                  FilledButton(
                      onPressed: () => Navigator.pop(ctx, true),
                      child: const Text('إنهاء')),
                ]));
    if (approved != true || !mounted) return;
    try {
      await api.endAttendanceDuty(duty['id'] as int, ends);
      await _refresh();
    } catch (error) {
      if (mounted)
        ScaffoldMessenger.of(context)
            .showSnackBar(SnackBar(content: Text(_message(error))));
    }
  }

  Future<void> _add(Map data) async {
    final saved = await showDialog<bool>(
        context: context,
        barrierDismissible: false,
        builder: (_) => _SlotDialog(
              assignments: (data['assignments'] as List).cast<Map>(),
              today: data['today'] as String,
              save: (fields) =>
                  api.createAcademicSlot(data['section'] as int, fields),
            ));
    if (saved == true) await _refresh();
  }

  Future<void> _end(Map slot, String today) async {
    final start = DateTime.parse(
        (slot['starts_on'] as String).compareTo(today) > 0
            ? slot['starts_on'] as String
            : today);
    final last = DateTime.parse(slot['ends_before'] as String)
        .subtract(const Duration(days: 1));
    if (last.isBefore(start)) return;
    final choice = await showDatePicker(
        context: context,
        initialDate: start,
        firstDate: start,
        lastDate: last,
        helpText: 'أول يوم بدون الحصة');
    if (choice == null || !mounted) return;
    final date = _iso(choice);
    final confirmed = await showDialog<bool>(
        context: context,
        builder: (ctx) => AlertDialog(
              title: const Text('إيقاف الحصة'),
              content: Text(
                  'إيقاف التكرار ابتداءً من \u2066$date\u2069؟ الحضور المحفوظ ما بيتحذف.'),
              actions: [
                TextButton(
                    onPressed: () => Navigator.pop(ctx, false),
                    child: const Text('إلغاء')),
                FilledButton(
                    onPressed: () => Navigator.pop(ctx, true),
                    child: const Text('إيقاف'))
              ],
            ));
    if (confirmed != true || !mounted) return;
    try {
      await api.endAcademicSlot(slot['id'] as int, date);
      await _refresh();
    } catch (error) {
      if (mounted)
        ScaffoldMessenger.of(context)
            .showSnackBar(SnackBar(content: Text(_message(error))));
    }
  }

  Widget _selector(List list, int? selected, String label,
          String Function(Map) name, ValueChanged<int?> change) =>
      DropdownButtonFormField<int>(
        key: ValueKey('$label:$selected'),
        initialValue: selected,
        isExpanded: true,
        decoration: InputDecoration(labelText: label),
        items: [
          for (final row in list)
            DropdownMenuItem(
                value: row['id'] as int,
                child: Text(name(row as Map), overflow: TextOverflow.ellipsis))
        ],
        onChanged: change,
      );

  @override
  Widget build(BuildContext context) => Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
        appBar: AppBar(title: const Text('الجدول والحضور')),
        body: FutureBuilder<Map<String, dynamic>>(
            future: _data,
            builder: (context, snapshot) {
              if (snapshot.connectionState != ConnectionState.done)
                return const Center(child: CircularProgressIndicator());
              if (snapshot.hasError)
                return Center(
                    child: TextButton(
                        onPressed: _refresh,
                        child: Text(_message(snapshot.error!))));
              final data = snapshot.requireData;
              final today = data['today'] as String;
              final branches = data['branches'] as List;
              final years = data['years'] as List;
              final sections = data['sections'] as List;
              final selectedYear = data['selectedYear'] as Map?;
              final selectedSection = data['selectedSection'] as Map?;
              final canDaily = data['canAttendance'] == true &&
                  selectedYear != null &&
                  selectedSection != null;
              final dutyOptions = data['dutyOptions'] as Map;
              final slots = data['slots'] as List;
              return RefreshIndicator(
                  onRefresh: _refresh,
                  child: ListView(
                      padding: const EdgeInsets.all(16),
                      physics: const AlwaysScrollableScrollPhysics(),
                      children: [
                        const Text(
                            'الجدول مبني على إسنادات الفصل. الحضور اليومي القديم ما اتغيّر.'),
                        const SizedBox(height: 10),
                        if (branches.isNotEmpty)
                          _selector(branches, data['branch'] as int, 'الفرع',
                              (b) => b['name'].toString(), (value) {
                            _branch = value;
                            _year = null;
                            _section = null;
                            _refresh();
                          }),
                        if (years.isNotEmpty)
                          _selector(
                              years,
                              data['year'] as int,
                              'السنة الدراسية',
                              (y) => '\u2066${y['name']}\u2069 · ${const {
                                    'active': 'مفعّلة',
                                    'draft': 'تحت التجهيز',
                                    'closed': 'مقفولة'
                                  }[y['state']]}', (value) {
                            _branch = data['branch'] as int;
                            _year = value;
                            _section = null;
                            _refresh();
                          }),
                        if (sections.isNotEmpty)
                          _selector(sections, data['section'] as int, 'الفصل',
                              (s) => '${s['grade']} · ${s['name']}', (value) {
                            _branch = data['branch'] as int;
                            _year = data['year'] as int;
                            _section = value;
                            _refresh();
                          }),
                        const SizedBox(height: 12),
                        if (canDaily) ...[
                          if (selectedYear['state'] != 'draft' &&
                              (selectedYear['starts_on'] as String)
                                      .compareTo(today) <=
                                  0)
                            FilledButton(
                                onPressed: () => _attendance(data),
                                child: const Text('فتح كشف حضور اليوم')),
                          Text('المكلّف بالتحضير اليومي',
                              style: Theme.of(context).textTheme.titleMedium),
                          for (final duty in dutyOptions['duties'] as List)
                            ListTile(
                                title: Text('${duty['name']}'),
                                subtitle: Text(
                                    '\u2066${duty['starts_on']}\u2069 إلى قبل \u2066${duty['ends_before']}\u2069'),
                                trailing: selectedYear['state'] != 'closed' &&
                                        (duty['ends_before'] as String)
                                                .compareTo(today) >
                                            0 &&
                                        (duty['ends_before'] as String)
                                                .compareTo(duty['starts_on']
                                                    as String) >
                                            0
                                    ? TextButton(
                                        onPressed: () =>
                                            _endDuty(duty as Map, today),
                                        child: const Text('إنهاء'))
                                    : null),
                          if ((dutyOptions['duties'] as List).isEmpty)
                            const Text('لسه ما في تكليف للفصل ده.'),
                          if (selectedYear['state'] != 'closed' &&
                              selectedSection['archived'] != true &&
                              (selectedYear['ends_on'] as String)
                                      .compareTo(today) >=
                                  0 &&
                              (dutyOptions['officers'] as List).isNotEmpty)
                            OutlinedButton(
                                onPressed: () => _assignDuty(data),
                                child: const Text('تكليف معلم أو مشرف')),
                          const Divider(),
                        ],
                        if (data['canSchedule'] == true)
                          Padding(
                              padding: const EdgeInsets.only(bottom: 12),
                              child: (data['assignments'] as List).isEmpty
                                  ? const Text(
                                      'أضف إسناد في الفصل قبل تجهيز الجدول.')
                                  : FilledButton.icon(
                                      onPressed: () => _add(data),
                                      icon: const Icon(Icons.add),
                                      label: const Text('إضافة حصة أسبوعية'))),
                        if (slots.isEmpty)
                          const Text('لسه ما في حصص مسجلة للفصل ده.'),
                        for (final raw in slots)
                          Builder(builder: (context) {
                            final slot = raw as Map;
                            final end = (slot['ends_before'] as String);
                            final canEnd = data['canSchedule'] == true &&
                                end.compareTo(today) > 0 &&
                                end.compareTo(slot['starts_on'] as String) > 0;
                            return Card(
                                child: Padding(
                                    padding: const EdgeInsets.all(12),
                                    child: Column(
                                        crossAxisAlignment:
                                            CrossAxisAlignment.start,
                                        children: [
                                          Text(
                                              '${lessonWeekdays[slot['weekday']]} · الحصة ${slot['period_number']} · ${slot['subject']}',
                                              style: Theme.of(context)
                                                  .textTheme
                                                  .titleMedium),
                                          Text(
                                              '${slot['teacher']} · \u2066${slot['starts_at'].toString().substring(0, 5)} - ${slot['ends_at'].toString().substring(0, 5)}\u2069'),
                                          if (slot['room'] != null)
                                            Text(slot['room'] as String),
                                          Text(
                                              'من \u2066${slot['starts_on']}\u2069 إلى قبل \u2066${slot['ends_before']}\u2069'),
                                          Wrap(spacing: 8, children: [
                                            if (canEnd)
                                              TextButton(
                                                  onPressed: () =>
                                                      _end(slot, today),
                                                  child: const Text(
                                                      'إيقاف الحصة')),
                                          ]),
                                        ])));
                          }),
                      ]));
            }),
      ));
}

String _iso(DateTime date) => date.toIso8601String().split('T').first;
String _message(Object error) =>
    error.toString().replaceFirst('Exception: ', '');
String _clock(TimeOfDay time) =>
    '${time.hour.toString().padLeft(2, '0')}:${time.minute.toString().padLeft(2, '0')}';

class _SlotDialog extends StatefulWidget {
  const _SlotDialog(
      {required this.assignments, required this.today, required this.save});
  final List<Map> assignments;
  final String today;
  final Future<void> Function(Map<String, dynamic>) save;

  @override
  State<_SlotDialog> createState() => _SlotDialogState();
}

class _SlotDialogState extends State<_SlotDialog> {
  final _room = TextEditingController();
  final _period = TextEditingController(text: '1');
  int _weekday = 7;
  Map? _assignment;
  TimeOfDay? _startClock;
  TimeOfDay? _endClock;
  String? _start;
  String? _end;
  String? _error;
  bool _saving = false;

  @override
  void dispose() {
    _room.dispose();
    _period.dispose();
    super.dispose();
  }

  Future<void> _pickDate(bool start) async {
    final a = _assignment;
    if (a == null) return;
    final left = DateTime.parse(
        (a['starts_on'] as String).compareTo(widget.today) > 0
            ? a['starts_on'] as String
            : widget.today);
    final right = DateTime.parse(a['ends_before'] as String);
    final first =
        start ? left : DateTime.parse(_start!).add(const Duration(days: 1));
    final last =
        start ? DateTime.parse(_end!).subtract(const Duration(days: 1)) : right;
    if (last.isBefore(first)) return;
    final picked = await showDatePicker(
        context: context,
        initialDate: DateTime.parse(start ? _start! : _end!),
        firstDate: first,
        lastDate: last);
    if (picked != null && mounted)
      setState(() {
        if (start) {
          _start = _iso(picked);
        } else {
          _end = _iso(picked);
        }
      });
  }

  Future<void> _pickTime(bool start) async {
    final time = await showTimePicker(
        context: context,
        initialTime: (start ? _startClock : _endClock) ??
            TimeOfDay(hour: start ? 8 : 9, minute: 0));
    if (time != null && mounted)
      setState(() {
        if (start) {
          _startClock = time;
        } else {
          _endClock = time;
        }
      });
  }

  Future<void> _submit() async {
    if (_saving) return;
    final period = int.tryParse(_period.text);
    if (_assignment == null ||
        _startClock == null ||
        _endClock == null ||
        period == null ||
        period < 1 ||
        period > 24 ||
        _clock(_endClock!).compareTo(_clock(_startClock!)) <= 0) {
      setState(
          () => _error = 'اختار الإسناد ورقم الحصة ووقت البداية والنهاية.');
      return;
    }
    setState(() {
      _saving = true;
      _error = null;
    });
    try {
      await widget.save({
        'assignment': _assignment!['id'],
        'weekday': _weekday,
        'period_number': period,
        'starts_at': _clock(_startClock!),
        'ends_at': _clock(_endClock!),
        'room': _room.text.trim(),
        'starts_on': _start,
        'ends_before': _end
      });
      if (mounted) Navigator.pop(context, true);
    } catch (error) {
      if (mounted)
        setState(() {
          _saving = false;
          _error = _message(error);
        });
    }
  }

  @override
  Widget build(BuildContext context) => Directionality(
      textDirection: TextDirection.rtl,
      child: PopScope(
          canPop: !_saving,
          child: AlertDialog(
            title: const Text('إضافة حصة أسبوعية'),
            content: SingleChildScrollView(
                child: Column(
                    mainAxisSize: MainAxisSize.min,
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                  DropdownButtonFormField<int>(
                      isExpanded: true,
                      decoration:
                          const InputDecoration(labelText: 'المادة والمعلم'),
                      items: [
                        for (final a in widget.assignments)
                          DropdownMenuItem(
                              value: a['id'] as int,
                              child: Text('${a['subject']} · ${a['teacher']}',
                                  overflow: TextOverflow.ellipsis)),
                      ],
                      onChanged: (id) => setState(() {
                            final a = widget.assignments
                                .firstWhere((a) => a['id'] == id);
                            _assignment = a;
                            _start = (a['starts_on'] as String)
                                        .compareTo(widget.today) >
                                    0
                                ? a['starts_on'] as String
                                : widget.today;
                            _end = a['ends_before'] as String;
                          })),
                  DropdownButtonFormField<int>(
                      initialValue: _weekday,
                      decoration: const InputDecoration(labelText: 'اليوم'),
                      items: [
                        for (final id in [7, 1, 2, 3, 4, 5, 6])
                          DropdownMenuItem(
                              value: id, child: Text(lessonWeekdays[id]!)),
                      ],
                      onChanged: (id) {
                        if (id != null) _weekday = id;
                      }),
                  TextField(
                      controller: _period,
                      decoration: const InputDecoration(labelText: 'رقم الحصة'),
                      keyboardType: TextInputType.number),
                  TextField(
                      controller: _room,
                      maxLength: 60,
                      decoration:
                          const InputDecoration(labelText: 'القاعة (اختياري)')),
                  OutlinedButton(
                      onPressed: () => _pickTime(true),
                      child: Text(_startClock == null
                          ? 'تبدأ الساعة'
                          : 'تبدأ الساعة · ${_clock(_startClock!)}')),
                  OutlinedButton(
                      onPressed: () => _pickTime(false),
                      child: Text(_endClock == null
                          ? 'تنتهي الساعة'
                          : 'تنتهي الساعة · ${_clock(_endClock!)}')),
                  OutlinedButton(
                      onPressed:
                          _assignment == null ? null : () => _pickDate(true),
                      child: Text(
                          'بداية السريان${_start == null ? '' : ' · \u2066$_start\u2069'}')),
                  OutlinedButton(
                      onPressed:
                          _assignment == null ? null : () => _pickDate(false),
                      child: Text(
                          'أول يوم بدون الحصة${_end == null ? '' : ' · \u2066$_end\u2069'}')),
                  if (_error != null)
                    Text(_error!,
                        style: TextStyle(
                            color: Theme.of(context).colorScheme.error)),
                ])),
            actions: [
              TextButton(
                  onPressed:
                      _saving ? null : () => Navigator.pop(context, false),
                  child: const Text('إلغاء')),
              FilledButton(
                  onPressed: _saving ? null : _submit,
                  child: Text(_saving ? 'جاري الحفظ…' : 'حفظ الحصة'))
            ],
          )));
}

class _DutyDialog extends StatefulWidget {
  const _DutyDialog(
      {required this.choices,
      required this.from,
      required this.until,
      required this.save});
  final List<Map> choices;
  final DateTime from, until;
  final Future<void> Function(Map<String, dynamic>) save;
  @override
  State<_DutyDialog> createState() => _DutyDialogState();
}

class _DutyDialogState extends State<_DutyDialog> {
  late DateTime _from = widget.from;
  late DateTime _until = widget.until;
  int? _officer;
  String? _error;
  bool _saving = false;
  Future<void> _pick(bool start) async {
    final date = await showDatePicker(
        context: context,
        initialDate: start ? _from : _until,
        firstDate: start ? widget.from : _from.add(const Duration(days: 1)),
        lastDate:
            start ? _until.subtract(const Duration(days: 1)) : widget.until);
    if (date != null && mounted)
      setState(() {
        if (start) {
          _from = date;
        } else {
          _until = date;
        }
      });
  }

  Future<void> _submit() async {
    if (_saving || _officer == null) return;
    setState(() {
      _saving = true;
      _error = null;
    });
    try {
      await widget.save({
        'officer': _officer,
        'starts_on': _iso(_from),
        'ends_before': _iso(_until)
      });
      if (mounted) Navigator.pop(context, true);
    } catch (error) {
      if (mounted)
        setState(() {
          _saving = false;
          _error = _message(error);
        });
    }
  }

  @override
  Widget build(BuildContext context) => Directionality(
      textDirection: TextDirection.rtl,
      child: PopScope(
          canPop: !_saving,
          child: AlertDialog(
            title: const Text('تكليف معلم أو مشرف'),
            content: SingleChildScrollView(
                child: Column(mainAxisSize: MainAxisSize.min, children: [
              DropdownButtonFormField<int>(
                  isExpanded: true,
                  decoration:
                      const InputDecoration(labelText: 'المكلّف بالتحضير'),
                  items: [
                    for (final user in widget.choices)
                      DropdownMenuItem(
                          value: user['id'] as int,
                          child: Text('${user['name']}',
                              overflow: TextOverflow.ellipsis)),
                  ],
                  onChanged: (id) => setState(() => _officer = id)),
              OutlinedButton(
                  onPressed: () => _pick(true),
                  child: Text('بداية التكليف · \u2066${_iso(_from)}\u2069')),
              OutlinedButton(
                  onPressed: () => _pick(false),
                  child: Text(
                      'أول يوم بدون التكليف · \u2066${_iso(_until)}\u2069')),
              if (_error != null)
                Text(_error!,
                    style:
                        TextStyle(color: Theme.of(context).colorScheme.error)),
            ])),
            actions: [
              TextButton(
                  onPressed:
                      _saving ? null : () => Navigator.pop(context, false),
                  child: const Text('إلغاء')),
              FilledButton(
                  onPressed: _saving || _officer == null ? null : _submit,
                  child: const Text('حفظ التكليف'))
            ],
          )));
}
