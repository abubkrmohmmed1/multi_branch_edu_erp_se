import 'dart:async';
import 'dart:convert';

import 'package:edu_erp_frontend/screens/admissions_screen.dart';
import 'package:edu_erp_frontend/services/api_client.dart';
import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

const grade = 'الصف الثالث الثانوي';
const parent = 'أحمد علي محمد الهادي';
const branches = [
  {'id': 1, 'name': 'فرع أم درمان'},
  {'id': 2, 'name': 'فرع الخرطوم'},
];

http.Response jsonResponse(Object value, [int status = 200]) => http.Response(
      jsonEncode(value),
      status,
      headers: {'content-type': 'application/json; charset=utf-8'},
    );

Map<String, dynamic> payload(http.Request r) =>
    jsonDecode(r.body) as Map<String, dynamic>;

Future<void> render(WidgetTester t,
    {double width = 390, double scale = 1}) async {
  await t.binding.setSurfaceSize(Size(width, 820));
  addTearDown(() => t.binding.setSurfaceSize(null));
  await t.pumpWidget(MaterialApp(
    debugShowCheckedModeBanner: false,
    theme: ThemeData(
      colorScheme: const ColorScheme.light(
        primary: Color(0xFF1B4332),
        surface: Color(0xFFFAF7F0),
        secondaryContainer: Color(0xFFF6EFE0),
      ),
      appBarTheme: const AppBarTheme(
          backgroundColor: Color(0xFF1B4332), foregroundColor: Colors.white),
      inputDecorationTheme:
          const InputDecorationTheme(border: OutlineInputBorder()),
    ),
    locale: const Locale('ar'),
    supportedLocales: const [Locale('ar')],
    localizationsDelegates: GlobalMaterialLocalizations.delegates,
    builder: (context, child) => MediaQuery(
      data:
          MediaQuery.of(context).copyWith(textScaler: TextScaler.linear(scale)),
      child: child!,
    ),
    home: const AdmissionsScreen(branchId: 1, branches: branches),
  ));
  await t.pumpAndSettle();
}

Future<void> reveal(WidgetTester t, Finder f) async {
  await t.ensureVisible(f);
  await t.pumpAndSettle();
}

Future<void> tap(WidgetTester t, Finder f) async {
  await reveal(t, f);
  await t.tap(f);
  await t.pumpAndSettle();
}

Future<void> type(WidgetTester t, Finder f, String value) async {
  await reveal(t, f);
  await t.enterText(f, value);
  await t.pumpAndSettle();
}

Finder key(String value) => find.byKey(ValueKey(value));

Future<void> delayedLookup(WidgetTester t) async {
  await t.pump(const Duration(milliseconds: 400));
  await t.pumpAndSettle();
}

