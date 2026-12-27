import 'package:edu_erp_frontend/screens/academic_results_screen.dart';
import 'package:edu_erp_frontend/screens/supervisor_sections_screen.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

Map<String, dynamic> round({required bool office}) => {
      'enforced': true,
      'canPlan': office,
      'scoped': !office,
      'canPublish': false,
      'round': {'id': 9, 'revision': 1, 'name': 'دورة', 'published_at': null},
      'rounds': [
        {'id': 9, 'name': 'دورة'}
      ],
      'totalPlanned': 1,
      'approved': 0,
      'planned': [
        {'section_id': 2, 'grade': 'الثالث', 'section': 'أ', 'subject': 'رياضيات'}
      ],
      'problems': office ? ['فصول ما عندها مشرف: الثالث · ب'] : [],
    };

void main() {
  testWidgets('supervisor sees own status only, with no publish button',
      (tester) async {
    await tester.pumpWidget(MaterialApp(
        home: ExamRoundsScreen(load: () async => round(office: false))));
    await tester.pumpAndSettle();
    expect(find.text('حالة الكشوف'), findsOneWidget);
    expect(find.text('نشر نتائج الدورة كاملة'), findsNothing);
    expect(find.text('تعديل خطة الدورة'), findsNothing);
  });

  testWidgets('exam office sees class lists, gaps and a gated publish button',
      (tester) async {
    await tester.pumpWidget(MaterialApp(
        home: ExamRoundsScreen(load: () async => round(office: true))));
    await tester.pumpAndSettle();
    expect(find.text('طلاب ومواد الدورة'), findsOneWidget);
    expect(find.textContaining('فصول ما عندها مشرف'), findsOneWidget);
    final publish =
        find.widgetWithText(FilledButton, 'نشر نتائج الدورة كاملة');
    await tester.scrollUntilVisible(publish, 200,
        scrollable: find.byType(Scrollable).first);
    expect(tester.widget<FilledButton>(publish).onPressed, isNull);
  });

  testWidgets('director follows progress with no create or publish action',
      (tester) async {
    await tester.pumpWidget(MaterialApp(
        home: ExamRoundsScreen(
            load: () async =>
                round(office: false)..['scoped'] = false)));
    await tester.pumpAndSettle();
    expect(find.textContaining('متابعة فقط'), findsOneWidget);
    expect(find.text('تجهيز دورة امتحانات جديدة'), findsNothing);
    expect(find.text('نشر نتائج الدورة كاملة'), findsNothing);
  });

  testWidgets('sheet hides review actions when the server says no',
      (tester) async {
    await tester.pumpWidget(MaterialApp(
        home: ResultSheetScreen(
            section: 1,
            subject: 1,
            assessment: 1,
            admin: true,
            load: () async => {
                  'canReview': false,
                  'writable': true,
                  'pair': {'school_year': '2026-2027'},
                  'assessment': {
                    'state': 'submitted',
                    'revision': 2,
                    'title': 'اختبار'
                  },
                  'students': [],
                })));
    await tester.pumpAndSettle();
    expect(find.text('اعتماد بدون نشر'), findsNothing);
    expect(find.text('إرجاع للتصحيح'), findsNothing);
  });

  testWidgets('assigning a supervisor sends the section and supervisor only',
      (tester) async {
    final writes = <String>[];
    await tester.pumpWidget(MaterialApp(
        home: SupervisorSectionsScreen(
            load: () async => {
                  'branch': 1,
                  'enforced': false,
                  'canToggle': false,
                  'problems': [],
                  'years': [],
                  'supervisors': [
                    {'id': 7, 'name': 'سلمى'}
                  ],
                  'sections': [
                    {'id': 3, 'grade': 'الثالث', 'name': 'أ', 'supervisors': []}
                  ],
                },
            write: (path, payload) async => writes.add('$path $payload'))));
    await tester.pumpAndSettle();
    expect(find.text('ما عنده مشرف'), findsOneWidget);
    expect(find.text('التفعيل من المدير العام.'), findsOneWidget);
    await tester.tap(find.text('إضافة مشرف'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('سلمى'));
    await tester.pumpAndSettle();
    expect(writes, ['/sections/3 {supervisor: 7}']);
  });
}
