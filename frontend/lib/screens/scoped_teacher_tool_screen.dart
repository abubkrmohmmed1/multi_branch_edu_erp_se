import 'dart:async';

import 'package:flutter/material.dart';

import '../services/api_client.dart';

const teacherToolLabels = {
  'bank': 'بنك الأسئلة',
  'homework': 'الواجبات',
  'exams': 'الامتحانات',
};

class ScopedTeacherToolScreen extends StatefulWidget {
  const ScopedTeacherToolScreen({
    super.key,
    required this.section,
    required this.subject,
    required this.kind,
    this.exam,
    this.read,
    this.write,
  });

  final int section;
  final int subject;
  final String kind;
  final int? exam;
  final Future<Map<String, dynamic>> Function(String, int)? read;
  final Future<int> Function(String, Map<String, dynamic>)? write;

  @override
  State<ScopedTeacherToolScreen> createState() =>
      _ScopedTeacherToolScreenState();
}

class _ScopedTeacherToolScreenState extends State<ScopedTeacherToolScreen>
    with WidgetsBindingObserver {
  int _page = 1;
  late final Timer _refreshTimer;
  late Future<Map<String, dynamic>> _future = _load(1);
  String get _path =>
      widget.exam == null ? widget.kind : 'exams/${widget.exam}';

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _refreshTimer = Timer.periodic(const Duration(minutes: 1), (_) {
      if (WidgetsBinding.instance.lifecycleState == AppLifecycleState.resumed &&
          (ModalRoute.of(context)?.isCurrent ?? false)) {
        unawaited(_go(_page));
      }
    });
  }

  @override
  void dispose() {
    _refreshTimer.cancel();
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) unawaited(_go(_page));
  }

  Future<Map<String, dynamic>> _load(int page) =>
      widget.read?.call(_path, page) ??
      ApiClient.instance.fetchTeacherTool(
        widget.section,
        widget.subject,
        _path,
        page: page,
      );

  Future<void> _go(int page) async {
    if (!mounted) return;
    final next = _load(page);
    setState(() {
      _page = page;
      _future = next;
    });
    try {
      await next;
    } catch (_) {
      /* FutureBuilder renders the failure without prior data. */
    }
  }

  Future<void> _openExam(int id) async {
    await Navigator.of(context).push(
      MaterialPageRoute(
        builder: (_) => ScopedTeacherToolScreen(
          section: widget.section,
          subject: widget.subject,
          kind: 'exams',
          exam: id,
          read: widget.read,
          write: widget.write,
        ),
      ),
    );
    if (mounted) unawaited(_go(_page));
  }

  Future<void> _openForm(
    Map<String, dynamic> pair, {
    List<Map<String, dynamic>>? bank,
  }) async {
    final id = await showDialog<int>(
      context: context,
      barrierDismissible: false,
      builder: (_) => _ToolForm(
        kind: widget.kind,
        exam: widget.exam != null,
        pair: pair,
        bank: bank,
        save: (payload) {
          final path = widget.exam == null ? _path : '$_path/questions';
          return widget.write?.call(path, payload) ??
              ApiClient.instance.saveTeacherTool(
                widget.section,
                widget.subject,
                path,
                payload,
              );
        },
      ),
    );
    if (id == null || !mounted) return;
    if (widget.kind == 'exams' && widget.exam == null) {
      await _openExam(id);
    } else {
      unawaited(_go(1));
    }
  }

  @override
  Widget build(BuildContext context) => Directionality(
        textDirection: TextDirection.rtl,
        child: Scaffold(
          appBar: AppBar(
            title: Text(
              widget.exam == null
                  ? teacherToolLabels[widget.kind]!
                  : 'مسودة الامتحان',
            ),
          ),
          body: FutureBuilder<Map<String, dynamic>>(
            future: _future,
            builder: (context, snapshot) {
              if (snapshot.connectionState != ConnectionState.done)
                return const Center(child: CircularProgressIndicator());
              if (snapshot.hasError)
                return Center(
                  child: TextButton(
                    onPressed: () => _go(_page),
                    child: const Text('الأداة غير متاحة. حاول من جديد.'),
                  ),
                );
              final data = snapshot.requireData;
              final pair = Map<String, dynamic>.from(data['pair'] as Map);
              final pages =
                  data[widget.exam == null ? 'items' : 'questions'] as Map;
              final entries = List<Map<String, dynamic>>.from(
                pages['data'] as List,
              );
              final bank = List<Map<String, dynamic>>.from(
                data['bank'] as List? ?? const [],
              );
              final record = data['record'] as Map?;
              final createLabel = (widget.kind == 'bank' || widget.exam != null)
                  ? 'إضافة سؤال'
                  : (widget.kind == 'homework'
                      ? 'مسودة واجب جديدة'
                      : 'مسودة امتحان جديدة');
              return RefreshIndicator(
                onRefresh: () => _go(_page),
                child: ListView(
                  physics: const AlwaysScrollableScrollPhysics(),
                  padding: const EdgeInsets.all(16),
                  children: [
                    if (record != null)
                      Text(
                        record['title'] as String,
                        style: Theme.of(context).textTheme.headlineSmall,
                      ),
                    Text(
                      '${pair['grade']} · ${pair['section']} · ${pair['subject']}',
                      style: Theme.of(context).textTheme.titleLarge,
                    ),
                    Text(pair['branch'] as String),
                    if (widget.kind != 'bank')
                      const Padding(
                        padding: EdgeInsets.only(top: 4),
                        child: Text('المسودات ما بتظهر للطلاب.'),
                      ),
                    const SizedBox(height: 16),
                    Wrap(
                      spacing: 8,
                      runSpacing: 8,
                      children: [
                        FilledButton.icon(
                          onPressed: () => _openForm(pair),
                          icon: const Icon(Icons.add),
                          label: Text(createLabel),
                        ),
                        if (bank.isNotEmpty)
                          OutlinedButton(
                            onPressed: () => _openForm(pair, bank: bank),
                            child: const Text('إضافة من البنك'),
                          ),
                      ],
                    ),
                    const SizedBox(height: 12),
                    if (entries.isEmpty)
                      const Padding(
                        padding: EdgeInsets.all(12),
                        child: Text('لسه ما في سجلات للفصل والمادة ديل.'),
                      ),
                    for (final item in entries)
                      Card(
                        child: _ToolItem(
                          item: item,
                          openExam:
                              widget.kind == 'exams' && widget.exam == null
                                  ? () => _openExam(item['id'] as int)
                                  : null,
                        ),
                      ),
                    Wrap(
                      alignment: WrapAlignment.center,
                      children: [
                        if (_page > 1)
                          TextButton(
                            onPressed: () => _go(_page - 1),
                            child: const Text('السابق'),
                          ),
                        if (pages['next_page_url'] != null)
                          TextButton(
                            onPressed: () => _go(_page + 1),
                            child: const Text('التالي'),
                          ),
                      ],
                    ),
                  ],
                ),
              );
            },
          ),
        ),
      );
}