void main() {
  setUp(() => ApiClient.instance.currentUser = {
        'role': 'admissions',
        'permissions': ['students.admit']
      });
  tearDown(() => ApiClient.instance.currentUser = null);

  testWidgets(
      'separate parent selection stays masked, shows siblings, and submits exact reason and confirmed phone',
      (t) async {
    final requests = <(String, Map<String, dynamic>)>[];
    final client = MockClient((r) async {
      final path = r.url.path.split('/').last;
      if (path == 'grades') {
        return jsonResponse({
          'data': [grade]
        });
      }
      requests.add((path, payload(r)));
      return switch (path) {
        'guardian-search' => jsonResponse({
            'data': [
              {
                'name': parent,
                'reason': 'partial_phone',
                'phone_end': '678',
                'identity_end': '321',
                'token': 'opaque-parent-token',
                'phone': '249912345678',
                'national_id': '20000000321'
              },
              {
                'name': 'سجل يحتاج مراجعة',
                'reason': 'identity_review',
                'token': null
              },
            ]
          }),
        'sibling-preview' =>
          jsonResponse({'has_siblings': true, 'name': 'أخ لا ينبغي عرضه'}),
        'students' => jsonResponse({
            'student_id': 7,
            'academic_code': 'STU-DEMO-007',
            'has_siblings': true,
            'created': true
          }, 201),
        _ => throw StateError('Unexpected request $path'),
      };
    });
    await http.runWithClient(() async {
      await render(t);
      expect(find.text('الأب'), findsOneWidget);
      expect(find.text('الأم'), findsOneWidget);
      expect(find.text('لا يوجد'), findsNWidgets(2));
      expect(find.text('تسجيل جديد'), findsNWidgets(2));
      await reveal(t, key('mother-search'));
      await type(t, key('student-name'), 'سامر عبدالله محمد علي');
      await tap(t, find.byKey(const ValueKey('grades-1-1')));
      await tap(t, find.text(grade).last);
      await type(t, key('father-search'), 'احمدعلى');
      expect(requests, isEmpty);
      await delayedLookup(t);
      expect(requests.single.$2, {
        'branch_id': 1,
        'kind': 'name',
        'query': 'احمدعلى',
        'country': 'SD'
      });
      expect(find.text('هاتف ينتهي بـ 678'), findsOneWidget);
      expect(find.text('هوية تنتهي بـ 321'), findsOneWidget);
      expect(find.textContaining('249912345678'), findsNothing);
      expect(find.textContaining('20000000321'), findsNothing);
      final disabled = find.ancestor(
          of: find.text('سجل يحتاج مراجعة'),
          matching: find.byType(OutlinedButton));
      expect(t.widget<OutlinedButton>(disabled).onPressed, isNull);
      await reveal(t, key('father-search'));
      await tap(t, find.text(parent));
      expect(requests.last.$2, {
        'branch_id': 1,
        'relationship': 'father',
        'token': 'opaque-parent-token'
      });
      expect(find.text('يوجد إخوة مسجلون في المؤسسة.'), findsOneWidget);
      expect(find.text('أخ لا ينبغي عرضه'), findsNothing);
      await tap(t, find.text('الرقم ناقص، تأكيد الرقم الكامل'));
      final phone = find.widgetWithText(TextFormField, 'الرقم الكامل');
      await type(t, phone, '+249912345678');
      await tap(t, find.text('لا يوجد'));
      expect(find.text('حيتسجل إن البيانات ما متوفرة، مع السبب'), findsNothing);
      await tap(t, key('mother-reason'));
      for (final option in ['متوفي', 'منفصلين', 'أخرى']) {
        expect(find.text(option), findsOneWidget);
      }
      await tap(t, find.text('متوفي'));
      expect(find.widgetWithText(TextFormField, 'اكتب السبب'), findsNothing);
      await tap(t, key('mother-reason'));
      await tap(t, find.text('أخرى'));
      final reason = find.widgetWithText(TextFormField, 'اكتب السبب');
      await tap(t, find.text('تسجيل الطالب'));
      expect(requests.where((r) => r.$1 == 'students'), isEmpty);
      await type(t, reason, 'ما متوفرة وقت التسجيل');
      await reveal(t, find.text('يوجد إخوة مسجلون في المؤسسة.'));
      await tap(t, find.text('تسجيل الطالب'));
      final submitted = requests.last.$2;
      expect(
          submitted['request_key'],
          matches(RegExp(
              r'^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$')));
      expect(submitted['parents'], {
        'father': {
          'mode': 'existing',
          'token': 'opaque-parent-token',
          'complete_phone': true,
          'phone': '+249912345678'
        },
        'mother': {
          'mode': 'unavailable',
          'reason_choice': 'other',
          'reason': 'ما متوفرة وقت التسجيل'
        },
      });
      expect(submitted, isNot(contains('guardian_national_id')));
      expect(submitted, isNot(contains('create_portal_accounts')));
      expect(find.text('تم تسجيل الطالب.'), findsOneWidget);
      expect(find.text('STU-DEMO-007'), findsOneWidget);
      await reveal(t, find.text('تم تسجيل الطالب.'));
      expect(t.takeException(), isNull);
    }, () => client);
  });

  testWidgets(
      'a stale response does not cross branches, and an uncertain save retries with the same request',
      (t) async {
    ApiClient.instance.currentUser = {
      'role': 'super_admin',
      'permissions': ['students.admit']
    };
    final old = Completer<http.Response>();
    final submissions = <Map<String, dynamic>>[];
    final client = MockClient((r) async {
      final path = r.url.path.split('/').last;
      if (path == 'grades') {
        return jsonResponse({
          'data': [grade]
        });
      }
      if (path == 'guardian-search') return old.future;
      if (path == 'students') {
        submissions.add(payload(r));
        if (submissions.length == 1) {
          return jsonResponse({'message': 'temporary'}, 502);
        }
        return jsonResponse({
          'student_id': 71,
          'academic_code': 'STU-DEMO-071',
          'has_siblings': false,
          'created': false
        });
      }
      throw StateError('Unexpected request $path');
    });
    await http.runWithClient(() async {
      await render(t, width: 320, scale: 1.4);
      await type(t, key('father-search'), 'البحث القديم');
      await delayedLookup(t);
      await tap(t, find.text('فرع أم درمان'));
      await tap(t, find.text('فرع الخرطوم').last);
      old.complete(jsonResponse({
        'data': [
          {'name': 'نتيجة قديمة', 'token': 'old', 'reason': 'name_prefix'}
        ]
      }));
      await t.pumpAndSettle();
      expect(find.text('نتيجة قديمة'), findsNothing);
      await type(t, key('student-name'), 'مريم عبدالله محمد علي');
      await tap(t, key('grades-2-2'));
      await tap(t, find.text(grade).last);
      await tap(t, find.text('تسجيل جديد').first);
      await type(t, find.widgetWithText(TextFormField, 'الاسم الكامل'),
          'عبدالله علي محمد');
      await tap(t, find.text('لا يوجد'));
      expect(find.text('حيتسجل إن البيانات ما متوفرة، مع السبب'), findsNothing);
      await tap(t, key('mother-reason'));
      await tap(t, find.text('منفصلين'));
      await tap(t, find.text('تسجيل الطالب'));
      expect(t.widget<TextFormField>(key('student-name')).enabled, isFalse);
      expect(submissions.single['branch_id'], 2);
      expect(submissions.single['parents'], {
        'father': {'mode': 'new', 'country': 'SD', 'name': 'عبدالله علي محمد'},
        'mother': {'mode': 'unavailable', 'reason_choice': 'separated'},
      });
      await tap(t, find.text('إعادة محاولة الحفظ'));
      expect(submissions, hasLength(2));
      expect(submissions[0], submissions[1]);
      expect(find.text('الطالب مسجّل بالفعل.'), findsOneWidget);
      expect(t.takeException(), isNull);
    }, () => client);
  });
}
