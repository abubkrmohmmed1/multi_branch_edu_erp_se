import 'dart:convert';
import 'dart:typed_data';
import 'package:file_picker/file_picker.dart';
import 'package:flutter/material.dart';
import '../services/api_client.dart';
import '../utils/file_saver.dart';

String _ltr(Object? value) => '\u2066${value ?? ''}\u2069';
String _kind(dynamic kind) => kind == 'homework' ? 'واجب' : 'درس';
String _scope(Map pair) => [
      pair['grade'],
      pair['section'],
      pair['subject'],
      pair['branch'],
      _ltr(pair['school_year']),
    ].join(' · ');
List<Map<String, dynamic>> _rows(dynamic items) =>
    List<Map<String, dynamic>>.from(items as List? ?? []);
String _error(Object e) => e.toString().replaceFirst('Exception: ', '');

class _Pager extends StatelessWidget {
  const _Pager(this.page, this.data, this.open);
  final int page;
  final Map data;
  final ValueChanged<int> open;
  @override
  Widget build(BuildContext context) => Wrap(
        spacing: 12,
        children: [
          if (page > 1)
            OutlinedButton(
              onPressed: () => open(page - 1),
              child: const Text('السابق'),
            ),
          if (data['next_page_url'] != null)
            OutlinedButton(
              onPressed: () => open(page + 1),
              child: const Text('التالي'),
            ),
        ],
      );
}

Widget _load(
  Future<Map<String, dynamic>> data,
  Widget Function(Map<String, dynamic>) content,
  VoidCallback retry,
) =>
    FutureBuilder<Map<String, dynamic>>(
      future: data,
      builder: (context, snapshot) {
        if (snapshot.connectionState != ConnectionState.done)
          return const Center(child: CircularProgressIndicator());
        if (snapshot.hasError)
          return Center(
            child: TextButton(
              onPressed: retry,
              child: Text(
                'تعذر التحميل. حاول مرة أخرى.\n${_error(snapshot.error!)}',
                textAlign: TextAlign.center,
              ),
            ),
          );
        return content(snapshot.data!);
      },
    );

Future<void> _download(
  BuildContext c,
  String name,
  Future<List<int>> Function() get,
) async {
  try {
    final message = await saveBytesFile(name, await get());
    if (c.mounted)
      ScaffoldMessenger.of(c).showSnackBar(SnackBar(content: Text(message)));
  } catch (e) {
    if (c.mounted)
      ScaffoldMessenger.of(c).showSnackBar(SnackBar(content: Text(_error(e))));
  }
}

class ClassroomTeacherScreen extends StatefulWidget {
  const ClassroomTeacherScreen({
    super.key,
    required this.section,
    required this.subject,
  });
  final int section, subject;
  @override
  State<ClassroomTeacherScreen> createState() => _ClassroomTeacherState();
}

class _ClassroomTeacherState extends State<ClassroomTeacherScreen> {
  int _page = 1;
  late Future<Map<String, dynamic>> _data = _fetch();
  Future<Map<String, dynamic>> _fetch() => ApiClient.instance.classroomTeacher(
        widget.section,
        widget.subject,
        page: _page,
      );
  void _go(int page) => setState(() {
        _page = page;
        _data = _fetch();
      });
  Future<void> _open(
    Map pair, {
    int? post,
    List<Map<String, dynamic>> sources = const [],
  }) async {
    await Navigator.of(context).push(
      MaterialPageRoute(
        builder: (_) => _TeacherPost(
          section: widget.section,
          subject: widget.subject,
          pair: pair,
          post: post,
          sources: sources,
        ),
      ),
    );
    if (mounted) _go(_page);
  }

