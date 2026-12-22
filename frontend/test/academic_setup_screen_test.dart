import 'package:edu_erp_frontend/screens/academic_setup_screen.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  Future<void> mount(WidgetTester t,
      {required bool eligible, AcademicSetupWrite? write}) async {
    await t.binding.setSurfaceSize(const Size(390, 844));
    addTearDown(() => t.binding.setSurfaceSize(null));
    await t.pumpWidget(MaterialApp(
        home: AcademicSetupScreen(
            branchId: 1,
            write: write,
            load: (_) async => {
                  'branch': 1,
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
    await t.tap(find.text('1. المراحل'));
    await t.pumpAndSettle();
    await t.tap(find.text('7. المراجعة والتفعيل').last);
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
}
