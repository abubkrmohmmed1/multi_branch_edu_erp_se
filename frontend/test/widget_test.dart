import 'dart:ui';
import 'package:flutter_test/flutter_test.dart';
import 'package:edu_erp_frontend/main.dart';

void main() {
  testWidgets('LoginScreen renders without overflow on tight Chrome/mobile viewport',
      (WidgetTester tester) async {
    await tester.binding.setSurfaceSize(const Size(384, 374));
    addTearDown(() => tester.binding.setSurfaceSize(null));

    await tester.pumpWidget(const MadarErpApp());
    await tester.pumpAndSettle();

    expect(find.text('مدار الأفرع'), findsOneWidget);
    expect(find.text('دخول للنظام'), findsOneWidget);
  });

  testWidgets('LoginScreen renders cleanly on desktop viewport', (WidgetTester tester) async {
    await tester.binding.setSurfaceSize(const Size(1280, 800));
    addTearDown(() => tester.binding.setSurfaceSize(null));

    await tester.pumpWidget(const MadarErpApp());
    await tester.pumpAndSettle();

    expect(find.text('مدار الأفرع'), findsOneWidget);
  });
}
