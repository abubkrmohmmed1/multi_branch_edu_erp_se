import 'package:edu_erp_portal/screens/portal_login_screen.dart';
import 'package:edu_erp_portal/services/biometric_auth_service.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:local_auth/local_auth.dart';

class _FakeAuth extends LocalAuthentication {
  _FakeAuth({this.enrolled = true, this.approved = false, this.fail = false});
  final bool enrolled, approved, fail;
  int requests = 0;

  @override
  Future<List<BiometricType>> getAvailableBiometrics() async =>
      enrolled ? [BiometricType.fingerprint] : [];

  @override
  Future<bool> authenticate({
    required String localizedReason,
    Iterable<dynamic> authMessages = const [],
    AuthenticationOptions options = const AuthenticationOptions(),
  }) async {
    requests++;
    if (fail) throw PlatformException(code: 'notAvailable');
    return approved;
  }
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  test('no enrolled fingerprint means no biometric entry', () async {
    final service = BiometricAuthService(auth: _FakeAuth(enrolled: false));
    expect(await service.isAvailable(), isFalse);
  });

  test('returns saved credentials only after successful device authentication',
      () async {
    FlutterSecureStorage.setMockInitialValues({});
    final invalid = BiometricAuthService(auth: _FakeAuth());
    await invalid.saveCredentials('sample@example.invalid', 'synthetic-only');
    expect(await invalid.hasSavedCredentials(), isTrue);
    expect(await invalid.authenticateAndGetCredentials(reason: 'Test'), isNull);
    final valid = BiometricAuthService(auth: _FakeAuth(approved: true));
    expect(await valid.authenticateAndGetCredentials(reason: 'Test'),
        (email: 'sample@example.invalid', password: 'synthetic-only'));
    await valid.clearCredentials();
    expect(await valid.hasSavedCredentials(), isFalse);
  });

  testWidgets('keeps password sign-in available after a native prompt error',
      (tester) async {
    FlutterSecureStorage.setMockInitialValues({
      'portal_bio_email': 'sample@example.invalid',
      'portal_bio_password': 'synthetic-only',
    });
    final auth = _FakeAuth(fail: true);
    await tester.pumpWidget(MaterialApp(
      locale: const Locale('ar'),
      supportedLocales: const [Locale('ar'), Locale('en')],
      localizationsDelegates: GlobalMaterialLocalizations.delegates,
      home: PortalLoginScreen(biometricAuth: BiometricAuthService(auth: auth)),
    ));
    await tester.pumpAndSettle();
    await tester.tap(find.byIcon(Icons.fingerprint));
    await tester.pumpAndSettle();
    expect(auth.requests, 1);
    expect(find.textContaining('أو استخدم كلمة المرور'), findsOneWidget);
    expect(
        tester.widget<FilledButton>(find.byType(FilledButton).first).onPressed,
        isNotNull);
    expect(tester.takeException(), isNull);
  });
}
