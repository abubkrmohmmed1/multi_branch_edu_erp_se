import 'dart:convert';

import 'package:edu_erp_frontend/screens/bank_reconciliation_screen.dart';
import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

void main() {
  testWidgets(
    'Arabic statement import requires a calendar date and sends it as ISO',
    (tester) async {
      await tester.binding.setSurfaceSize(const Size(320, 720));
      addTearDown(() => tester.binding.setSurfaceSize(null));
      final imports = <Map<String, dynamic>>[];
      final client = MockClient((request) async {
        if (request.method == 'POST') {
          expect(
            request.url.path.endsWith('/bank-reconciliations/import'),
            isTrue,
          );
          imports.add(jsonDecode(request.body) as Map<String, dynamic>);
          return http.Response('{"message":"ok"}', 200);
        }
        return http.Response(
          '{"data":[],"summary":{},"pending_payments":[]}',
          200,
        );
      });

      await http.runWithClient(() async {
        await tester.pumpWidget(
          const MaterialApp(
            locale: Locale('ar'),
            supportedLocales: [Locale('ar'), Locale('en')],
            localizationsDelegates: GlobalMaterialLocalizations.delegates,
            home: BankReconciliationScreen(branchId: 7),
          ),
        );
        await tester.pumpAndSettle();
        await tester.tap(find.byType(FloatingActionButton));
        await tester.pumpAndSettle();
        final importButton = find.widgetWithText(
          FilledButton,
          'استيراد للمراجعة',
        );
        final pickerButton = find.byKey(const Key('bank-statement-date'));
        expect(tester.widget<FilledButton>(importButton).onPressed, isNull);
        expect(find.byType(TextField), findsNWidgets(5));

        Future<void> openCalendar() async {
          await tester.ensureVisible(pickerButton);
          await tester.tap(pickerButton);
          await tester.pumpAndSettle();
          final calendar = find.byType(DatePickerDialog);
          expect(calendar, findsOneWidget);
          expect(
            tester.widget<DatePickerDialog>(calendar).initialEntryMode,
            DatePickerEntryMode.calendarOnly,
          );
          expect(
            find.descendant(of: calendar, matching: find.byType(TextField)),
            findsNothing,
          );
        }

        await openCalendar();
        var calendar = find.byType(DatePickerDialog);
        var localizations = MaterialLocalizations.of(tester.element(calendar));
        await tester.tap(
          find.descendant(
            of: calendar,
            matching: find.text(localizations.cancelButtonLabel),
          ),
        );
        await tester.pumpAndSettle();
        expect(tester.widget<FilledButton>(importButton).onPressed, isNull);
        expect(imports, isEmpty);

        await openCalendar();
        calendar = find.byType(DatePickerDialog);
        localizations = MaterialLocalizations.of(tester.element(calendar));
        final initial = tester.widget<DatePickerDialog>(calendar).initialDate!;
        await tester.tap(
          find.descendant(
            of: calendar,
            matching: find.text(localizations.formatDecimal(15)),
          ),
        );
        await tester.pumpAndSettle();
        await tester.tap(
          find.descendant(
            of: calendar,
            matching: find.text(localizations.okButtonLabel),
          ),
        );
        await tester.pumpAndSettle();
        final iso = DateTime(
          initial.year,
          initial.month,
          15,
        ).toIso8601String().split('T').first;
        expect(find.textContaining(iso), findsOneWidget);
        expect(tester.widget<FilledButton>(importButton).onPressed, isNotNull);

        final fields = find.byType(TextField);
        for (final (index, value) in [
          (1, '2222'),
          (2, '001234'),
          (3, '100.50'),
          (4, 'sdg'),
        ]) {
          await tester.ensureVisible(fields.at(index));
          await tester.enterText(fields.at(index), value);
        }
        await tester.ensureVisible(importButton);
        await tester.tap(importButton);
        await tester.pumpAndSettle();
        expect(imports, [
          {
            'branch_id': 7,
            'bank_name': 'بنك الخرطوم - بنكك',
            'bank_account_ref': '2222',
            'currency_code': 'SDG',
            'entries': [
              {
                'reference_no': '001234',
                'amount': '100.50',
                'transaction_date': iso,
              },
            ],
          },
        ]);
        expect(tester.takeException(), isNull);
      }, () => client);
    },
  );
}
