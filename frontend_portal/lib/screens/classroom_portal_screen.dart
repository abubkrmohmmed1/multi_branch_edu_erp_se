import 'dart:convert';
import 'dart:typed_data';
import 'package:file_picker/file_picker.dart';
import 'package:flutter/material.dart';
import '../services/portal_api_client.dart';
import '../utils/file_saver.dart';
import 'package:madar_ui/madar_ui.dart';

String _ltr(Object? value) => '\u2066${value ?? ''}\u2069';
String _state(BuildContext c, dynamic value) => switch (value) {
      'pending' => tr(c, 'بانتظار التسليم', 'To do'),
      'late_pending' => tr(c, 'متأخر ولم يُسلّم', 'Overdue'),
      'submitted' => tr(c, 'تم التسليم', 'Submitted'),
      'reviewed' => tr(c, 'راجعه المعلم', 'Reviewed'),
      'reference' => tr(c, 'للاطلاع فقط', 'For reference'),
      _ => '',
    };

class ClassroomPortalScreen extends StatefulWidget {
  const ClassroomPortalScreen({super.key, this.child, this.childName});
  final int? child;
  final String? childName;

  @override
  State<ClassroomPortalScreen> createState() => _ClassroomPortalState();
}

class _ClassroomPortalState extends State<ClassroomPortalScreen> {
  int _page = 1;
  late Future<Map<String, dynamic>> _data = _load();
  Future<Map<String, dynamic>> _load() =>
      PortalApiClient.instance.classroom(child: widget.child, page: _page);
  void _go(int page) => setState(() {
        _page = page;
        _data = _load();
      });

  @override
  Widget build(BuildContext c) => Scaffold(
        appBar: AppBar(
            title: Text(
                tr(c, 'دروس وواجبات الفصل', 'Class lessons and homework'))),
        body: FutureBuilder<Map<String, dynamic>>(
            future: _data,
            builder: (c, snapshot) {
              if (snapshot.connectionState != ConnectionState.done)
                return const Center(child: CircularProgressIndicator());
              if (snapshot.hasError)
                return Center(
                    child: TextButton(
                        onPressed: () => _go(_page),
                        child: Text(tr(c, 'تعذر التحميل. حاول مرة أخرى.',
                            'Could not load. Try again.'))));
              final data = snapshot.data!;
              final placement = data['placement'] as Map?;
              final listing = data['posts'] as Map?;
              final posts = (listing?['data'] as List?) ?? const [];
              return ListView(padding: const EdgeInsets.all(16), children: [
                if (widget.childName != null)
                  Text(widget.childName!,
                      style: Theme.of(c).textTheme.titleLarge),
                if (placement != null)
                  Text('${placement['grade']} · ${placement['section']}',
                      style: Theme.of(c).textTheme.titleMedium),
                if (widget.child != null)
                  Text(tr(c, 'عرض فقط: المحتوى وحالة تسليم ابنك',
                      'Read only: your child’s classwork and submission status')),
                if (placement == null)
                  Text(tr(c, 'لا يوجد فصل حالي لهذا الطالب.',
                      'No current class for this student.'))
                else if (posts.isEmpty)
                  Text(tr(c, 'لا يوجد محتوى منشور للفصل حتى الآن.',
                      'Nothing posted for this class yet.')),
                for (final post in posts)
                  Card(
                      child: ListTile(
                    leading: Icon(post['kind'] == 'homework'
                        ? Icons.assignment_outlined
                        : Icons.menu_book_outlined),
                    title: Text(post['title'].toString()),
                    subtitle: Text([
                      post['subject'],
                      if (post['due_on'] != null)
                        '${tr(c, 'التسليم', 'Due')}: ${_ltr(post['due_on'])}',
                      if (post['status'] != null) _state(c, post['status']),
                      if (post['submitted_late'] == true)
                        tr(c, 'تسليم متأخر', 'Submitted late')
                    ].join(' · ')),
                    trailing: const Icon(Icons.chevron_right),
                    onTap: () async {
                      await Navigator.of(c).push(MaterialPageRoute(
                          builder: (_) => _ClassroomPortalPost(
                              post: post['id'] as int, child: widget.child)));
                      if (mounted) _go(_page);
                    },
                  )),
                Wrap(spacing: 12, children: [
                  if (_page > 1)
                    OutlinedButton(
                        onPressed: () => _go(_page - 1),
                        child: Text(tr(c, 'السابق', 'Previous'))),
                  if (listing?['next_page_url'] != null)
                    OutlinedButton(
                        onPressed: () => _go(_page + 1),
                        child: Text(tr(c, 'التالي', 'Next'))),
                ]),
              ]);
            }),
      );
}

