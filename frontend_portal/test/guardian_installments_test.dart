import 'dart:convert';

import 'package:edu_erp_portal/screens/guardian_home_screen.dart';
import 'package:edu_erp_portal/widgets/guardian_invoice_card.dart';
import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

Map<String, dynamic> _invoice(
        int child, String id, Object total, Object paid, String status,
        {String currency = 'SDG'}) =>
    {
      'id': child,
      'student_id': child,
      'invoice_number': id,
      'net_amount': total,
      'paid_amount': paid,
      'status': status,
      'currency_code': currency,
    };

const _longNumber = 'INV-REVIEW-2026-0000000000000001';

Future<void> _show(WidgetTester tester, Widget home, {double scale = 1}) async {
  await tester.binding.setSurfaceSize(const Size(320, 720));
  addTearDown(() => tester.binding.setSurfaceSize(null));
  await tester.pumpWidget(MaterialApp(
    locale: const Locale('ar'),
    supportedLocales: const [Locale('ar')],
    localizationsDelegates: GlobalMaterialLocalizations.delegates,
    home: home,
    builder: (context, child) => MediaQuery(
        data: MediaQuery.of(context)
            .copyWith(textScaler: TextScaler.linear(scale)),
        child: child!),
  ));
  await tester.pumpAndSettle();
}

void main() {
  testWidgets(
      'guardian changes child, keeps tabs and opens existing Bankak dialog only for unpaid invoice',
      (tester) async {
    final overview = {
      'students': [
        {'id': 1, 'full_name': 'مريم أحمد'},
        {'id': 2, 'full_name': 'عمر أحمد'}
      ],
      'invoices': [
        _invoice(1, 'INV-2026-22', '120000.00', '45000.00', 'partial'),
        _invoice(1, 'INV-2026-23', 80000, 80000, 'paid'),
        _invoice(2, _longNumber, '42000.25', '12500.10', 'partial'),
      ],
    };
    await http.runWithClient(() async {
      await _show(tester, const GuardianHomeScreen());
      await tester.tap(find.widgetWithText(NavigationDestination, 'الرسوم'));
      await tester.pumpAndSettle();
      expect(find.text('بالجنيه السوداني (SDG)'), findsOneWidget);
      expect(find.text('75,000'), findsOneWidget);
      expect(find.text('0'), findsOneWidget);
      expect(find.text('إبلاغ عن تحويل بنكك'), findsOneWidget);
      await tester.tap(find.text('إبلاغ عن تحويل بنكك'));
      await tester.pumpAndSettle();
      expect(
          find.textContaining('إبلاغ المدرسة عن تحويل بنكك'), findsOneWidget);
      expect(
          tester
              .widgetList<TextField>(find.byType(TextField))
              .first
              .controller!
              .text,
          '75000');
      await tester.tap(find.text('إلغاء'));
      await tester.pumpAndSettle();
      await tester.tap(find.byType(DropdownButton<int>));
      await tester.pumpAndSettle();
      await tester.tap(find.text('عمر أحمد').last);
      await tester.pumpAndSettle();
      final invoiceNumber = tester.widget<Text>(find.text(_longNumber));
      expect(invoiceNumber.textDirection, TextDirection.ltr);
      expect(invoiceNumber.overflow, isNull);
      expect(find.text('29,500.15'), findsOneWidget);
      expect(find.text('INV-2026-22'), findsNothing);
      await tester.ensureVisible(find.text('إبلاغ عن تحويل بنكك'));
      await tester.tap(find.text('إبلاغ عن تحويل بنكك'));
      await tester.pumpAndSettle();
      expect(find.text('إبلاغ المدرسة عن تحويل بنكك'), findsOneWidget);
      expect(find.text(_longNumber), findsWidgets);
      expect(
          tester
              .widgetList<TextField>(find.byType(TextField))
              .first
              .controller!
              .text,
          '29500.15');
      expect(
          tester
              .widgetList<TextField>(find.byType(TextField))
              .first
              .keyboardType,
          const TextInputType.numberWithOptions(decimal: true));
      await tester.tap(find.text('إلغاء'));
      await tester.pumpAndSettle();

      expect(find.byType(NavigationDestination), findsNWidgets(4));
      expect(tester.takeException(), isNull);
    },
        () => MockClient((request) async {
              expect(request.url.path, endsWith('/portal/overview'));
              return http.Response(jsonEncode(overview), 200,
                  headers: {'content-type': 'application/json; charset=utf-8'});
            }));
  });

  testWidgets('plain Arabic still distinguishes the five transfer states',
      (tester) async {
    final overview = {
      'students': [
        {'id': 1, 'full_name': 'مريم أحمد'}
      ],
      'payment_notices': [
        {
          'status': 'approved',
          'match_confirmed': true,
          'manually_confirmed': true
        },
        {'status': 'approved', 'manually_confirmed': true},
        {'status': 'approved'},
        {'status': 'rejected'},
        {'status': 'pending'},
      ],
    };
    await http.runWithClient(() async {
      await _show(tester, const GuardianHomeScreen(), scale: 1.4);
      await tester.tap(find.widgetWithText(NavigationDestination, 'التنبيهات'));
      await tester.pumpAndSettle();
      for (final label in [
        'الدفع مؤكد ومطابق لكشف البنك',
        'الدفع مؤكد، ولم يُربط بكشف البنك بعد',
        'مقبول سابقاً، ولم تُؤكّد مطابقته مع كشف البنك',
        'لم يقبل المحاسب هذا البلاغ',
        'بانتظار مراجعة المحاسب',
      ]) {
        await tester.scrollUntilVisible(find.text(label), 180);
        expect(find.text(label), findsOneWidget);
      }
      expect(tester.takeException(), isNull);
    },
        () => MockClient((request) async {
              expect(request.method, 'GET');
              return http.Response(jsonEncode(overview), 200,
                  headers: {'content-type': 'application/json; charset=utf-8'});
            }));
  });

  testWidgets(
      'card shows per-invoice currency, keeps cents, and hides the action on paid credit notes',
      (tester) async {
    await _show(
        tester,
        Scaffold(
            body: Center(
                child: GuardianInvoiceCard(
          invoice: _invoice(1, _longNumber, '10.10', '20.20', 'paid',
              currency: 'USD'),
          showCurrency: true,
          onBankakNotice: () => fail('A paid invoice has no notice action'),
        ))),
        scale: 1.4);
    expect(find.text('فاتورة (USD)'), findsOneWidget);
    expect(find.text('10.10'), findsOneWidget);
    expect(find.text('20.20'), findsOneWidget);
    expect(find.text('0'), findsOneWidget);
    expect(find.text('إبلاغ عن تحويل بنكك'), findsNothing);
    expect(tester.takeException(), isNull);
  });
}