class _ToolItem extends StatelessWidget {
  const _ToolItem({required this.item, required this.openExam});
  final Map<String, dynamic> item;
  final VoidCallback? openExam;

  @override
  Widget build(BuildContext context) {
    final body = item['body'] as String?;
    final title = item['title'] as String?;
    final answer = item['answer_key'] as String?;
    final date = item['scheduled_on'] as String?;
    final marks = item['marks'];
    if (openExam != null) {
      return ListTile(
        title: Text(title!),
        subtitle: const Text('فتح مسودة الامتحان'),
        onTap: openExam,
      );
    }
    return ListTile(
      title: Text(title ?? body ?? ''),
      subtitle: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          if (title != null && body != null) Text(body),
          if (date != null) Text('التاريخ: \u2066$date\u2069'),
          if (marks != null) Text('$marks درجة'),
          if (answer != null) Text('الإجابة: $answer'),
        ],
      ),
    );
  }
}

class _ToolForm extends StatefulWidget {
  const _ToolForm({
    required this.kind,
    required this.exam,
    required this.pair,
    required this.save,
    this.bank,
  });
  final String kind;
  final bool exam;
  final Map<String, dynamic> pair;
  final Future<int> Function(Map<String, dynamic>) save;
  final List<Map<String, dynamic>>? bank;

