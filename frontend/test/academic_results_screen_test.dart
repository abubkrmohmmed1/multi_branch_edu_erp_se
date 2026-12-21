import 'package:edu_erp_frontend/screens/academic_results_screen.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  testWidgets('teacher sends explicit zero and absence, not blank scores',
      (tester) async {
    await tester.binding.setSurfaceSize(const Size(800, 900));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    Map<String, dynamic>? sent;
    String? action;
    await tester.pumpWidget(MaterialApp(
        home: ResultSheetScreen(
      section: 1,
      subject: 2,
      assessment: 3,
      load: () async => {
        'pair': {
          'grade': 'الثالث الثانوي',
          'section': 'أ',
          'subject': 'رياضيات',
          'school_year': '2026-2027'
        },
        'assessment': {
          'title': 'رياضيات الدورة',
          'round': 'دورة خاصة',
          'period': 'الفترة الأولى',
          'state': 'draft',
          'max_score': '50',
          'revision': 2
        },
        'writable': true,
        'students': [
          for (final item in {1: 'هدى', 2: 'مصعب', 3: 'آلاء'}.entries)
            {
              'student_id': item.key,
              'full_name': item.value,
              'academic_code': 'S${item.key}'
            }
        ],
      },
      write: (verb, payload) async {
        action = verb;
        sent = payload;
      },
    )));
    await tester.pumpAndSettle();
    await tester.enterText(find.byType(TextFormField).first, '0');
    await tester.pumpAndSettle();
    await tester.ensureVisible(find.text('تسجيل غياب').at(1));
    await tester.tap(find.text('تسجيل غياب').at(1));
    await tester.pumpAndSettle();
    final save = find.text('حفظ الدرجات كمسودة');
    await tester.scrollUntilVisible(save, 200,
        scrollable: find.byType(Scrollable).first);
    await tester.tap(save);
    await tester.pumpAndSettle();
    expect(action, 'marks');
    expect(sent, {
      'revision': 2,
      'marks': [
        {'student_id': 1, 'status': 'scored', 'score': '0'},
        {'student_id': 2, 'status': 'absent'}
      ]
    });
  });

  testWidgets('round release is gated and confirmation is separate',
      (tester) async {
    var ready = false;
    var published = false;
    final calls = <List<int>>[];
    Future<Map<String, dynamic>> data() async => {
          'round': {
            'id': 9,
            'revision': 5,
            'name': 'دورة المدرسة',
            'published_at': published ? '2026-12-21 10:30:00' : null
          },
          'rounds': [
            {'id': 9, 'name': 'دورة المدرسة'}
          ],
          'totalPlanned': 2,
          'approved': ready ? 2 : 1,
          'canPublish': ready && !published,
          'pending': ready
              ? []
              : [
                  {
                    'grade': 'الثالث',
                    'section': 'أ',
                    'subject': 'فيزياء',
                    'state': 'submitted'
                  }
                ],
        };
    await tester.pumpWidget(MaterialApp(
        home: ExamRoundsScreen(
            load: data,
            publish: (id, revision) async {
              calls.add([id, revision]);
              published = true;
            })));
    await tester.pumpAndSettle();
    final release = find.widgetWithText(FilledButton, 'نشر نتائج الدورة كاملة');
    expect(tester.widget<FilledButton>(release).onPressed, isNull);
    ready = true;
    await tester.tap(find.byTooltip('تحديث'));
    await tester.pumpAndSettle();
    await tester.tap(release);
    await tester.pumpAndSettle();
    expect(calls, isEmpty);
    await tester.tap(find.text('نشر كل النتائج'));
    await tester.pumpAndSettle();
    expect(calls, [
      [9, 5]
    ]);
    expect(find.textContaining('الدورة منشورة للطلاب'), findsOneWidget);
    expect(release, findsNothing);
  });
}
