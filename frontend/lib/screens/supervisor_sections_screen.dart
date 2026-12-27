import 'package:flutter/material.dart';

import '../services/api_client.dart';

List<Map<String, dynamic>> _rows(dynamic value) =>
    List<Map<String, dynamic>>.from(value as List? ?? const []);

/// Director and vice principal choose which sections each supervisor follows.
class SupervisorSectionsScreen extends StatefulWidget {
  const SupervisorSectionsScreen(
      {super.key, this.initialBranch, this.load, this.write});
  final int? initialBranch;
  final Future<Map<String, dynamic>> Function()? load;
  final Future<void> Function(String path, Map<String, dynamic> payload)? write;

  @override
  State<SupervisorSectionsScreen> createState() =>
      _SupervisorSectionsScreenState();
}

class _SupervisorSectionsScreenState extends State<SupervisorSectionsScreen> {
  late final int? _branch = widget.initialBranch;
  int? _year;
  bool _busy = false;
  late Future<Map<String, dynamic>> _future = _load();

  Future<Map<String, dynamic>> _load() =>
      widget.load?.call() ??
      ApiClient.instance.fetchSupervisorSections(branch: _branch, year: _year);

  void _refresh() => setState(() {
        _future = _load();
      });

  Future<void> _write(String path, Map<String, dynamic> payload) async {
    setState(() => _busy = true);
    try {
      await (widget.write ?? ApiClient.instance.writeSupervisorSections)(
          path, payload);
      if (mounted) _refresh();
    } catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(SnackBar(
            content: Text(e.toString().replaceFirst('Exception: ', ''))));
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _add(
      Map<String, dynamic> section, List<Map<String, dynamic>> people) async {
    final taken = _rows(section['supervisors']).map((u) => u['id']).toSet();
    final id = await showDialog<int>(
        context: context,
        builder: (context) => Directionality(
            textDirection: TextDirection.rtl,
            child: SimpleDialog(
                title: Text('مشرف ${section['grade']} · ${section['name']}'),
                children: [
                  for (final person in people)
                    if (!taken.contains(person['id']))
                      SimpleDialogOption(
                          onPressed: () =>
                              Navigator.pop(context, person['id'] as int),
                          child: Text('${person['name']}')),
                  if (people.every((p) => taken.contains(p['id'])))
                    const Padding(
                        padding: EdgeInsets.all(20),
                        child: Text('ما في مشرف تاني في الفرع.')),
                ])));
    if (id != null && mounted) {
      await _write('/sections/${section['id']}', {'supervisor': id});
    }
  }

  Future<void> _toggle(int branch, bool enabled) async {
    final yes = await showDialog<bool>(
        context: context,
        builder: (context) => Directionality(
            textDirection: TextDirection.rtl,
            child: AlertDialog(
                title: Text(enabled ? 'تفعيل الحدود' : 'إيقاف التطبيق'),
                content: Text(enabled
                    ? 'كل مشرف حيعتمد كشوف فصوله بس، ومكتب الامتحانات ينشئ الدورة وينشر.'
                    : 'صلاحيات النتائج حترجع زي ما كانت. توزيع الفصول بيفضل محفوظ.'),
                actions: [
                  TextButton(
                      onPressed: () => Navigator.pop(context, false),
                      child: const Text('إلغاء')),
                  FilledButton(
                      onPressed: () => Navigator.pop(context, true),
                      child: const Text('تأكيد')),
                ])));
    if (yes == true && mounted) {
      await _write('/workflow',
          {'branch': branch, 'enabled': enabled, 'confirm': true});
    }
  }

  @override
  Widget build(BuildContext context) => Directionality(
      textDirection: TextDirection.rtl,
      child: Scaffold(
          appBar: AppBar(title: const Text('فصول المشرفين'), actions: [
            IconButton(
                tooltip: 'تحديث',
                onPressed: _busy ? null : _refresh,
                icon: const Icon(Icons.refresh))
          ]),
          body: FutureBuilder<Map<String, dynamic>>(
              future: _future,
              builder: (context, snapshot) {
                if (snapshot.connectionState != ConnectionState.done) {
                  return const Center(child: CircularProgressIndicator());
                }
                if (!snapshot.hasData) {
                  return Center(
                      child: TextButton(
                          onPressed: _refresh,
                          child: const Text('تعذر جلب الفصول. حاول تاني.')));
                }
                return _body(snapshot.requireData);
              })));

  Widget _body(Map<String, dynamic> data) {
    final people = _rows(data['supervisors']);
    final sections = _rows(data['sections']);
    final years = _rows(data['years']);
    final enforced = data['enforced'] == true;
    final problems = List<String>.from(data['problems'] as List? ?? const []);
    return ListView(padding: const EdgeInsets.all(16), children: [
      const Text(
          'حدد لكل مشرف الفصل أو مجموعة الفصول البيراجع ويعتمد نتائجها. التوزيع لكل سنة دراسية.'),
      if (years.length > 1)
        DropdownButtonFormField<int>(
            initialValue: (data['year'] as Map?)?['id'] as int?,
            decoration: const InputDecoration(labelText: 'السنة الدراسية'),
            items: [
              for (final year in years)
                DropdownMenuItem(
                    value: year['id'] as int, child: Text('${year['name']}'))
            ],
            onChanged: (id) {
              _year = id;
              _refresh();
            }),
      const SizedBox(height: 8),
      if (people.isEmpty) const Text('ما في حساب مشرف أكاديمي في الفرع ده.'),
      if (sections.isEmpty) const Text('ما في فصول في السنة دي.'),
      for (final section in sections)
        Card(
            child: Padding(
                padding: const EdgeInsets.all(14),
                child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      Text('${section['grade']} · ${section['name']}',
                          style: Theme.of(context).textTheme.titleMedium),
                      if (_rows(section['supervisors']).isEmpty)
                        Text('ما عنده مشرف',
                            style: TextStyle(
                                color: Theme.of(context).colorScheme.error)),
                      Wrap(spacing: 8, children: [
                        for (final person in _rows(section['supervisors']))
                          InputChip(
                              label: Text('${person['name']}'),
                              deleteButtonTooltipMessage:
                                  'إزالة ${person['name']}',
                              onDeleted: _busy
                                  ? null
                                  : () => _write(
                                      '/sections/${section['id']}/supervisors/${person['id']}/remove',
                                      const {})),
                        if (people.isNotEmpty)
                          ActionChip(
                              avatar: const Icon(Icons.add, size: 18),
                              label: const Text('إضافة مشرف'),
                              onPressed:
                                  _busy ? null : () => _add(section, people)),
                      ]),
                    ]))),
      Card(
          child: Padding(
              padding: const EdgeInsets.all(14),
              child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Text('تطبيق الحدود على النتائج',
                        style: Theme.of(context).textTheme.titleLarge),
                    Text(enforced
                        ? 'مفعّل: كل مشرف يعتمد كشوف فصوله، ومكتب الامتحانات ينشئ الدورة وينشر.'
                        : 'غير مفعّل: صلاحيات النتائج زي ما كانت.'),
                    const Text(
                        'التطبيق على دورة النتائج بس. باقي شاشات المشرف لسه على مستوى الفرع.'),
                    if (!enforced)
                      for (final problem in problems)
                        Text(problem,
                            style: TextStyle(
                                color: Theme.of(context).colorScheme.error)),
                    if (data['canToggle'] == true)
                      FilledButton(
                          onPressed: _busy || (!enforced && problems.isNotEmpty)
                              ? null
                              : () =>
                                  _toggle(data['branch'] as int, !enforced),
                          child: Text(enforced ? 'إيقاف التطبيق' : 'تفعيل'))
                    else
                      const Text('التفعيل من المدير العام.'),
                  ]))),
    ]);
  }
}
