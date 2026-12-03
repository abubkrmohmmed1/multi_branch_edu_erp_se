import 'dart:ui';
import 'package:flutter_test/flutter_test.dart';
import 'package:edu_erp_portal/main.dart';

void main() {
  testWidgets('PortalLoginScreen renders without overflow on tight Chrome/mobile viewport',
      (WidgetTester tester) async {
    await tester.binding.setSurfaceSize(const Size(384, 374));
    addTearDown(() => tester.binding.setSurfaceSize(null));

    await tester.pumpWidget(const MadarPortalApp());
    await tester.pumpAndSettle();

    expect(find.text('بوابة الأسرة والطالب'), findsOneWidget);
    expect(find.text('دخول للبوابة'), findsOneWidget);
  });

  testWidgets('PortalLoginScreen renders cleanly on desktop viewport', (WidgetTester tester) async {
    await tester.binding.setSurfaceSize(const Size(1280, 800));
    addTearDown(() => tester.binding.setSurfaceSize(null));

    await tester.pumpWidget(const MadarPortalApp());
    await tester.pumpAndSettle();

    expect(find.text('بوابة الأسرة والطالب'), findsOneWidget);
  });
}