class _ClassroomPortalPost extends StatefulWidget {
  const _ClassroomPortalPost({required this.post, this.child});
  final int post;
  final int? child;

  @override
  State<_ClassroomPortalPost> createState() => _ClassroomPortalPostState();
}

class _ClassroomPortalPostState extends State<_ClassroomPortalPost> {
  final _response = TextEditingController();
  late Future<Map<String, dynamic>> _data = _load();
  Uint8List? _file;
  String? _name;
  bool _remove = false;
  bool _busy = false;
  String? _error;

  Future<Map<String, dynamic>> _load() async {
    final data = await PortalApiClient.instance
        .classroom(post: widget.post, child: widget.child);
    if (mounted)
      _response.text = data['submission']?['response']?.toString() ?? '';
    return data;
  }

  @override
  void dispose() {
    _response.dispose();
    super.dispose();
  }

  Future<void> _pick() async {
    try {
      final item = await FilePicker.pickFile(
          type: FileType.custom,
          allowedExtensions: ['pdf', 'png', 'jpg', 'jpeg', 'webp']);
      if (!mounted || item == null) return;
      final bytes = await item.readAsBytes();
      if (!mounted) return;
      if (bytes.isEmpty || bytes.length > 8 * 1024 * 1024) {
        setState(() => _error = tr(
            context,
            'اختر ملفاً غير فارغ حتى 8 ميغابايت.',
            'Choose a nonempty file up to 8 MB.'));
        return;
      }
      setState(() {
        _file = bytes;
        _name = item.name;
        _remove = false;
        _error = null;
      });
    } catch (_) {
      if (mounted)
        setState(() => _error =
            tr(context, 'تعذر قراءة الملف.', 'Could not read the file.'));
    }
  }

