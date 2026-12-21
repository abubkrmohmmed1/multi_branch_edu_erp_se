import 'package:edu_erp_frontend/screens/teacher_schedule_screen.dart';
import 'package:edu_erp_frontend/screens/teacher_workspace_screen.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

const _ctx = {
  'grade': 'الثالث الثانوي',
  'section': 'أ',
  'branch': 'الفرع الرئيسي'
};
const _lessonCtx = {
  ..._ctx,
  'subject': 'الرياضيات',
  'weekday': 1,
  'period_number': 2
};

void main() {
  testWidgets('designated attendance appears without granting teaching data',
      (tester) async {
    await tester.pumpWidget(MaterialApp(
        home: TeacherWorkspaceScreen(
            loadWorkspace: () async => {
                  'overview': {
                    'section_count': 0,
                    'subject_assignment_count': 0
                  },
                  'tools': {},
                  'sections': [],
                  'attendance_duties': [
                    {
                      'id': 1,
                      'grade': 'الثالث الثانوي',
                      'section': 'أ',
                      'branch': 'الفرع الرئيسي'
                    }
                  ],
                })));
    await tester.pumpAndSettle();
    expect(find.text('ما عندك إسناد تدريس حالياً.'), findsOneWidget);
    expect(find.text('فصول التحضير المكلّف بيها'), findsOneWidget);
    expect(find.text('فصولي وموادي'), findsNothing);
  });

  testWidgets(
      'daily register sends only selected editable mark with its revision',
      (tester) async {
    await tester.binding.setSurfaceSize(const Size(390, 844));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    String? mark;
    await tester.pumpWidget(MaterialApp(
        home: DailyAttendanceScreen(
      section: 5,
      date: '2026-12-21',
      duty: true,
      read: () async => {
        'ctx': _ctx,
        'revision': 4,
        'writable': true,
        'students': [
          {
            'id': 9,
            'full_name': 'طالبة مستجدة',
            'academic_code': 'S-9',
            'status': mark,
            'editable': true
          },
          {
            'id': 10,
            'full_name': 'طالب من السجل القديم',
            'academic_code': 'S-10',
            'status': 'present',
            'locked_mark': true,
            'editable': false
          },
        ]
      },
      write: (rev, fields) async {
        expect(rev, 4);
        expect(fields, [
          {'student_id': 9, 'status': 'late'}
        ]);
        mark = 'late';
      },
    )));
    await tester.pumpAndSettle();
    expect(find.text('كشف حضور اليوم'), findsOneWidget);
    expect(find.byType(DropdownButton<String>), findsOneWidget);
    expect(
        tester
            .widget<FilledButton>(
                find.widgetWithText(FilledButton, 'حفظ الحضور'))
            .onPressed,
        isNull);
    await tester.tap(find.byType(DropdownButton<String>));
    await tester.pumpAndSettle();
    await tester.tap(find.text('متأخر').last);
    await tester.pumpAndSettle();
    await tester.tap(find.text('حفظ الحضور'));
    await tester.pumpAndSettle();
    expect(mark, 'late');
    expect(find.textContaining('ما اتبعت أي إشعارات'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets(
      'lesson editor records the subject item independently of student attendance',
      (tester) async {
    await tester.binding.setSurfaceSize(const Size(390, 844));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    Map<String, dynamic>? lesson;
    await tester.pumpWidget(MaterialApp(
        home: LessonPlanScreen(
      section: 1,
      subject: 2,
      slot: 3,
      date: '2026-12-21',
      read: () async => {
        'slot': _lessonCtx,
        'revision': 6,
        'lesson': lesson,
        'students': [
          {'full_name': 'الطالب الأول', 'status': 'absent'}
        ]
      },
      write: (fields) async {
        expect(fields, {
          'title': 'مقدمة في النهايات',
          'notes': '',
          'state': 'taught',
          'revision': 6
        });
        lesson = {...fields, 'actual_teacher': 'المعلم التجريبي'};
      },
    )));
    await tester.pumpAndSettle();
    expect(find.text('حضور اليوم (عرض فقط)'), findsOneWidget);
    expect(find.text('غائب'), findsOneWidget);
    expect(find.byType(DropdownButtonFormField<String>), findsOneWidget);
    await tester.enterText(find.byType(TextField).first, 'مقدمة في النهايات');
    await tester.tap(find.byType(DropdownButtonFormField<String>));
    await tester.pumpAndSettle();
    await tester.tap(find.text('اتقدّمت').last);
    await tester.pumpAndSettle();
    await tester.tap(find.text('حفظ درس الحصة'));
    await tester.pumpAndSettle();
    expect(find.text('المعلم المنفّذ: المعلم التجريبي'), findsOneWidget);
  });
}