  @override
  State<_ToolForm> createState() => _ToolFormState();
}

class _ToolFormState extends State<_ToolForm> {
  final _title = TextEditingController();
  final _body = TextEditingController();
  final _answer = TextEditingController();
  final _duration = TextEditingController(text: '90');
  late final _score = TextEditingController(
    text: widget.exam ? '2' : (widget.kind == 'homework' ? '20' : '100'),
  );
  String _type = 'essay';
  String _difficulty = 'medium';
  DateTime? _date;
  int? _bankId;
  bool _saving = false;
  String? _error;
  bool get _question => widget.kind == 'bank' || widget.exam;

  @override
  void dispose() {
    for (final ctrl in [_title, _body, _answer, _duration, _score]) {
      ctrl.dispose();
    }
    super.dispose();
  }

  Future<void> _submit() async {
    final marks = double.tryParse(_score.text);
    if ((widget.bank != null && _bankId == null) ||
        (_question && widget.bank == null && _body.text.trim().length < 4) ||
        (!_question && _title.text.trim().isEmpty) ||
        (widget.kind == 'homework' && _date == null) ||
        ((widget.exam || !_question) &&
            (marks == null ||
                !marks.isFinite ||
                marks < (widget.exam ? .5 : 1) ||
                marks > 1000))) {
      setState(() => _error = 'راجع الحقول المطلوبة والدرجة قبل الحفظ.');
      return;
    }
    setState(() {
      _saving = true;
      _error = null;
    });
    try {
      final id = await widget.save({
        if (!_question) 'title': _title.text.trim(),
        if (widget.bank == null) 'body': _body.text.trim(),
        if (_question && widget.bank == null) 'question_type': _type,
        if (_question && widget.bank == null) 'answer_key': _answer.text.trim(),
        if (widget.bank != null) 'bank_id': _bankId,
        if (widget.kind == 'bank') 'difficulty': _difficulty,
        if (!_question && _date != null)
          'scheduled_on': _date!.toIso8601String().split('T').first,
        if (!_question) 'max_score': marks,
        if (widget.kind == 'exams' && !widget.exam)
          'duration_minutes': int.tryParse(_duration.text),
        if (widget.exam) 'marks': marks,
      });
      if (mounted) Navigator.pop(context, id);
    } catch (e) {
      if (mounted)
        setState(() {
          _saving = false;
          _error = e.toString().replaceFirst('Exception: ', '');
        });
    }
  }

  Widget _field(
    TextEditingController controller,
    String label, {
    int? maxLength,
    bool numeric = false,
    int lines = 1,
  }) =>
      TextField(
        controller: controller,
        maxLines: lines,
        maxLength: maxLength,
        keyboardType: numeric
            ? const TextInputType.numberWithOptions(decimal: true)
            : null,
        decoration: InputDecoration(labelText: label),
      );