  @override
  Widget build(BuildContext context) => Scaffold(
        appBar: AppBar(title: const Text('الدروس والواجبات')),
        body: _load(_data, (data) {
          final pair = data['pair'] as Map;
          final posts = data['posts'] as Map;
          final rows = _rows(posts['data']);
          return ListView(
            padding: const EdgeInsets.all(16),
            children: [
              Text(_scope(pair),
                  style: Theme.of(context).textTheme.titleMedium),
              const Padding(
                padding: EdgeInsets.symmetric(vertical: 12),
                child: Text(
                  'المسودات ما بتظهر للطلاب. المعلم المكلّف بينشر مباشرة للفصل.',
                ),
              ),
              FilledButton.icon(
                onPressed: () => _open(pair, sources: _rows(data['sources'])),
                icon: const Icon(Icons.add),
                label: const Text('مسودة جديدة'),
              ),
              if (rows.isEmpty)
                const Padding(
                  padding: EdgeInsets.symmetric(vertical: 12),
                  child: Text('لسه ما في محتوى للفصل ده.'),
                ),
              for (final post in rows)
                Card(
                  child: ListTile(
                    title: Text(post['title'].toString()),
                    subtitle: Text(
                      '${_kind(post['kind'])} · ${post['state'] == 'published' ? 'منشور' : 'مسودة'}${post['due_on'] != null ? ' · التسليم: ${_ltr(post['due_on'])}' : ''}',
                    ),
                    trailing: const Icon(Icons.chevron_right),
                    onTap: () => _open(pair, post: post['id'] as int),
                  ),
                ),
              _Pager(_page, posts, _go),
            ],
          );
        }, () => _go(_page)),
      );
}

class _TeacherPost extends StatefulWidget {
  const _TeacherPost({
    required this.section,
    required this.subject,
    required this.pair,
    this.post,
    required this.sources,
  });
  final int section, subject;
  final Map pair;
  final int? post;
  final List<Map<String, dynamic>> sources;
  @override
  State<_TeacherPost> createState() => _TeacherPostState();
}

class _TeacherPostState extends State<_TeacherPost> {
  late int? _id = widget.post;
  final _title = TextEditingController();
  final _body = TextEditingController();
  final _due = TextEditingController();
  Map? _post;
  String _type = 'lesson';
  String? _errorText, _name;
  Uint8List? _file;
  int? _source;
  bool _loading = false, _busy = false, _remove = false, _dirty = false;

  @override
  void initState() {
    super.initState();
    if (_id != null) _reload();
  }

  @override
  void dispose() {
    _title.dispose();
    _body.dispose();
    _due.dispose();
    super.dispose();
  }

