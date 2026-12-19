import 'dart:convert';

import 'package:edu_erp_frontend/screens/attendance_screen.dart';
import 'package:edu_erp_frontend/screens/courses_screen.dart';
import 'package:edu_erp_frontend/screens/invoices_screen.dart';
import 'package:edu_erp_frontend/services/api_client.dart';
import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_ui/madar_ui.dart';

const _studentName = 'مريم أحمد محمد عبدالله';
const _invoice = 'INV-REVIEW-2026-000000000001';
const _assignment = 'واجب: نشاط دورة الماء';

Future<void> _render(WidgetTester tester, Widget home) async {
  await tester.binding.setSurfaceSize(const Size(320, 720));
  addTearDown(() => tester.binding.setSurfaceSize(null));
  await tester.pumpWidget(MaterialApp(
    locale: const Locale('ar'),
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

MockClient _api() => MockClient((request) async {
      expect(request.method, 'GET');
      final path = request.url.path.split('/').last;
      final json = switch (path) {
        'invoices' => {
            'data': [
              {
                'student_name': _studentName,
                'status': 'partial',
                'invoice_number': _invoice,
                'net_amount': '1000.05',
                'paid_amount': '20.00',
                'currency_code': 'SDG',
                'branch_name': 'فرع أم درمان'
              }
            ]
          },
        'courses' => {
            'data': [
              {
                'id': 1,
                'subject_name': 'العلوم',
                'assignments': [
                  {
                    'id': 2,
                    'title': 'نشاط دورة الماء',
                    'due_date': '2026-12-25',
                    'submission_count': 3,
                    'has_attachment': true,
                    'attachment_name': 'Science-01.pdf'
                  }
                ]
              }
            ]
          },
        'students' => {
            'data': [
              {'id': 1, 'full_name': _studentName, 'grade_level': 'الصف السادس'}
            ]
          },
        'attendances' => {
            'data': [
              {'student_id': 1, 'status': 'late'}
            ]
          },
        _ => {'data': []},
      };
      return http.Response(jsonEncode(json), 200,
          headers: {'content-type': 'application/json; charset=utf-8'});
    });

void main() {
  setUp(() => ApiClient.instance.currentUser = {
        'permissions': [
          'notices.submit',
          'invoices.manage',
          'attendance.manage',
          'courses.manage'
        ]
      });
  tearDown(() => ApiClient.instance.currentUser = null);

  testWidgets('staff invoice leaves text wide and keeps both permitted actions',
      (tester) async {
    await http.runWithClient(() async {
      await _render(tester, const InvoicesScreen());
      expect(find.text(_studentName), findsOneWidget);
      expect(tester.getSize(find.text(_studentName)).width, greaterThan(150));
      expect(tester.widget<Text>(find.text(_invoice)).textDirection,
          TextDirection.ltr);
      expect(
          find.descendant(
              of: find.byType(ActionCard), matching: find.byType(FilledButton)),
          findsOneWidget);
      expect(find.byType(OutlinedButton), findsOneWidget);
      expect(tester.takeException(), isNull);
    }, _api);
  });

  testWidgets(
      'draft stays uncollectable and exposes its annual edit and post actions',
      (tester) async {
    ApiClient.instance.currentUser = {
      'role': 'accountant',
      'branch_id': 1,
      'permissions': ['invoices.manage', 'notices.submit'],
    };
    final api = MockClient((request) async {
      final response = {
        'data': [
          {
            'id': 1,
            'student_name': _studentName,
            'invoice_number': _invoice,
            'state': 'draft',
            'status': 'unpaid',
            'billing_kind': 'standard',
            'academic_year': '2026-2027',
            'net_amount': '1000.05',
            'paid_amount': '0.00',
            'currency_code': 'SDG',
            'print_adjustments': [
              {'kind': 'draft', 'label': 'الزي المدرسي', 'amount': '20.05'}
            ],
          }
        ],
      };
      expect(request.method, 'GET');
      return http.Response(jsonEncode(response), 200,
          headers: {'content-type': 'application/json; charset=utf-8'});
    });
    await http.runWithClient(() async {
      await _render(tester, const InvoicesScreen());
      expect(find.text('مسودة'), findsOneWidget);
      expect(find.text('ترحيل المسودة'), findsOneWidget);
      expect(find.text('تحصيل'), findsNothing);
      expect(find.text('رفع إشعار'), findsNothing);
      await tester.tap(find.text('تعديل البنود'));
      await tester.pumpAndSettle();
      expect(find.text('تعديل بنود المسودة'), findsOneWidget);
      expect(find.text('الزي المدرسي'), findsOneWidget);
      expect(tester.takeException(), isNull);
    }, () => api);
  });

  testWidgets('course assignment controls occupy a separate wrapping row',
      (tester) async {
    await http.runWithClient(() async {
      await _render(tester, const CoursesScreen(branchId: 1));
      expect(find.text(_assignment), findsOneWidget);
      expect(tester.getSize(find.text(_assignment)).width, greaterThan(135));
      final card = find.byType(ActionCard);
      expect(
          find.descendant(
              of: card,
              matching:
                  find.byWidgetPredicate((widget) => widget is TextButton)),
          findsNWidgets(2));
      expect(tester.takeException(), isNull);
    }, _api);
  });

  testWidgets('four attendance choices wrap without losing the selected state',
      (tester) async {
    await http.runWithClient(() async {
      await _render(tester, const AttendanceScreen());
      expect(find.byType(OutlinedButton), findsNWidgets(4));
      final selected = find.byWidgetPredicate(
          (w) => w is Semantics && w.properties.selected == true);
      expect(find.descendant(of: selected, matching: find.text('متأخر')),
          findsOneWidget);
      expect(tester.takeException(), isNull);
    }, _api);
  });
}