  @override
  Widget build(BuildContext context) => Directionality(
        textDirection: TextDirection.rtl,
        child: PopScope(
          canPop: !_saving,
          child: AlertDialog(
            title: Text(
              widget.bank != null
                  ? 'إضافة من البنك'
                  : (_question ? 'إضافة سؤال' : 'مسودة جديدة'),
            ),
            content: SingleChildScrollView(
              child: Column(
                mainAxisSize: MainAxisSize.min,
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  if (!_question) _field(_title, 'العنوان', maxLength: 150),
                  if (widget.bank == null)
                    _field(
                      _body,
                      _question ? 'نص السؤال' : 'التعليمات أو الملاحظات',
                      maxLength: 4000,
                      lines: 3,
                    ),
                  if (widget.bank != null)
                    DropdownButtonFormField<int>(
                      decoration: const InputDecoration(labelText: 'السؤال'),
                      isExpanded: true,
                      items: [
                        for (final q in widget.bank!)
                          DropdownMenuItem(
                            value: q['id'] as int,
                            child: Text(
                              q['body'] as String,
                              overflow: TextOverflow.ellipsis,
                            ),
                          ),
                      ],
                      onChanged: (value) => _bankId = value,
                    ),
                  if (_question && widget.bank == null) ...[
                    DropdownButtonFormField<String>(
                      initialValue: _type,
                      isExpanded: true,
                      decoration:
                          const InputDecoration(labelText: 'نوع السؤال'),
                      items: [
                        const DropdownMenuItem(
                          value: 'essay',
                          child: Text('مقالي'),
                        ),
                        const DropdownMenuItem(
                          value: 'mcq',
                          child: Text('اختيار من متعدد'),
                        ),
                        const DropdownMenuItem(
                          value: 'true_false',
                          child: Text('صح أو خطأ'),
                        ),
                        if (widget.exam)
                          const DropdownMenuItem(
                            value: 'short_answer',
                            child: Text('إجابة قصيرة'),
                          ),
                      ],
                      onChanged: (value) =>
                          setState(() => _type = value ?? 'essay'),
                    ),
                    if (_type == 'mcq')
                      const Text('اكتب الاختيارات مع نص السؤال.'),
                    _field(
                      _answer,
                      'الإجابة النموذجية (اختياري)',
                      maxLength: 1000,
                      lines: 2,
                    ),
                  ],
                  if (widget.kind == 'bank')
                    DropdownButtonFormField<String>(
                      initialValue: _difficulty,
                      decoration: const InputDecoration(labelText: 'الصعوبة'),
                      items: const [
                        DropdownMenuItem(value: 'easy', child: Text('سهل')),
                        DropdownMenuItem(value: 'medium', child: Text('متوسط')),
                        DropdownMenuItem(value: 'hard', child: Text('صعب')),
                      ],
                      onChanged: (value) => _difficulty = value ?? 'medium',
                    ),
                  if (!_question)
                    OutlinedButton(
                      onPressed: () async {
                        final today = DateTime.parse(
                          widget.pair['school_today'] as String,
                        );
                        final last = DateTime.parse(
                          widget.pair['year_ends'] as String,
                        );
                        final chosen = await showDatePicker(
                          context: context,
                          initialDate: _date ?? today,
                          firstDate: today,
                          lastDate: last,
                        );
                        if (chosen != null && mounted)
                          setState(() => _date = chosen);
                      },
                      child: Text(
                        _date == null
                            ? (widget.kind == 'homework'
                                ? 'اختار موعد التسليم'
                                : 'موعد الامتحان (اختياري)')
                            : '\u2066${_date!.toIso8601String().split('T').first}\u2069',
                      ),
                    ),
                  if (widget.exam || !_question)
                    _field(
                      _score,
                      widget.exam ? 'درجة السؤال' : 'الدرجة الكلية',
                      numeric: true,
                    ),
                  if (widget.kind == 'exams' && !widget.exam)
                    _field(_duration, 'المدة بالدقائق', numeric: true),
                  if (_error != null)
                    Text(
                      _error!,
                      style:
                          TextStyle(color: Theme.of(context).colorScheme.error),
                    ),
                ],
              ),
            ),
            actions: [
              TextButton(
                onPressed: _saving ? null : () => Navigator.pop(context),
                child: const Text('إلغاء'),
              ),
              FilledButton(
                onPressed: _saving ? null : _submit,
                child: Text(_saving ? 'جاري الحفظ…' : 'حفظ'),
              ),
            ],
          ),
        ),
      );
}