  Future<void> _reload() async {
    setState(() {
      _loading = true;
      _errorText = null;
    });
    try {
      final response = await ApiClient.instance.classroomTeacher(
        widget.section,
        widget.subject,
        post: _id,
      );
      if (!mounted) return;
      final post = response['post'] as Map;
      setState(() {
        _post = post;
        _type = post['kind'] as String;
        _title.text = '${post['title']}';
        _body.text = '${post['body']}';
        _due.text = post['due_on']?.toString() ?? '';
        _name = null;
        _file = null;
        _source = null;
        _remove = false;
        _dirty = false;
      });
    } catch (e) {
      if (mounted) setState(() => _errorText = _error(e));
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _pick() async {
    try {
      final result = await FilePicker.pickFile(
        type: FileType.custom,
        allowedExtensions: ['pdf', 'png', 'jpg', 'jpeg', 'webp'],
      );
      if (!mounted || result == null) return;
      final bytes = await result.readAsBytes();
      if (!mounted) return;
      if (bytes.isEmpty || bytes.length > 8 * 1024 * 1024) {
        setState(() => _errorText = 'اختار ملف غير فارغ حتى 8 ميغابايت.');
        return;
      }
      setState(() {
        _file = bytes;
        _name = result.name;
        _dirty = true;
        _remove = false;
        _errorText = null;
      });
    } catch (_) {
      if (mounted) setState(() => _errorText = 'تعذر قراءة الملف.');
    }
  }

  Future<void> _save({bool publish = false}) async {
    if (publish) {
      final ok = await showDialog<bool>(
        context: context,
        builder: (c) => AlertDialog(
          title: const Text('تأكيد النشر للفصل'),
          content: Text(
            '${_post?['title']}\n${_scope(widget.pair)}\nالنسخة المحفوظة حتظهر للطلاب مباشرة. المشرف بيشوف السجل فقط.',
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(c, false),
              child: const Text('إلغاء'),
            ),
            FilledButton(
              onPressed: () => Navigator.pop(c, true),
              child: const Text('انشر الآن'),
            ),
          ],
        ),
      );
      if (!mounted || ok != true) return;
    }
    setState(() {
      _busy = true;
      _errorText = null;
    });
    try {
      final data = await ApiClient.instance.writeClassroomTeacher(
        widget.section,
        widget.subject,
        publish
            ? {'revision': _post!['revision'], 'confirm': true}
            : {
                if (_id == null) 'kind': _type,
                if (_id != null) 'revision': _post!['revision'],
                if (_source == null) 'title': _title.text.trim(),
                if (_source == null) 'body': _body.text.trim(),
                if (_type == 'homework' && _due.text.isNotEmpty)
                  'due_on': _due.text.trim(),
                if (_source != null) 'source_item_id': _source,
                if (_remove) 'remove_file': true,
                if (_file != null) 'file_base64': base64Encode(_file!),
                if (_name != null) 'file_name': _name,
              },
        post: _id,
        publish: publish,
      );
      if (!mounted) return;
      _id ??= data['post'] as int;
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(SnackBar(content: Text(data['message'].toString())));
      await _reload();
    } catch (e) {
      if (mounted) setState(() => _errorText = _error(e));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext c) {
    final published = _post?['state'] == 'published';
    return Scaffold(
      appBar: AppBar(
        title: Text(published ? 'المحتوى المنشور' : 'مسودة الفصل'),
      ),
      body: _loading
          ? const Center(child: CircularProgressIndicator())
          : ListView(
              padding: const EdgeInsets.all(16),
              children: [
                Text(
                  _scope(widget.pair),
                  style: Theme.of(c).textTheme.titleMedium,
                ),
                const SizedBox(height: 12),
                if (_errorText != null)
                  Text(
                    _errorText!,
                    style: TextStyle(color: Theme.of(c).colorScheme.error),
                  ),
                if (_id != null && _post == null)
                  TextButton(
                    onPressed: _reload,
                    child: const Text('إعادة التحميل'),
                  )
                else if (published) ...[
                  Text(
                    '${_post!['title']}',
                    style: Theme.of(c).textTheme.headlineSmall,
                  ),
                  Text(
                    '${_kind(_type)} · منشور للفصل${_due.text.isEmpty ? '' : ' · التسليم: ${_ltr(_due.text)}'}',
                  ),
                  const SizedBox(height: 12),
                  SelectableText(_body.text),
                  if (_type == 'homework')
                    FilledButton(
                      onPressed: () => Navigator.of(c).push(
                        MaterialPageRoute(
                          builder: (_) => _TeacherSubmissions(
                            section: widget.section,
                            subject: widget.subject,
                            post: _id!,
                          ),
                        ),
                      ),
                      child: const Text('عرض التسليمات'),
                    ),
                ] else ...[
                  if (_id == null)
                    DropdownButtonFormField<String>(
                      initialValue: _type,
                      decoration: const InputDecoration(labelText: 'النوع'),
                      items: const [
                        DropdownMenuItem(value: 'lesson', child: Text('درس')),
                        DropdownMenuItem(
                          value: 'homework',
                          child: Text('واجب'),
                        ),
                      ],
                      onChanged: _busy
                          ? null
                          : (type) => setState(() {
                                _type = type!;
                                _source = null;
                              }),
                    ),
                  if (_id == null &&
                      _type == 'homework' &&
                      widget.sources.isNotEmpty)
                    DropdownButtonFormField<int>(
                      initialValue: _source ?? 0,
                      isExpanded: true,
                      decoration: const InputDecoration(
                        labelText: 'نسخ واجب سابق (اختياري، بدون الدرجات)',
                      ),
                      items: [
                        const DropdownMenuItem(
                          value: 0,
                          child: Text('واجب جديد'),
                        ),
                        for (final source in widget.sources)
                          DropdownMenuItem(
                            value: source['id'] as int,
                            child: Text(
                              '${source['title']} · ${source['scheduled_on']}',
                              overflow: TextOverflow.ellipsis,
                            ),
                          ),
                      ],
                      onChanged: _busy
                          ? null
                          : (id) =>
                              setState(() => _source = id == 0 ? null : id),
                    ),
                  if (_source == null) ...[
                    TextField(
                      controller: _title,
                      enabled: !_busy,
                      maxLength: 160,
                      onChanged: (_) => setState(() => _dirty = true),
                      decoration: const InputDecoration(labelText: 'العنوان'),
                    ),
                    TextField(
                      controller: _body,
                      enabled: !_busy,
                      maxLength: 8000,
                      minLines: 4,
                      maxLines: 8,
                      onChanged: (_) => setState(() => _dirty = true),
                      decoration: const InputDecoration(labelText: 'المحتوى'),
                    ),
                  ],
                  if (_type == 'homework' && _source == null)
                    TextField(
                      controller: _due,
                      enabled: !_busy,
                      onChanged: (_) => setState(() => _dirty = true),
                      decoration: const InputDecoration(
                        labelText: 'موعد التسليم (YYYY-MM-DD)',
                      ),
                    ),
                  if (_source == null)
                    OutlinedButton.icon(
                      onPressed: _busy ? null : _pick,
                      icon: const Icon(Icons.attach_file),
                      label: Text(_name ?? 'مرفق PDF أو صورة (حتى 8 ميغابايت)'),
                    ),
                  if (_name != null)
                    TextButton(
                      onPressed: _busy
                          ? null
                          : () => setState(() {
                                _name = null;
                                _file = null;
                              }),
                      child: const Text('إلغاء اختيار الملف'),
                    ),
                  if (_post?['file_name'] != null && _file == null)
                    CheckboxListTile(
                      value: _remove,
                      onChanged: _busy
                          ? null
                          : (value) => setState(() {
                                _remove = value == true;
                                _dirty = true;
                              }),
                      title: const Text('إزالة المرفق المحفوظ'),
                    ),
                  OutlinedButton(
                    onPressed: _busy ? null : () => _save(),
                    child: Text(_id == null ? 'حفظ مسودة' : 'حفظ التعديلات'),
                  ),
                  if (_id != null) ...[
                    const SizedBox(height: 12),
                    const Text(
                      'احفظ أي تعديلات قبل النشر. المشرف بيشوف سجل النشر فقط. النسخة المنشورة ما بتتعدل من هنا.',
                    ),
                    FilledButton(
                      onPressed:
                          _busy || _dirty ? null : () => _save(publish: true),
                      child: const Text('انشر للفصل'),
                    ),
                  ],
                ],
                if (_post?['file_name'] case final String name)
                  TextButton.icon(
                    onPressed: () => _download(
                      c,
                      name,
                      () => ApiClient.instance.classroomTeacherFile(
                        widget.section,
                        widget.subject,
                        _id!,
                      ),
                    ),
                    icon: const Icon(Icons.download_outlined),
                    label: Text(name),
                  ),
              ],
            ),
    );
  }
}

class _TeacherSubmissions extends StatefulWidget {
  const _TeacherSubmissions({
    required this.section,
    required this.subject,
    required this.post,
  });
  final int section, subject, post;
  @override
  State<_TeacherSubmissions> createState() => _TeacherSubmissionsState();
}

class _TeacherSubmissionsState extends State<_TeacherSubmissions> {
  int _page = 1;
  late Future<Map<String, dynamic>> _data = _fetch();
  Future<Map<String, dynamic>> _fetch() => ApiClient.instance.classroomTeacher(
        widget.section,
        widget.subject,
        post: widget.post,
        reviews: true,
        page: _page,
      );
  void _go(int page) => setState(() {
        _page = page;
        _data = _fetch();
      });
  Future<void> _feedback(Map submission) async {
    final answer = await showDialog<String>(
      context: context,
      builder: (_) => _FeedbackDialog(submission),
    );
    if (!mounted || answer == null || answer.trim().isEmpty) return;
    try {
      final reply = await ApiClient.instance.writeClassroomTeacher(
        widget.section,
        widget.subject,
        {'feedback': answer.trim(), 'revision': submission['revision']},
        post: widget.post,
        submission: submission['id'] as int,
      );
      if (!mounted) return;
      ScaffoldMessenger.of(
        context,
      ).showSnackBar(SnackBar(content: Text(reply['message'].toString())));
      _go(_page);
    } catch (e) {
      if (mounted)
        ScaffoldMessenger.of(
          context,
        ).showSnackBar(SnackBar(content: Text(_error(e))));
    }
  }

  @override
  Widget build(BuildContext c) => Scaffold(
        appBar: AppBar(title: const Text('تسليمات الواجب')),
        body: _load(_data, (data) {
          final result = data['submissions'] as Map;
          final rows = _rows(result['data']);
          return ListView(
            padding: const EdgeInsets.all(16),
            children: [
              Text(
                '${data['post']['title']}',
                style: Theme.of(c).textTheme.titleLarge,
              ),
              const Text('ملاحظات للطالب فقط، من غير درجات رسمية.'),
              if (rows.isEmpty) const Text('ما في تسليمات للواجب ده لسه.'),
              for (final submission in rows)
                Card(
                  child: Padding(
                    padding: const EdgeInsets.all(12),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          '${submission['full_name']} · ${submission['academic_code'] ?? ''}',
                          style: Theme.of(c).textTheme.titleMedium,
                        ),
                        if (submission['response'] != null)
                          SelectableText('${submission['response']}'),
                        if (submission['file_name'] case final String name)
                          TextButton.icon(
                            onPressed: () => _download(
                              c,
                              name,
                              () => ApiClient.instance.classroomTeacherFile(
                                widget.section,
                                widget.subject,
                                widget.post,
                                submission: submission['id'] as int,
                              ),
                            ),
                            icon: const Icon(Icons.download_outlined),
                            label: Text(name),
                          ),
                        if (submission['feedback'] != null)
                          Text('الملاحظة: ${submission['feedback']}'),
                        OutlinedButton(
                          onPressed: () => _feedback(submission),
                          child: const Text('كتابة ملاحظة للطالب'),
                        ),
                      ],
                    ),
                  ),
                ),
              _Pager(_page, result, _go),
            ],
          );
        }, () => _go(_page)),
      );
}

