import 'package:flutter/foundation.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:local_auth/local_auth.dart';

class BiometricAuthService {
  BiometricAuthService(
      {LocalAuthentication? auth, FlutterSecureStorage? storage})
      : _localAuth = auth ?? LocalAuthentication(),
        _storage = storage ?? const FlutterSecureStorage();

  static final BiometricAuthService instance = BiometricAuthService();

  static const _keyEmail = 'portal_bio_email';
  static const _keyPassword = 'portal_bio_password';

  final LocalAuthentication _localAuth;
  final FlutterSecureStorage _storage;

  Future<bool> isAvailable() async {
    if (kIsWeb) return false;
    try {
      // Capability or a PIN alone does not mean a fingerprint/face is enrolled.
      return (await _localAuth.getAvailableBiometrics()).isNotEmpty;
    } catch (_) {
      return false;
    }
  }

  Future<bool> hasSavedCredentials() async {
    if (kIsWeb) return false;
    try {
      return await _storage.containsKey(key: _keyEmail) &&
          await _storage.containsKey(key: _keyPassword);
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

  Future<({String email, String password})?> authenticateAndGetCredentials(
      {required String reason}) async {
    if (kIsWeb) return null;
    final ok = await _localAuth.authenticate(
      localizedReason: reason,
      options: const AuthenticationOptions(
        stickyAuth: true,
        biometricOnly: false,
      ),
    );
    if (!ok) return null;

    final email = await _storage.read(key: _keyEmail);
    final password = await _storage.read(key: _keyPassword);
    if (email == null ||
        email.isEmpty ||
        password == null ||
        password.isEmpty) {
      return null;
    }
    return (email: email, password: password);
  }
}
