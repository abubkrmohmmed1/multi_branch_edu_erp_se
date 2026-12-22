import 'dart:convert';

import 'package:edu_erp_frontend/screens/dashboard_screen.dart';
import 'package:edu_erp_frontend/screens/invoices_screen.dart';
import 'package:edu_erp_frontend/services/api_client.dart';
import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

const _branchName = 'فرع أم درمان';
const _otherBranch = 'فرع بحري';
const _finance = 'المالية والأقساط';
const _academic = 'الشؤون الأكاديمية';
const _invoices = 'الفواتير والأقساط';

Future<void> _showDashboard(WidgetTester tester, {double scale = 1}) async {
  await tester.binding.setSurfaceSize(const Size(320, 680));
  addTearDown(() => tester.binding.setSurfaceSize(null));
  await tester.pumpWidget(MaterialApp(
    locale: const Locale('ar'),
    supportedLocales: const [Locale('ar')],
    localizationsDelegates: GlobalMaterialLocalizations.delegates,
    home: const DashboardScreen(),
    builder: (context, child) => MediaQuery(
      data:
          MediaQuery.of(context).copyWith(textScaler: TextScaler.linear(scale)),
      child: child!,
    ),
  ));
  await tester.pumpAndSettle();
}

http.Response _jsonResponse(Map<String, dynamic> data) =>
    http.Response.bytes(utf8.encode(jsonEncode(data)), 200,
        headers: {'content-type': 'application/json; charset=utf-8'});

