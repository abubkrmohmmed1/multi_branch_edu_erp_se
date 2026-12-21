import 'package:edu_erp_frontend/screens/teacher_workspace_screen.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

Map<String, dynamic> workspace({bool assigned = true, bool canRead = true}) => {
      'overview': {
        'section_count': assigned ? 2 : 0,
        'subject_assignment_count': assigned ? 3 : 0
      },
      'tools': {'roster': assigned && canRead},
      'sections': assigned
          ? [
              {
                'id': 1,
                'name': 'أ',
                'grade': 'الثالث الثانوي',
                'branch': 'الفرع الرئيسي',
                'school_year': '2026-2027',
                'subjects': [
                  {'id': 1, 'name': 'الرياضيات'},
                  {'id': 2, 'name': 'الفيزياء'}
                ]
              },
              {
                'id': 2,
                'name': 'ب',
                'grade': 'الثالث الثانوي',
                'branch': 'الفرع الرئيسي',
                'school_year': '2026-2027',
                'subjects': [
                  {'id': 3, 'name': 'الكيمياء'}
                ]
              },
            ]
          : [],
    };

void main() {
  testWidgets('empty state does not render school data or academic tools',
      (tester) async {
    await tester.pumpWidget(MaterialApp(
        home: TeacherWorkspaceScreen(
            loadWorkspace: () async => workspace(assigned: false))));
    await tester.pumpAndSettle();
    expect(find.text('لسه ما اتسند ليك أي فصل أو مادة'), findsOneWidget);
    expect(find.text('فصولي وموادي'), findsNothing);
    expect(find.text('كشف الطلاب'), findsNothing);
    expect(find.text('الفرع الرئيسي'), findsNothing);
  });

  testWidgets('narrow screen groups subjects in section cards without overflow',
      (tester) async {
    await tester.binding.setSurfaceSize(const Size(375, 820));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    await tester.pumpWidget(MaterialApp(
        home: TeacherWorkspaceScreen(loadWorkspace: () async => workspace())));
    await tester.pumpAndSettle();
    final sectionA = find.ancestor(
        of: find.text('الثالث الثانوي · أ'), matching: find.byType(Card));
    final sectionB = find.ancestor(
        of: find.text('الثالث الثانوي · ب'), matching: find.byType(Card));
    expect(find.descendant(of: sectionA, matching: find.text('الرياضيات')),
        findsOneWidget);
    expect(find.descendant(of: sectionA, matching: find.text('الفيزياء')),
        findsOneWidget);
    expect(find.descendant(of: sectionA, matching: find.text('الكيمياء')),
        findsNothing);
    expect(find.descendant(of: sectionB, matching: find.text('الكيمياء')),
        findsOneWidget);
    expect(find.text('كشف الطلاب'), findsNWidgets(3));
    expect(tester.takeException(), isNull);
  });

  testWidgets('denied roster stays hidden; reloading removes revoked data',
      (tester) async {
    var assigned = true;
    final child = MaterialApp(
        home: TeacherWorkspaceScreen(
            loadWorkspace: () async =>
                workspace(assigned: assigned, canRead: false)));
    await tester.pumpWidget(child);
    await tester.pumpAndSettle();
    expect(find.text('الرياضيات'), findsOneWidget);
    expect(find.text('كشف الطلاب'), findsNothing);
    assigned = false;
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    await tester.pumpAndSettle();
    expect(find.text('الرياضيات'), findsNothing);
    expect(find.text('لسه ما اتسند ليك أي فصل أو مادة'), findsOneWidget);
  });
}
