import 'package:edu_erp_portal/widgets/published_results_panel.dart';
import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  testWidgets(
      'group published grades by round, retain explicit absence and zero',
      (tester) async {
    const base = {
      'period': 'الفترة الأولى',
      'school_year': '2026-2027',
      'branch': 'الفرع الرئيسي',
      'max_score': '50'
    };
    await tester.pumpWidget(const MaterialApp(
        locale: Locale('ar'),
        supportedLocales: [Locale('ar')],
        localizationsDelegates: GlobalMaterialLocalizations.delegates,
        home: Scaffold(
            body: SingleChildScrollView(
                child: PublishedResultsPanel(rows: [
          {
            ...base,
            'round': 'دورة ديسمبر',
            'round_id': 1,
            'subject': 'الرياضيات',
            'exam_title': 'امتحان الرياضيات',
            'status': 'scored',
            'score': '0'
          },
          {
            ...base,
            'round': 'دورة ديسمبر',
            'round_id': 1,
            'subject': 'الفيزياء',
            'exam_title': 'امتحان الفيزياء',
            'status': 'absent',
            'score': null
          },
          {
            ...base,
            'round': 'دورة المتابعة',
            'round_id': 2,
            'subject': 'الرياضيات',
            'exam_title': 'متابعة الرياضيات',
            'status': 'scored',
            'score': '12.5'
          },
        ])))));
    await tester.pumpAndSettle();
    expect(find.text('دورة ديسمبر'), findsOneWidget);
    expect(find.text('دورة المتابعة'), findsOneWidget);
    expect(find.text('غائب'), findsOneWidget);
    expect(find.textContaining('0 / 50'), findsOneWidget);
    expect(find.textContaining('null'), findsNothing);
  });
}