  Future<void> _submit(Map? submission) async {
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await PortalApiClient.instance.submitClassroomHomework(widget.post, {
        'revision': submission?['revision'] ?? 0,
        'response': _response.text.trim(),
        'remove_file': _remove,
        if (_file != null) 'file_base64': base64Encode(_file!),
        if (_name != null) 'file_name': _name,
      });
      if (!mounted) return;
      setState(() {
        _file = null;
        _name = null;
        _remove = false;
        _data = _load();
      });
      ScaffoldMessenger.of(context).showSnackBar(SnackBar(
          content:
              Text(tr(context, 'تم تسليم الواجب.', 'Homework submitted.'))));
    } catch (e) {
      if (mounted)
        setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _download(String name, bool submission) async {
    try {
      final data = await PortalApiClient.instance
          .downloadClassroomFile(widget.post, submission: submission);
      final message = await saveBytesFile(name, data);
      if (mounted)
        ScaffoldMessenger.of(context)
            .showSnackBar(SnackBar(content: Text(message)));
    } catch (_) {
      if (mounted)
        setState(() => _error = tr(context, 'تعذر تنزيل المرفق.',
            'Could not download the attachment.'));
    }
  }

  @override
  Widget build(BuildContext c) => Scaffold(
        appBar: AppBar(title: Text(tr(c, 'محتوى الفصل', 'Classwork'))),
        body: FutureBuilder<Map<String, dynamic>>(
            future: _data,
            builder: (c, snapshot) {
              if (snapshot.connectionState != ConnectionState.done)
                return const Center(child: CircularProgressIndicator());
              if (snapshot.hasError)
                return Center(
                    child: TextButton(
                        onPressed: () => setState(() => _data = _load()),
                        child: Text(tr(c, 'تعذر التحميل. حاول مرة أخرى.',
                            'Could not load. Try again.'))));
              final data = snapshot.data!;
              final post = data['post'] as Map;
              final submission = data['submission'] as Map?;
              return ListView(padding: const EdgeInsets.all(16), children: [
                Text(post['title'].toString(),
                    style: Theme.of(c).textTheme.headlineSmall),
                Text(
                    '${post['subject']} · ${post['kind'] == 'homework' ? tr(c, 'واجب', 'Homework') : tr(c, 'درس', 'Lesson')}'),
                if (post['due_on'] != null)
                  Text(
                      '${tr(c, 'موعد التسليم', 'Due date')}: ${_ltr(post['due_on'])} · ${_state(c, post['status'])}'),
                if (post['submitted_late'] == true)
                  Text(tr(c, 'تسليم متأخر', 'Submitted late')),
                const SizedBox(height: 16),
                SelectableText(post['body'].toString()),
                if (post['attachment_name'] case final String name)
                  OutlinedButton.icon(
                      onPressed: () => _download(name, false),
                      icon: const Icon(Icons.download_outlined),
                      label: Text(name)),
                if (submission?['feedback'] case final String feedback)
                  Card(
                      child: ListTile(
                          title: Text(
                              tr(c, 'ملاحظة من المعلم', 'Teacher feedback')),
                          subtitle: Text(feedback))),
                if (data['can_submit'] != true &&
                    submission?['response'] is String)
                  ListTile(
                      title: Text(tr(c, 'تسليمك', 'Your answer')),
                      subtitle: Text(submission!['response'] as String)),
                if (submission?['file_name'] case final String name)
                  OutlinedButton.icon(
                      onPressed: () => _download(name, true),
                      icon: const Icon(Icons.download_outlined),
                      label: Text(
                          '${tr(c, 'ملف تسليمك', 'Your submission')}: $name')),
                if (data['can_submit'] == true) ...[
                  const SizedBox(height: 20),
                  TextField(
                      controller: _response,
                      maxLength: 4000,
                      minLines: 3,
                      maxLines: 7,
                      enabled: !_busy,
                      decoration: InputDecoration(
                          labelText: tr(c, 'إجابتك', 'Your answer'))),
                  OutlinedButton.icon(
                      onPressed: _busy ? null : _pick,
                      icon: const Icon(Icons.attach_file),
                      label: Text(_name ??
                          tr(c, 'إرفاق PDF أو صورة (حتى 8 ميغابايت)',
                              'Attach PDF or image (up to 8 MB)'))),
                  if (_name != null)
                    TextButton(
                        onPressed: _busy
                            ? null
                            : () => setState(() {
                                  _file = null;
                                  _name = null;
                                }),
                        child: Text(tr(
                            c, 'إلغاء اختيار الملف', 'Clear selected file'))),
                  if (submission?['file_name'] != null && _name == null)
                    CheckboxListTile(
                        value: _remove,
                        onChanged: _busy
                            ? null
                            : (v) => setState(() => _remove = v == true),
                        title: Text(tr(c, 'إزالة ملف التسليم السابق',
                            'Remove previous submission file'))),
                  FilledButton(
                      onPressed: _busy ? null : () => _submit(submission),
                      child: Text(tr(c, 'تسليم الواجب', 'Submit homework'))),
                ],
                if (_error != null)
                  Text(_error!,
                      style: TextStyle(color: Theme.of(c).colorScheme.error)),
              ]);
            }),
      );
}
