import 'package:flutter/foundation.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:local_auth/local_auth.dart';

class BiometricAuthService {
  BiometricAuthService._();
  static final BiometricAuthService instance = BiometricAuthService._();

  static const _keyEmail = 'portal_bio_email';
  static const _keyPassword = 'portal_bio_password';

  final LocalAuthentication _localAuth = LocalAuthentication();
  final FlutterSecureStorage _storage = const FlutterSecureStorage();

  Future<bool> isAvailable() async {
    if (kIsWeb) return false;
    try {
      final canCheck = await _localAuth.canCheckBiometrics;
      final isSupported = await _localAuth.isDeviceSupported();
      return canCheck || isSupported;
    } catch (_) {
      return false;
    }
  }

  Future<bool> hasSavedCredentials() async {
    if (kIsWeb) return false;
    try {
      final email = await _storage.read(key: _keyEmail);
      final pass = await _storage.read(key: _keyPassword);
      return (email != null && email.isNotEmpty) && (pass != null && pass.isNotEmpty);
    } catch (_) {
      return false;
    }
  }

  Future<void> saveCredentials(String email, String password) async {
    if (kIsWeb) return;
    await _storage.write(key: _keyEmail, value: email);
    await _storage.write(key: _keyPassword, value: password);
  }

  Future<void> clearCredentials() async {
    if (kIsWeb) return;
    await _storage.delete(key: _keyEmail);
    await _storage.delete(key: _keyPassword);
  }

  Future<({String email, String password})?> authenticateAndGetCredentials() async {
    if (kIsWeb) return null;
    final ok = await _localAuth.authenticate(
      localizedReason: 'يرجى التحقق بالمقاييس الحيوية (البصمة / الوجه) لدخول البوابة',
      options: const AuthenticationOptions(
        stickyAuth: true,
        biometricOnly: false,
      ),
    );
    if (!ok) return null;

    final email = await _storage.read(key: _keyEmail);
    final password = await _storage.read(key: _keyPassword);
    if (email == null || email.isEmpty || password == null || password.isEmpty) {
      return null;
    }
    return (email: email, password: password);
  }
}