void main() {
  final api = ApiClient.instance;
  setUp(() => api.institution = {'name': 'مدرسة الاختبار'});
  tearDown(() {
    api.currentUser = null;
    api.institution = null;
  });

  testWidgets(
      'locked staff: no selector, no unauthorized services and section back works',
      (tester) async {
    api.currentUser = {
      'branch_id': 4,
      'branch_name': _branchName,
      'permissions': ['invoices.view'],
    };
    await _showDashboard(tester, scale: 1.4);
    expect(Directionality.of(tester.element(find.text(_finance))),
        TextDirection.rtl);
    expect(find.byType(DropdownButton<int>), findsNothing);
    expect(find.text(_finance), findsOneWidget);
    expect(find.text(_academic), findsNothing);
    expect(find.text(_invoices), findsNothing);
    expect(find.text('مدرسة الاختبار'), findsOneWidget);
    await tester.tap(find.text(_finance));
    await tester.pumpAndSettle();
    expect(find.text(_branchName), findsOneWidget);
    expect(find.text(_invoices), findsOneWidget);
    expect(find.text('المطابقة البنكية'), findsNothing);
    await tester.tap(find.byType(BackButton));
    await tester.pumpAndSettle();
    expect(find.text('رئيسية الموظفين'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets(
      'super admin changes scope, section forwards that scope to invoice route',
      (tester) async {
    api.currentUser = {
      'role': 'super_admin',
      'branch_id': 4,
      'permissions': ['branches.view', 'invoices.view', 'reports.view'],
    };
    final requested = <Uri>[];
    await http.runWithClient(() async {
      await _showDashboard(tester);
      await tester.tap(find.byType(DropdownButton<int>));
      await tester.pumpAndSettle();
      await tester.tap(find.text(_otherBranch).last);
      await tester.pumpAndSettle();
      await tester.tap(find.text(_finance));
      await tester.pumpAndSettle();
      expect(find.text(_otherBranch), findsOneWidget);
      expect(find.byType(DropdownButton<int>), findsNothing);
      expect(find.text('التقارير لأصحاب الشأن'), findsOneWidget);
      await tester.tap(find.text(_invoices));
      await tester.pumpAndSettle();
      expect(
          tester.widget<InvoicesScreen>(find.byType(InvoicesScreen)).branchId,
          5);
      expect(
          requested.any((uri) =>
              uri.path.endsWith('/invoices') &&
              uri.queryParameters['branch_id'] == '5'),
          isTrue);
      expect(tester.takeException(), isNull);
    },
        () => MockClient((request) async {
              requested.add(request.url);
              return http.Response(
                  jsonEncode({
                    'data': request.url.path.endsWith('/branches')
                        ? [
                            {
                              'id': 4,
                              'name': _branchName,
                              'currency_code': 'SDG'
                            },
                            {
                              'id': 5,
                              'name': _otherBranch,
                              'currency_code': 'SDG'
                            },
                          ]
                        : []
                  }),
                  200,
                  headers: {'content-type': 'application/json; charset=utf-8'});
            }));
  });

  testWidgets('reports-only role can reach existing reports and audit tools',
      (tester) async {
    api.currentUser = {
      'permissions': ['reports.view']
    };
    await _showDashboard(tester);
    expect(find.text(_academic), findsNothing);
    await tester.tap(find.text(_finance));
    await tester.pumpAndSettle();
    expect(find.text('التقارير لأصحاب الشأن'), findsOneWidget);
    expect(find.text('سجل المراجعة والتدقيق'), findsOneWidget);
    expect(find.text(_invoices), findsNothing);
    expect(tester.takeException(), isNull);
  });

  testWidgets(
      'opening academic setup from all branches requires an explicit branch',
      (tester) async {
    api.currentUser = {
      'role': 'super_admin',
      'permissions': ['branches.view', 'setup.manage']
    };
    final setupRequests = <Uri>[];
    await http.runWithClient(() async {
      await _showDashboard(tester);
      await tester.tap(find.text(_academic));
      await tester.pumpAndSettle();
      await tester.tap(find.text('الإعداد الأكاديمي'));
      await tester.pumpAndSettle();
      expect(find.text('اختار فرع للمهمة'), findsOneWidget);
      expect(setupRequests, isEmpty);
      await tester.tap(find.text(_otherBranch));
      await tester.pumpAndSettle();
      expect(setupRequests.single.queryParameters['branch_id'], '5');
      expect(find.text('خطوات الإعداد'), findsOneWidget);
      expect(tester.takeException(), isNull);
    },
        () => MockClient((request) async {
              final branches = [
                {'id': 4, 'name': _branchName},
                {'id': 5, 'name': _otherBranch}
              ];
              if (request.url.path.endsWith('/branches')) {
                return _jsonResponse({'data': branches});
              }
              setupRequests.add(request.url);
              return _jsonResponse({
                'branch': 5,
                'branches': branches,
                'access': {'settings': true}
              });
            }));
  });

  testWidgets(
      'student transfer has no POST until both destination and confirmation are explicit',
      (tester) async {
    api.currentUser = {
      'role': 'branch_director',
      'branch_id': 4,
      'branch_name': _branchName,
      'permissions': ['branches.view', 'students.view', 'students.transfer']
    };
    final posts = <Map<String, dynamic>>[];
    final student = {
      'id': 8,
      'full_name': 'طالب تجريبي',
      'academic_code': 'STU-080',
      'branch_id': 4,
      'branch_name': _branchName,
      'grade_level': 'الأول',
      'sibling_discount_percent': 0
    };
    await http.runWithClient(() async {
      await _showDashboard(tester);
      await tester.tap(find.text(_academic));
      await tester.pumpAndSettle();
      await tester.tap(find.text('القبول والقيد'));
      await tester.pumpAndSettle();
      await tester.tap(find.byTooltip('نقل الطالب لفرع آخر'));
      await tester.pumpAndSettle();
      expect(posts, isEmpty);
      expect(
          tester
              .widget<FilledButton>(
                  find.widgetWithText(FilledButton, 'مراجعة النقل'))
              .onPressed,
          isNull);
      await tester.tap(find.byType(DropdownButtonFormField<int>));
      await tester.pumpAndSettle();
      await tester.tap(find.text('فرع القاهرة').last);
      await tester.pumpAndSettle();
      await tester.tap(find.text('مراجعة النقل'));
      await tester.pumpAndSettle();
      expect(find.text('من: $_branchName'), findsOneWidget);
      expect(find.text('إلى: فرع القاهرة'), findsOneWidget);
      expect(posts, isEmpty);
      await tester.tap(find.text('تأكيد النقل'));
      await tester.pumpAndSettle();
      expect(posts.single,
          {'target_branch_id': 8, 'expected_source_branch_id': 4});
      expect(find.text('تم نقل الطالب إلى فرع القاهرة بنجاح.'), findsOneWidget);
      expect(tester.takeException(), isNull);
    },
        () => MockClient((request) async {
              final route = request.url.path.split('/').last;
              switch (route) {
                case 'branches':
                  return _jsonResponse({
                    'data': [
                      {'id': 4, 'name': _branchName}
                    ]
                  });
                case 'students':
                  return _jsonResponse({
                    'data': [student]
                  });
                case 'transfer-destinations':
                  return _jsonResponse({
                    'student_id': 8,
                    'source': {'id': 4, 'name': _branchName},
                    'full_name': student['full_name'],
                    'academic_code': student['academic_code'],
                    'requires_enrollment': false,
                    'destinations': [
                      {'id': 5, 'name': _otherBranch},
                      {'id': 8, 'name': 'فرع القاهرة'}
                    ]
                  });
                case 'transfer':
                  expect(request.method, 'POST');
                  posts.add(jsonDecode(request.body) as Map<String, dynamic>);
                  return http.Response('{}', 200);
                default:
                  fail('Unexpected API route $route');
              }
            }));
  });
}
