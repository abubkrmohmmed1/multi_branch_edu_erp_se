import 'package:edu_erp_portal/main.dart';
import 'package:edu_erp_portal/widgets/interactive_visual_widget.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_ui/madar_ui.dart';

void main() {
  testWidgets('saved dark mode applies to an ordinary route and dialog',
      (tester) async {
    final old = portalUiPreferences.mode;
    addTearDown(() => portalUiPreferences.mode = old);
    portalUiPreferences.mode = ThemeMode.dark;
    await tester.pumpWidget(const MadarPortalApp());
    await tester.pumpAndSettle();
    final nav = tester.state<NavigatorState>(find.byType(Navigator));
    nav.push(MaterialPageRoute<void>(
        builder: (context) => Scaffold(
            body: Builder(
                builder: (context) => TextButton(
                      child: Text('route ${Theme.of(context).brightness.name}'),
                      onPressed: () => showDialog<void>(
                          context: context,
                          builder: (context) => AlertDialog(
                              content: Text(
                                  'dialog ${Theme.of(context).brightness.name}'))),
                    )))));
    await tester.pumpAndSettle();
    await tester.tap(find.text('route dark'));
    await tester.pumpAndSettle();
    expect(find.text('dialog dark'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('lesson diagram uses readable light and dark surfaces',
      (tester) async {
    const diagram = InteractiveVisualWidget(
        kind: 'interactive_json',
        titleAr: 'دورة الماء',
        payload: {
          'scene_type': 'step_flow',
          'nodes': [
            {'title_ar': 'التبخر', 'detail_ar': 'تسخن الشمس الماء.'}
          ],
        });
    for (final dark in [false, true]) {
      await tester.pumpWidget(MaterialApp(
          theme: dark ? reviewDarkTheme : ThemeData.light(),
          home: const Scaffold(body: diagram)));
      await tester.pumpAndSettle();
      final label = tester.widget<Text>(find.text('دورة الماء'));
      expect(label.style!.color!.computeLuminance(),
          dark ? greaterThan(0.55) : lessThan(0.2));
    }
    await tester.tap(find.text('التبخر'));
    await tester.pumpAndSettle();
    expect(find.text('تسخن الشمس الماء.'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });
}
