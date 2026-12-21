import 'package:edu_erp_frontend/screens/teacher_cover_screen.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

const _math = {
  'grade': 'الثالث',
  'section': 'أ',
  'subject': 'رياضيات',
  'branch': 'الفرع الرئيسي',
  'date': '2026-12-21',
  'period_number': 1,
  'starts_at': '09:00:00',
  'slot_id': 11
};
final _physics = {
  ..._math,
  'subject': 'فيزياء',
  'period_number': 2,
  'starts_at': '09:45:00',
  'slot_id': 12
};

Future<void> _case(WidgetTester tester,
    {required bool swap,
    required bool staff,
    required List<List<Object?>> calls}) async {
  final kind = swap ? 'swap' : 'cover';
  var state = staff ? (swap ? 'confirmed' : 'awaiting_admin') : 'pending';
  await tester.pumpWidget(MaterialApp(
      home: CoverRequestScreen(
    id: 1,
    staff: staff,
    load: () async => {
      'cover': {
        'kind': kind,
        'state': state,
        'revision': 1,
        'first': _math,
        'second': swap ? _physics : null,
        'from_teacher': 'أستاذ أحمد',
        'to_teacher': 'أستاذة سارة',
        'from_employee_id': 1,
        'to_employee_id': 2
      },
      'mine': staff ? null : 2,
      'actions': {
        'accept': state == 'pending',
        'approve': staff && state == 'awaiting_admin'
      }
    },
    write: (action, rev, reason) async {
      calls.add([action, rev, reason]);
      state = swap || staff ? 'confirmed' : 'awaiting_admin';
    },
  )));
  await tester.pumpAndSettle();
}

void main() {
  testWidgets('peer acceptance of a cover says it still needs a supervisor',
      (tester) async {
    final calls = <List<Object?>>[];
    await _case(tester, swap: false, staff: false, calls: calls);
    await tester.tap(find.widgetWithText(FilledButton, 'قبول الطلب'));
    await tester.pumpAndSettle();
    expect(find.text('قبولك بيتبعو اعتماد المشرف قبل تغيير الحصة.'),
        findsOneWidget);
    expect(calls, isEmpty);
    await tester.tap(find.text('تأكيد'));
    await tester.pumpAndSettle();
    expect(calls, [
      ['accept', 1, null]
    ]);
    expect(find.text('بانتظار اعتماد المشرف'), findsOneWidget);
    expect(find.text('اعتماد التغطية'), findsNothing);
  });

  testWidgets('supervisor can approve a cover, but swaps are view-only',
      (tester) async {
    final calls = <List<Object?>>[];
    await _case(tester, swap: false, staff: true, calls: calls);
    await tester.tap(find.widgetWithText(FilledButton, 'اعتماد التغطية'));
    await tester.pumpAndSettle();
    expect(find.text('الاعتماد حيغير التعيين للحصة المحددة.'), findsOneWidget);
    await tester.tap(find.text('تأكيد'));
    await tester.pumpAndSettle();
    expect(calls, [
      ['approve', 1, null]
    ]);
    await tester.pumpWidget(const SizedBox.shrink());
    await _case(tester, swap: true, staff: true, calls: calls);
    expect(find.text('الحصة الأولى'), findsOneWidget);
    expect(find.text('الحصة التانية'), findsOneWidget);
    expect(find.text('اعتماد التغطية'), findsNothing);
    expect(find.text('إلغاء التغطية'), findsNothing);
  });
}