class _FeedbackDialog extends StatefulWidget {
  const _FeedbackDialog(this.submission);
  final Map submission;
  @override
  State<_FeedbackDialog> createState() => _FeedbackDialogState();
}

class _FeedbackDialogState extends State<_FeedbackDialog> {
  late final _text = TextEditingController(
    text: widget.submission['feedback']?.toString() ?? '',
  );
  @override
  void dispose() {
    _text.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext c) => AlertDialog(
        title: const Text('ملاحظة للطالب'),
        content: TextField(
          controller: _text,
          maxLength: 2000,
          minLines: 3,
          maxLines: 6,
        ),
        actions: [
          TextButton(
              onPressed: () => Navigator.pop(c), child: const Text('إلغاء')),
          FilledButton(
            onPressed: () => Navigator.pop(c, _text.text),
            child: const Text('حفظ'),
          ),
        ],
      );
}

class ClassroomLogScreen extends StatefulWidget {
  const ClassroomLogScreen({super.key, this.branch});
  final int? branch;
  @override
  State<ClassroomLogScreen> createState() => _ClassroomLogState();
}

class _ClassroomLogState extends State<ClassroomLogScreen> {
  int _page = 1;
  late int? _branch = widget.branch;
  late Future<Map<String, dynamic>> _data = _fetch();
  Future<Map<String, dynamic>> _fetch() =>
      ApiClient.instance.classroomLog(branch: _branch, page: _page);
  void _go(int page) => setState(() {
        _page = page;
        _data = _fetch();
      });
  @override
  Widget build(BuildContext c) => Scaffold(
        appBar: AppBar(title: const Text('سجل نشر الدروس والواجبات')),
        body: _load(_data, (data) {
          final posts = data['posts'] as Map;
          final branches = _rows(data['branches']);
          final rows = _rows(posts['data']);
          return ListView(
            padding: const EdgeInsets.all(16),
            children: [
              const Text(
                'عرض فقط. المعلم المكلّف بينشر مباشرة للفصل من غير اعتماد المشرف.',
              ),
              if (branches.length > 1)
                DropdownButtonFormField<int>(
                  initialValue: _branch ?? 0,
                  decoration: const InputDecoration(labelText: 'الفرع'),
                  items: [
                    const DropdownMenuItem(value: 0, child: Text('كل الفروع')),
                    for (final branch in branches)
                      DropdownMenuItem(
                        value: branch['id'] as int,
                        child: Text('${branch['name']}'),
                      ),
                  ],
                  onChanged: (id) {
                    _branch = id == 0 ? null : id;
                    _go(1);
                  },
                ),
              if (rows.isEmpty)
                const Padding(
                  padding: EdgeInsets.symmetric(vertical: 12),
                  child: Text('ما في محتوى منشور للنطاق ده.'),
                ),
              for (final post in rows)
                Card(
                  child: ListTile(
                    title: Text('${post['title']}'),
                    subtitle: Text(
                      '${_kind(post['kind'])} · ${post['subject']} · ${post['grade']} · ${post['section']}\n${post['branch']} · ${post['teacher'] ?? 'معلم سابق'}\n${_ltr(post['published_local'] ?? post['published_at'])}',
                    ),
                  ),
                ),
              _Pager(_page, posts, _go),
            ],
          );
        }, () => _go(_page)),
      );
}
