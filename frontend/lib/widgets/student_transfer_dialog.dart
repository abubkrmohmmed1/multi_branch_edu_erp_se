import 'package:flutter/material.dart';

class StudentTransferDialog extends StatefulWidget {
  const StudentTransferDialog({
    super.key,
    required this.student,
    required this.source,
    required this.destinations,
    required this.transfer,
  });
  final String student, source;
  final Map<int, String> destinations;
  final Future<void> Function(int) transfer;

  @override
  State<StudentTransferDialog> createState() => _StudentTransferDialogState();
}

class _StudentTransferDialogState extends State<StudentTransferDialog> {
  int? _destination;
  bool _review = false, _saving = false;
  String? _error;

  Future<void> _confirm() async {
    final destination = _destination;
    if (_saving || destination == null || !_review) return;
    setState(() {
      _saving = true;
      _error = null;
    });
    try {
      await widget.transfer(destination);
      if (mounted) Navigator.pop(context, destination);
    } catch (error) {
      if (mounted) {
        setState(() {
          _saving = false;
          _review = false;
          _error = error.toString().replaceFirst('Exception: ', '');
        });
      }
    }
  }

  @override
  Widget build(BuildContext context) => PopScope(
        canPop: !_saving,
        child: AlertDialog(
          scrollable: true,
          title: Text(_review ? 'مراجعة نقل الطالب' : 'اختار الفرع الجديد'),
          content: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 420),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Text(
                  widget.student,
                  style: Theme.of(context).textTheme.titleMedium,
                ),
                const SizedBox(height: 6),
                Text('من: ${widget.source}'),
                const SizedBox(height: 10),
                if (_review) ...[
                  Text(
                    'إلى: ${widget.destinations[_destination]}',
                    style: Theme.of(context).textTheme.titleSmall,
                  ),
                  const SizedBox(height: 8),
                  const Text(
                    'راجع اسم الطالب والفرعين. النقل ما بيتم إلا بعد التأكيد.',
                  ),
                ] else
                  DropdownButtonFormField<int>(
                    initialValue: _destination,
                    isExpanded: true,
                    decoration:
                        const InputDecoration(labelText: 'الفرع الجديد'),
                    items: [
                      for (final entry in widget.destinations.entries)
                        DropdownMenuItem(
                          value: entry.key,
                          child: Text(entry.value,
                              overflow: TextOverflow.ellipsis),
                        ),
                    ],
                    onChanged: (value) => setState(() {
                      _destination = value;
                      _error = null;
                    }),
                  ),
                if (_error != null)
                  Padding(
                    padding: const EdgeInsets.only(top: 12),
                    child: Semantics(
                      liveRegion: true,
                      child: Text(
                        _error!,
                        style: TextStyle(
                          color: Theme.of(context).colorScheme.error,
                        ),
                      ),
                    ),
                  ),
              ],
            ),
          ),
          actions: [
            TextButton(
              onPressed: _saving
                  ? null
                  : _review
                      ? () => setState(() => _review = false)
                      : () => Navigator.pop(context),
              child: Text(_review ? 'تغيير الفرع' : 'إلغاء'),
            ),
            FilledButton(
              onPressed: _saving || _destination == null
                  ? null
                  : _review
                      ? _confirm
                      : () => setState(() => _review = true),
              child: Text(
                _saving
                    ? 'جاري النقل…'
                    : _review
                        ? 'تأكيد النقل'
                        : 'مراجعة النقل',
              ),
            ),
          ],
        ),
      );
}
