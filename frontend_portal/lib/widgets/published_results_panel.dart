import 'package:flutter/material.dart';
import 'package:madar_ui/madar_ui.dart';

class PublishedResultsPanel extends StatelessWidget {
  const PublishedResultsPanel({super.key, required this.rows});

  final List<Map<String, dynamic>> rows;

  @override
  Widget build(BuildContext context) {
    final groups = <Object, List<Map<String, dynamic>>>{};
    for (final row in rows) {
      final id = row['round_id'];
      if (id != null) groups.putIfAbsent(id, () => []).add(row);
    }
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Text(tr(context, 'النتائج المنشورة', 'Published results'),
            style: Theme.of(context).textTheme.titleMedium),
        const SizedBox(height: 8),
        if (groups.isEmpty)
          Card(
              child: Padding(
            padding: const EdgeInsets.all(16),
            child: Text(tr(context, 'لسه ما في نتائج منشورة.',
                'No results have been published yet.')),
          )),
        for (final group in groups.values)
          Card(
            child: Padding(
              padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Text('${group.first['round']}',
                      style: Theme.of(context).textTheme.titleMedium),
                  Text(
                      '${group.first['period']} · \u2066${group.first['school_year']}\u2069 · ${group.first['branch']}'),
                  for (final row in group) ...[
                    const Divider(),
                    ListTile(
                      contentPadding: EdgeInsets.zero,
                      title: Text('${row['subject']}'),
                      subtitle: Text('${row['exam_title']}'),
                      trailing: Text(row['status'] == 'absent'
                          ? tr(context, 'غائب', 'Absent')
                          : '\u2066${row['score']} / ${row['max_score']}\u2069'),
                    ),
                  ],
                ],
              ),
            ),
          ),
      ],
    );
  }
}
