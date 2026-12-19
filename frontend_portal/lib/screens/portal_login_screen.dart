import 'dart:async';
import 'package:flutter/material.dart';
import 'package:madar_ui/madar_ui.dart';
import '../main.dart';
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
  String? _localError;
  String? _institutionName;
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
      setState(() { _error = null; _localError = 'fields'; });
      return;
    }

    setState(() {
      _loading = true;
      _error = null;
      _localError = null;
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
    } on TimeoutException {
      if (mounted) setState(() => _localError = 'timeout');
    } catch (e) {
      if (!mounted) return;
      setState(() => _error = e.toString().replaceFirst('Exception: ', ''));
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  @override
  Widget build(BuildContext context) => ReviewTheme(
    preferences: portalUiPreferences,
    lightTheme: AppTheme.light,
    child: Builder(builder: _buildForm),
  );

  Widget _buildForm(BuildContext context) {
    final colors = Theme.of(context).colorScheme;
    final error = switch (_localError) {
      'fields' => tr(context, 'يرجى إدخال البريد الإلكتروني وكلمة المرور.', 'Enter your email and password.'),
      'role' => tr(context, 'هذا التطبيق مخصص للموظفين. استخدم بوابة الأسرة والطالب.', 'Use the family and student app for guardian or student sign-in.'),
      'passwordChange' => tr(context, 'عيّن كلمة مرور جديدة قبل الدخول.', 'Set a new password before signing in.'),
      'timeout' => tr(context, 'الخادم ما رد في الوقت المحدد. تحقق من الاتصال وحاول تاني.', 'The server did not respond in time. Check your connection and try again.'),
      _ => _error,
    };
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
                                Text(_institutionName ?? tr(context, 'بوابة الأسرة والطالب', 'Family and student portal'), style: Theme.of(context).textTheme.headlineMedium),
                                if (_institutionName != null && _institutionName != 'بوابة الأسرة والطالب')
                                  Text(tr(context, 'بوابة الأسرة والطالب', 'Family and student portal'), style: TextStyle(fontSize: 12, color: colors.onSurfaceVariant)),
                              ],
                            ),
                          ),
                        ],
                      ),
                      const SizedBox(height: 8),
                      Text(tr(context, 'نسخة مخصصة لأولياء الأمور والطلاب لمتابعة الحضور والأقساط والنتائج', 'Attendance, installments and results for families and students')),
                      const SizedBox(height: 20),
                      Align(
                        alignment: AlignmentDirectional.centerStart,
                        child: TextButton.icon(
                          onPressed: _loading ? null : () => showUiPreferences(context, portalUiPreferences, AppTheme.light),
                          icon: const Icon(Icons.settings_outlined),
                          label: Text(tr(context, 'اللغة والمظهر', 'Language and appearance')),
                        ),
                      ),
                      const SizedBox(height: 4),
                      TextField(
                        controller: _emailCtrl,
                        keyboardType: TextInputType.emailAddress,
                        textDirection: TextDirection.ltr,
                        decoration: InputDecoration(labelText: tr(context, 'البريد الإلكتروني', 'Email')),
                      ),
                      const SizedBox(height: 12),
                      TextField(
                        controller: _passwordCtrl,
                        obscureText: true,
                        decoration: InputDecoration(labelText: tr(context, 'كلمة المرور', 'Password')),
                        onSubmitted: (_) => _submit(),
                      ),
                      if (_biometricsAvailable)
                        CheckboxListTile(
                          contentPadding: EdgeInsets.zero,
                          dense: true,
                          value: _rememberBiometrics,
                          onChanged: _loading ? null : (v) => setState(() => _rememberBiometrics = v ?? false),
                          title: Text(tr(context, 'تفعيل الدخول بالمقاييس الحيوية (البصمة / الوجه)', 'Enable fingerprint or face sign-in'), style: const TextStyle(fontSize: 13)),
                        ),
                      if (error != null) ...[
                        const SizedBox(height: 12),
                        Text(error, style: TextStyle(color: colors.error, fontSize: 13)),
                      ],
                      const SizedBox(height: 20),
                      FilledButton(
                        onPressed: _loading ? null : () => _submit(),
                        style: FilledButton.styleFrom(
                          padding: const EdgeInsets.symmetric(vertical: 14),
                          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(8)),
                        ),
                        child: _loading
                            ? SizedBox(
                                height: 18,
                                width: 18,
                                child: CircularProgressIndicator(strokeWidth: 2, color: ReviewPalette.of(context).onPrimaryAction),
                              )
                            : Text(tr(context, 'دخول للبوابة', 'Sign in')),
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
                          label: Text(tr(context, 'الدخول بالبصمة / الوجه', 'Sign in with fingerprint or face')),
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
