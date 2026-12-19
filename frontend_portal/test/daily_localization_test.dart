import 'dart:convert';

import 'package:edu_erp_portal/main.dart';
import 'package:edu_erp_portal/screens/guardian_home_screen.dart';
import 'package:edu_erp_portal/screens/student_course_detail_screen.dart';
import 'package:edu_erp_portal/screens/student_home_screen.dart';
import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

const _course = {
  'id': 1,
  'subject_name': 'العلوم',
  'teacher_name': 'معلم تجريبي',
  'lessons': [
    {'id': 1, 'title': 'دورة الماء'}
  ],
  'assignments': [
    {'id': 1, 'title': 'نشاط تجريبي', 'due_date': '2026-12-24', 'max_score': 20}
  ],
};

Future<void> _show(WidgetTester tester, Widget home) async {
  portalUiPreferences.mode = ThemeMode.dark;
  addTearDown(() => portalUiPreferences.mode = ThemeMode.light);
  await tester.binding.setSurfaceSize(const Size(320, 720));
  addTearDown(() => tester.binding.setSurfaceSize(null));
  await tester.pumpWidget(MaterialApp(
    locale: const Locale('en'),
    supportedLocales: const [Locale('ar'), Locale('en')],
    localizationsDelegates: GlobalMaterialLocalizations.delegates,
    builder: (context, child) => MediaQuery(
      data: MediaQuery.of(context)
          .copyWith(textScaler: const TextScaler.linear(1.4)),
      child: child!,
    ),
    home: home,
  ));
  await tester.pumpAndSettle();
}

Future<void> _tab(WidgetTester tester, String label) async {
  final tab = find.text(label).last;
  await tester.ensureVisible(tab);
  await tester.tap(tab);
  await tester.pumpAndSettle();
}

void _dark(WidgetTester tester, Finder finder) {
  final ctx = tester.element(finder);
  expect(Theme.of(ctx).brightness, Brightness.dark);
  expect(Directionality.of(ctx), TextDirection.ltr);
}

void main() {
  testWidgets(
      'guardian daily pages translate and Bankak keeps decimal amount in dark mode',
      (tester) async {
    await http.runWithClient(() async {
      await _show(tester, const GuardianHomeScreen());
      await _tab(tester, 'Installments');
      _dark(tester, find.text('Remaining'));
      expect(find.text('29,500.15'), findsOneWidget);
      await tester.drag(find.byType(ListView).first, const Offset(0, -440));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Bankak notice'));
      await tester.pumpAndSettle();
      _dark(tester, find.text('Send bank transfer notice'));
      expect(
          tester
              .widgetList<TextField>(find.byType(TextField))
              .first
              .controller!
              .text,
          '29500.15');
      await tester.tap(find.text('Cancel'));
      await tester.pumpAndSettle();
      await _tab(tester, 'Notifications');
      expect(find.text('Awaiting review'), findsOneWidget);
      expect(tester.takeException(), isNull);
    },
        () => MockClient((request) async {
              expect(request.method, 'GET');
              return http.Response(
                  jsonEncode({
                    'students': [
                      {'id': 1, 'full_name': 'مريم أحمد'}
                    ],
                    'invoices': [
                      {
                        'id': 1,
                        'student_id': 1,
                        'invoice_number': 'INV-REVIEW-2026-000000000001',
                        'net_amount': '42000.25',
                        'paid_amount': '12500.10',
                        'status': 'partial',
                        'currency_code': 'SDG'
                      }
                    ],
                    'payment_notices': [
                      {
                        'id': 1,
                        'invoice_id': 1,
                        'reference_no': 'BK-1234',
                        'amount': '12500.10',
                        'status': 'pending'
                      }
                    ],
                  }),
                  200,
                  headers: {'content-type': 'application/json; charset=utf-8'});
            }));
  });

  testWidgets('student course assignment dialog keeps English and dark theme',
      (tester) async {
    await _show(
        tester,
        StudentCourseDetailScreen(
            course: _course, aiQuota: const {}, onQuotaUpdated: (_) {}));
    await _tab(tester, 'Assignments (1)');
    _dark(tester, find.text('Submit assignment'));
    await tester.tap(find.text('Submit assignment'));
    await tester.pumpAndSettle();
    _dark(tester, find.text('Submit answer'));
    expect(tester.takeException(), isNull);
  });

  testWidgets('student schedule translates labels but preserves subject names',
      (tester) async {
    await http.runWithClient(() async {
      await _show(tester, const StudentHomeScreen());
      await _tab(tester, 'Schedule');
      _dark(tester, find.text('Monday'));
      expect(find.text('العلوم'), findsOneWidget);
      expect(tester.takeException(), isNull);
    },
        () => MockClient((_) async => http.Response(
            jsonEncode({
              'student': {'full_name': 'مريم أحمد'},
              'timetable': [
                {
                  'day_of_week': 'mon',
                  'period_number': 1,
                  'subject_name': 'العلوم',
                  'teacher_name': 'معلم تجريبي',
                  'room_name': 'A2'
                }
              ],
            }),
            200,
            headers: {'content-type': 'application/json; charset=utf-8'})));
  });
}
