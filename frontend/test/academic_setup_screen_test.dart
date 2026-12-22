import 'package:edu_erp_frontend/screens/academic_setup_screen.dart';
import 'package:edu_erp_frontend/widgets/task_cards.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  Future<void> mount(WidgetTester t,
      {required bool eligible,
      AcademicSetupWrite? write,
      bool wrongBranch = false}) async {
    await t.binding.setSurfaceSize(const Size(390, 844));
    addTearDown(() => t.binding.setSurfaceSize(null));
    await t.pumpWidget(MaterialApp(
        home: AcademicSetupScreen(
            branchId: 1,
            write: write,
            load: (scope) async => {
                  'branch': wrongBranch ? 8 : 1,
                  'branches': [
                    {'id': 1, 'name': 'الفرع التجريبي'}
                  ],
                  'years': [
                    {'id': 7, 'name': '2026-2027', 'state': 'draft'}
                  ],
                  'year': {'id': 7, 'name': '2026-2027', 'state': 'draft'},
                  'stages': [
                    {'id': 3, 'name': 'المرحلة الأولى'},
                    {'id': 8, 'name': 'المرحلة الثانية'}
                  ],
                  'grades': [
                    {
                      'id': 6,
                      'name': 'صف ألف',
                      'academic_stage_id': 3,
                      'stage': 'المرحلة الأولى'
                    },
                    {
                      'id': 9,
                      'name': 'صف باء',
                      'academic_stage_id': 8,
                      'stage': 'المرحلة الثانية'
                    }
                  ],
                  'sections': [
                    {
                      'id': 2,
                      'name': 'أ',
                      'grade_id': 6,
                      'academic_stage_id': 3,
                      'grade': 'صف ألف',
                      'grade_stage': 'المرحلة الأولى',
                      'archived': 0
                    }
                  ],
                  'sectionId': 2,
                  if (scope['tab'] == 'teaching' && scope['section'] == 2) ...{
                    'subjects': [
                      {'id': 14, 'name': 'الفيزياء'}
                    ],
                    'teachers': [
                      {
                        'id': 29,
                        'full_name': 'معلّم تجريبي',
                        'employee_code': 'EMP-001'
                      }
                    ],
                  },
                  'access': {'settings': true, 'global': true, 'teach': true},
                  'reviewState': {
                    'eligible': eligible,
                    if (!eligible) 'reason': 'جهّز الفصل أول.'
                  },
                })));
    await t.pumpAndSettle();
  }

  testWidgets('stage opens scoped grades and sections, with no write',
      (t) async {
    await mount(t,
        eligible: false,
        write: (_, __) async => throw StateError('unexpected write'));
    expect(find.byType(TaskCard), findsNWidgets(7));
    await t.tap(find.text('1. المراحل'));
    await t.pumpAndSettle();
    await t.tap(find.text('المرحلة الأولى').first);
    await t.pumpAndSettle();
    expect(find.text('صف ألف'), findsOneWidget);
    expect(find.text('صف باء'), findsNothing);
    await t.tap(find.text('صف ألف'));
    await t.pumpAndSettle();
    expect(find.text('صف ألف · أ'), findsOneWidget);
    expect(find.text('الفصل بيأخذ مرحلة الصف، وما بتختار المرحلة تاني.'),
        findsOneWidget);
    expect(t.takeException(), isNull);
  });

  testWidgets(
      'activation previews impact, requires explicit confirmation and keeps scope',
      (t) async {
    final writes = <Map<String, dynamic>>[];
    await mount(t, eligible: true, write: (action, fields) async {
      writes.add({'action': action, ...fields});
      return {'message': 'تم التفعيل'};
    });
    await t.ensureVisible(find.text('7. المراجعة والتفعيل'));
    await t.pumpAndSettle();
    await t.tap(find.text('7. المراجعة والتفعيل'));
    await t.pumpAndSettle();
    await t.ensureVisible(find.text('مراجعة التفعيل'));
    await t.tap(find.text('مراجعة التفعيل'));
    await t.pumpAndSettle();
    expect(writes, isEmpty);
    await t.tap(find.text('تفعيل السنة').last);
    await t.pumpAndSettle();
    expect(writes.single, {
      'action': 'activate',
      'branch_id': 1,
      'year': 7,
      'tab': 'setup',
      'confirm': true
    });
    expect(t.takeException(), isNull);
  });

  testWidgets('refuses a setup response for a branch the user did not choose',
      (t) async {
    await mount(t, eligible: false, wrongBranch: true);
    expect(
        find.text('نطاق الفرع ما مطابق للاختيار. ارجع واختار الفرع من جديد.'),
        findsOneWidget);
    expect(find.byType(TaskCard), findsNothing);
  });

  testWidgets(
      'assignment requires a section and reviews before preserving exact IDs and dates',
      (t) async {
    final writes = <Map<String, dynamic>>[];
    await mount(t, eligible: false, write: (action, fields) async {
      writes.add({'action': action, ...fields});
      if (writes.length == 1) throw Exception('الإسناد متداخل مع تاريخ سابق.');
      return {'message': 'اتحفظ الإسناد'};
    });
    await t.ensureVisible(find.text('6. الإسناد'));
    await t.pumpAndSettle();
    await t.tap(find.text('6. الإسناد'));
    await t.pumpAndSettle();
    expect(find.text('إضافة إسناد'), findsNothing);
    await t.tap(find.byType(DropdownButtonFormField<int>).last);
    await t.pumpAndSettle();
    await t.tap(find.text('صف ألف · أ').last);
    await t.pumpAndSettle();
    await t.tap(find.text('إضافة إسناد'));
    await t.pumpAndSettle();
    expect(find.byType(AlertDialog), findsNothing);
    expect(find.text('الفصل: صف ألف · أ'), findsOneWidget);
    final dropdowns = find.byType(DropdownButtonFormField<int>);
    await t.tap(dropdowns.at(0));
    await t.pumpAndSettle();
    await t.tap(find.text('الفيزياء').last);
    await t.pumpAndSettle();
    await t.tap(dropdowns.at(1));
    await t.pumpAndSettle();
    await t.tap(find.text('معلّم تجريبي · EMP-001').last);
    await t.pumpAndSettle();
    final dates = find.byType(TextField);
    t.widget<TextField>(dates.at(0)).controller!.text = '2026-12-22';
    t.widget<TextField>(dates.at(1)).controller!.text = '2027-06-30';
    await t.tap(find.text('مراجعة الإسناد'));
    await t.pumpAndSettle();
    expect(find.text('راجع الإسناد قبل الحفظ'), findsOneWidget);
    expect(writes, isEmpty);
    await t.tap(find.text('حفظ'));
    await t.pumpAndSettle();
    expect(find.text('الإسناد متداخل مع تاريخ سابق.'), findsOneWidget);
    expect(find.text('معلّم تجريبي · EMP-001'), findsOneWidget);
    await t.tap(find.text('حفظ'));
    await t.pumpAndSettle();
    expect(writes, hasLength(2));
    expect(writes.last, {
      'action': 'assign',
      'branch_id': 1,
      'year': 7,
      'section': 2,
      'tab': 'teaching',
      'subject': 14,
      'employee': 29,
      'starts_on': '2026-12-22',
      'ends_before': '2027-06-30',
    });
    expect(find.text('إسناد المعلمين'), findsOneWidget);
    expect(t.takeException(), isNull);
  });
}
