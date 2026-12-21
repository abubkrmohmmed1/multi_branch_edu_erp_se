import 'package:edu_erp_frontend/screens/scoped_teacher_tool_screen.dart';
import 'package:edu_erp_frontend/screens/teacher_workspace_screen.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

const pair = {
  'grade': 'الثالث الثانوي',
  'section': 'أ',
  'subject': 'الرياضيات',
  'branch': 'الفرع الرئيسي',
  'school_today': '2026-12-21',
  'year_ends': '2027-06-01',
};

void main() {
  testWidgets('only granted tools display on each subject card on mobile',
      (tester) async {
    await tester.binding.setSurfaceSize(const Size(390, 844));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    await tester.pumpWidget(MaterialApp(
        home: TeacherWorkspaceScreen(
            loadWorkspace: () async => {
                  'overview': {
                    'section_count': 1,
                    'subject_assignment_count': 1
                  },
                  'tools': {
                    'roster': true,
                    'bank': false,
                    'homework': true,
                    'exams': true
                  },
                  'sections': [
                    {
                      'id': 5,
                      'name': 'أ',
                      'grade': 'الثالث الثانوي',
                      'branch': 'الفرع الرئيسي',
                      'school_year': '2026-2027',
                      'subjects': [
                        {'id': 8, 'name': 'الرياضيات'}
                      ]
                    }
                  ],
                })));
    await tester.pumpAndSettle();
    final subject = find
        .ancestor(of: find.text('الرياضيات'), matching: find.byType(Card))
        .first;
    expect(find.descendant(of: subject, matching: find.text('الواجبات')),
        findsOneWidget);
    expect(find.text('بنك الأسئلة'), findsNothing);
    expect(find.text('الامتحانات'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets(
      'adding a bank question sends only editor fields and refreshes list',
      (tester) async {
    final rows = <Map<String, dynamic>>[];
    await tester.pumpWidget(MaterialApp(
        home: ScopedTeacherToolScreen(
      section: 1,
      subject: 2,
      kind: 'bank',
      read: (path, page) async {
        expect(path, 'bank');
        return {
          'pair': pair,
          'items': {'data': rows}
        };
      },
      write: (path, values) async {
        expect(path, 'bank');
        expect(values, {
          'body': 'اشرح فكرة النهايات',
          'question_type': 'essay',
          'difficulty': 'medium',
          'answer_key': ''
        });
        rows.add({'id': 17, ...values});
        return 17;
      },
    )));
    await tester.pumpAndSettle();
    await tester.tap(find.text('إضافة سؤال'));
    await tester.pumpAndSettle();
    await tester.enterText(find.byType(TextField).first, 'اشرح فكرة النهايات');
    await tester.tap(find.text('حفظ'));
    await tester.pumpAndSettle();
    expect(find.text('اشرح فكرة النهايات'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets(
      'exam draft uses its own question route and can import scoped bank item',
      (tester) async {
    final questions = <Map<String, dynamic>>[];
    await tester.pumpWidget(MaterialApp(
        home: ScopedTeacherToolScreen(
      section: 1,
      subject: 2,
      kind: 'exams',
      exam: 12,
      read: (path, page) async {
        expect(path, 'exams/12');
        return {
          'pair': pair,
          'record': {'title': 'امتحان تجريبي'},
          'questions': {'data': questions},
          'bank': [
            {'id': 8, 'body': 'اشرح المثال الأول'}
          ]
        };
      },
      write: (path, values) async {
        expect(path, 'exams/12/questions');
        expect(values, {'bank_id': 8, 'marks': 2.0});
        questions.add({'id': 5, 'body': 'اشرح المثال الأول', 'marks': 2});
        return 5;
      },
    )));
    await tester.pumpAndSettle();
    await tester.tap(find.text('إضافة من البنك'));
    await tester.pumpAndSettle();
    await tester.tap(find.byType(DropdownButtonFormField<int>));
    await tester.pumpAndSettle();
    await tester.tap(find.text('اشرح المثال الأول').last);
    await tester.pumpAndSettle();
    await tester.tap(find.text('حفظ'));
    await tester.pumpAndSettle();
    expect(find.text('اشرح المثال الأول'), findsOneWidget);
    expect(find.text('المسودات ما بتظهر للطلاب.'), findsOneWidget);
  });
}
