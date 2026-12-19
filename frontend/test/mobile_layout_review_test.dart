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

MockClient _api([void Function(http.Request)? track]) =>
    MockClient((request) async {
      track?.call(request);
      expect(request.method, 'GET');
      final path = request.url.path.split('/').last;
      final json = switch (path) {
        'invoices' => {
            'data': [
              {
                'id': 1,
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
        '1' => {
            'id': 1,
            'student_name': _studentName,
            'invoice_number': _invoice,
            'display_state': 'partial',
            'net_amount': '1000.05',
            'paid_amount': '20.00',
            'remaining': '980.05',
            'currency_code': 'SDG',
            'gross_amount': '1000.05',
            'branch_name': 'فرع أم درمان',
            'academic_year': '2026-2027',
            'actions': {'payment': true, 'notice': true},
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

  testWidgets(
      'staff searches existing invoices and opens permitted collection actions',
      (tester) async {
    String? search;
    var listRequests = 0;
    await http.runWithClient(() async {
      await _render(tester, const InvoicesScreen());
      expect(find.text(_studentName), findsOneWidget);
      expect(tester.getSize(find.text(_studentName)).width, greaterThan(150));
      expect(tester.widget<Text>(find.text(_invoice)).textDirection,
          TextDirection.ltr);
      await tester.enterText(find.byType(TextField).first, 'INV-REVIEW');
      await tester.pump();
      expect(listRequests, 1); // Typing makes no server request.
      await tester.tap(find.byTooltip('بحث'));
      await tester.pumpAndSettle();
      expect(search, 'INV-REVIEW');
      expect(listRequests, 2);
      await tester.tap(find.text('فتح الفاتورة'));
      await tester.pumpAndSettle();
      expect(find.text('تفاصيل الفاتورة'), findsOneWidget);
      await tester.scrollUntilVisible(find.text('تحصيل'), 200);
      await tester.ensureVisible(find.text('تحصيل'));
      expect(find.text('تحصيل'), findsOneWidget);
      expect(find.text('رفع إشعار'), findsOneWidget);
      expect(find.text('إشعار دائن'), findsNothing);
      expect(tester.takeException(), isNull);
    },
        () => _api((request) {
              if (request.url.path.endsWith('/invoices')) {
          listRequests++;
          expect(request.url.queryParameters['pagination'], 'cursor');
        }
        search = request.url.queryParameters['q'] ?? search;
            }));
  });

  testWidgets(
      'draft stays uncollectable and opens its annual edit and post actions',
      (tester) async {
    ApiClient.instance.currentUser = {
      'role': 'accountant',
      'branch_id': 1,
      'permissions': ['invoices.manage', 'notices.submit']
    };
    final api = MockClient((request) async {
      final invoice = {
        'id': 1,
        'student_name': _studentName,
        'invoice_number': _invoice,
        'state': 'draft',
        'status': 'unpaid',
        'display_state': 'draft',
        'billing_kind': 'standard',
        'academic_year': '2026-2027',
        'branch_name': 'فرع أم درمان',
        'gross_amount': '1000.05',
        'net_amount': '1000.05',
        'paid_amount': '0.00',
        'remaining': '1000.05',
        'currency_code': 'SDG',
        'print_adjustments': [
          {'kind': 'draft', 'label': 'الزي المدرسي', 'amount': '20.05'}
        ],
        'actions': {
          'post': true,
          'draft': true,
          'payment': false,
          'notice': false
        },
      };
      final response = request.url.path.endsWith('/1')
          ? invoice
          : {
              'data': [invoice]
            };
      expect(request.method, 'GET');
      return http.Response(jsonEncode(response), 200,
          headers: {'content-type': 'application/json; charset=utf-8'});
    });
    await http.runWithClient(() async {
      await _render(tester, const InvoicesScreen());
      await tester.tap(find.text('فتح الفاتورة'));
      await tester.pumpAndSettle();
      await tester.scrollUntilVisible(find.text('ترحيل المسودة'), 150);
      expect(find.text('ترحيل المسودة'), findsOneWidget);
      expect(find.text('تحصيل'), findsNothing);
      expect(find.text('رفع إشعار'), findsNothing);
      await tester.ensureVisible(find.text('تعديل البنود'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('تعديل البنود'));
      await tester.pumpAndSettle();
      expect(find.text('تعديل بنود المسودة'), findsOneWidget);
      expect(find.text('الزي المدرسي'), findsWidgets);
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
