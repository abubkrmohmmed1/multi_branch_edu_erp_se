import 'package:flutter/material.dart';
import 'package:madar_ui/madar_ui.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'screens/login_screen.dart';
import 'theme/app_theme.dart';

final staffUiPreferences = UiPreferences('staff');

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  await staffUiPreferences.restore();
  runApp(const MadarErpApp());
}

class MadarErpApp extends StatelessWidget {
  const MadarErpApp({super.key});

  @override
  Widget build(BuildContext context) {
    return ListenableBuilder(
      listenable: staffUiPreferences,
      builder: (context, _) {
        final locale = staffUiPreferences.locale;
        return MaterialApp(
          title: locale.languageCode == 'ar'
              ? 'مدار الأفرع — نظام إدارة المؤسسات التعليمية'
              : 'Madar ERP — Multi-Branch School Management',
          debugShowCheckedModeBanner: false,
          theme: AppTheme.light,
          darkTheme: reviewDarkTheme,
          themeMode: staffUiPreferences.mode,
          locale: locale,
          supportedLocales: const [Locale('ar'), Locale('en')],
          localizationsDelegates: const [
            GlobalMaterialLocalizations.delegate,
            GlobalWidgetsLocalizations.delegate,
            GlobalCupertinoLocalizations.delegate,
          ],
          home: const LoginScreen(),
        );
      },
    );
  }
}
