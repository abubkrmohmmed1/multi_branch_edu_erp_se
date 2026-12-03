import 'package:flutter/material.dart';
import '../services/biometric_auth_service.dart';
import '../services/portal_api_client.dart';
import '../theme/app_theme.dart';
import '../widgets/institution_logo.dart';
import 'guardian_home_screen.dart';
import 'student_home_screen.dart';

class PortalLoginScreen extends StatefulWidget {
  const PortalLoginScreen({super.key});

  @override
  State<PortalLoginScreen> createState() => _PortalLoginScreenState();
}

class _PortalLoginScreenState extends State<PortalLoginScreen> {
  final _emailCtrl = TextEditingController();
  final _passwordCtrl = TextEditingController();
  bool _loading = false;
  String? _error;
  String _institutionName = 'بوابة الأسرة والطالب';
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
    final cached = PortalApiClient.instance.institution;
    if (cached != null && mounted) {
      setState(() {
        final n = cached['name']?.toString().trim();
        if (n != null && n.isNotEmpty) _institutionName = n;
        _logoUrl = cached['logo_url']?.toString();
      });
    }
    final data = await PortalApiClient.instance.fetchBranding();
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
      setState(() => _error = 'يرجى إدخال البريد الإلكتروني وكلمة المرور');
      return;
    }

    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final data = await PortalApiClient.instance.login(email, password);
      if (_biometricsAvailable) {
        if (_rememberBiometrics) {
          await BiometricAuthService.instance.saveCredentials(email, password);
        } else if (overrideEmail == null) {
          await BiometricAuthService.instance.clearCredentials();
        }
      }
      final role = data['user']?['role']?.toString() ?? 'guardian';
      if (!mounted) return;
      Navigator.of(context).pushReplacement(
        MaterialPageRoute(
          builder: (_) => role == 'student' ? const StudentHomeScreen() : const GuardianHomeScreen(),
        ),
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
              constraints: const BoxConstraints(maxWidth: 440),
              child: Card(
                child: Padding(
                  padding: const EdgeInsets.all(24),
                  child: Column(
                    mainAxisSize: MainAxisSize.min,
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      Row(
                        children: [
                          InstitutionLogo(logoUrl: _logoUrl, size: 48, fallbackIcon: Icons.school_rounded),
                          const SizedBox(width: 12),
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(_institutionName, style: Theme.of(context).textTheme.headlineMedium),
                                if (_institutionName != 'بوابة الأسرة والطالب')
                                  const Text('بوابة الأسرة والطالب', style: TextStyle(fontSize: 12, color: AppTheme.navySecondary)),
                              ],
                            ),
                          ),
                        ],
                      ),
                      const SizedBox(height: 8),
                      const Text('نسخة مخصصة لأولياء الأمور والطلاب لمتابعة الحضور والأقساط والنتائج'),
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
                        style: FilledButton.styleFrom(
                          backgroundColor: AppTheme.skyPrimary,
                          padding: const EdgeInsets.symmetric(vertical: 14),
                          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(8)),
                        ),
                        child: _loading
                            ? const SizedBox(
                                height: 18,
                                width: 18,
                                child: CircularProgressIndicator(strokeWidth: 2, color: Colors.white),
                              )
                            : const Text('دخول للبوابة'),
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
