import 'package:flutter/material.dart';
import '../services/api_client.dart';
import '../services/biometric_auth_service.dart';
import '../theme/app_theme.dart';
import '../widgets/change_password_dialog.dart';
import '../widgets/institution_logo.dart';
import 'dashboard_screen.dart';

class LoginScreen extends StatefulWidget {
  const LoginScreen({super.key});

  @override
  State<LoginScreen> createState() => _LoginScreenState();
}

class _LoginScreenState extends State<LoginScreen> {
  final _emailCtrl = TextEditingController();
  final _passwordCtrl = TextEditingController();
  bool _loading = false;
  String? _error;
  String _institutionName = 'مدار الأفرع';
  String? _logoUrl;
  bool _biometricsAvailable = false;
  bool _hasSavedBiometrics = false;
  bool _rememberBiometrics = false;

  @override
  void initState() {
    super.initState();
    _loadBranding();
    _initBiometrics();
  }

  Future<void> _initBiometrics() async {
    final avail = await BiometricAuthService.instance.isAvailable();
    final saved = avail ? await BiometricAuthService.instance.hasSavedCredentials() : false;
    if (mounted) {
      setState(() {
        _biometricsAvailable = avail;
        _hasSavedBiometrics = saved;
        _rememberBiometrics = saved;
      });
    }
  }

  Future<void> _loadBranding() async {
    final cached = ApiClient.instance.institution;
    if (cached != null && mounted) {
      setState(() {
        final n = cached['name']?.toString().trim();
        if (n != null && n.isNotEmpty) _institutionName = n;
        _logoUrl = cached['logo_url']?.toString();
      });
    }
    final data = await ApiClient.instance.fetchBranding();
    if (data != null && mounted) {
      setState(() {
        final n = data['institution_name']?.toString().trim();
        if (n != null && n.isNotEmpty) _institutionName = n;
        _logoUrl = data['logo_url']?.toString();
      });
    }
  }

  @override
  void dispose() {
    _emailCtrl.dispose();
    _passwordCtrl.dispose();
    super.dispose();
  }

  Future<void> _submit([String? overrideEmail, String? overridePassword]) async {
    final email = (overrideEmail ?? _emailCtrl.text).trim();
    final password = overridePassword ?? _passwordCtrl.text;
    if (email.isEmpty || password.isEmpty) {
      setState(() => _error = 'يرجى إدخال البريد الإلكتروني وكلمة المرور.');
      return;
    }

    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final data = await ApiClient.instance.login(email, password);
      final role = data['user']?['role']?.toString() ?? '';
      if (role == 'guardian' || role == 'student') {
        ApiClient.instance.logout();
        if (!mounted) return;
        setState(() {
          _error = 'هذا التطبيق مخصص للإدارة والمعلمين والموظفين. يرجى استخدام تطبيق بوابة أولياء الأمور والطلاب.';
        });
        return;
      }
      if (_biometricsAvailable) {
        if (_rememberBiometrics) {
          await BiometricAuthService.instance.saveCredentials(email, password);
        } else if (overrideEmail == null) {
          await BiometricAuthService.instance.clearCredentials();
        }
      }

      if (data['user']?['must_change_password'] == true) {
        if (!mounted) return;
        final changed = await showChangePasswordDialog(context, forced: true);
        if (!changed) {
          ApiClient.instance.logout();
          if (mounted) {
            setState(() => _error = 'يجب تعيين كلمة مرور جديدة عند أول استخدام قبل الدخول للنظام.');
          }
          return;
        }
      }

      if (!mounted) return;
      Navigator.of(context).pushReplacement(
        MaterialPageRoute(builder: (_) => const DashboardScreen()),
      );
    } catch (e) {
      if (!mounted) return;
      setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      body: SafeArea(
        child: Center(
          child: SingleChildScrollView(
            padding: const EdgeInsets.all(24),
            child: ConstrainedBox(
              constraints: const BoxConstraints(maxWidth: 460),
              child: Card(
                child: Padding(
                  padding: const EdgeInsets.all(24),
                  child: Column(
                    mainAxisSize: MainAxisSize.min,
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      Row(
                        children: [
                          InstitutionLogo(logoUrl: _logoUrl, size: 48),
                          const SizedBox(width: 12),
                          Expanded(
                            child: Text(_institutionName, style: Theme.of(context).textTheme.headlineMedium),
                          ),
                        ],
                      ),
                      const SizedBox(height: 8),
                      const Text('بوابة الإدارة والكادر التعليمي والمالي'),
                      const SizedBox(height: 20),
                      TextField(
                        controller: _emailCtrl,
                        keyboardType: TextInputType.emailAddress,
                        decoration: const InputDecoration(labelText: 'البريد الإلكتروني'),
                      ),
                      const SizedBox(height: 12),
                      TextField(
                        controller: _passwordCtrl,
                        obscureText: true,
                        decoration: const InputDecoration(labelText: 'كلمة المرور'),
                        onSubmitted: (_) => _submit(),
                      ),
                      if (_biometricsAvailable)
                        CheckboxListTile(
                          contentPadding: EdgeInsets.zero,
                          dense: true,
                          value: _rememberBiometrics,
                          onChanged: _loading ? null : (v) => setState(() => _rememberBiometrics = v ?? false),
                          title: const Text('تفعيل الدخول بالمقاييس الحيوية (البصمة / الوجه)', style: TextStyle(fontSize: 13)),
                        ),
                      if (_error != null) ...[
                        const SizedBox(height: 12),
                        Text(_error!, style: const TextStyle(color: AppTheme.error, fontSize: 13)),
                      ],
                      const SizedBox(height: 20),
                      FilledButton(
                        onPressed: _loading ? null : () => _submit(),
                        style: FilledButton.styleFrom(padding: const EdgeInsets.symmetric(vertical: 14)),
                        child: _loading
                            ? const SizedBox(
                                height: 18,
                                width: 18,
                                child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white),
                              )
                            : const Text('دخول للنظام'),
                      ),
                      if (_biometricsAvailable && _hasSavedBiometrics) ...[
                        const SizedBox(height: 10),
                        OutlinedButton.icon(
                          onPressed: _loading
                              ? null
                              : () async {
                                  final creds = await BiometricAuthService.instance.authenticateAndGetCredentials();
                                  if (creds != null && mounted) {
                                    await _submit(creds.email, creds.password);
                                  }
                                },
                          icon: const Icon(Icons.fingerprint),
                          label: const Text('الدخول بالبصمة / الوجه'),
                        ),
                      ],
                    ],
                  ),
                ),
              ),
            ),
          ),
        ),
      ),
    );
  }
}
