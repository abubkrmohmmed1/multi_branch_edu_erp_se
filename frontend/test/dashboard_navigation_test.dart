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
}
