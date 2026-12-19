import 'package:flutter/material.dart';
import 'package:madar_ui/madar_ui.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'screens/portal_login_screen.dart';
import 'theme/app_theme.dart';

final portalUiPreferences = UiPreferences('portal');

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  await portalUiPreferences.restore();
  runApp(const MadarPortalApp());
}

class MadarPortalApp extends StatelessWidget {
  const MadarPortalApp({super.key});

  @override
  Widget build(BuildContext context) {
    return ListenableBuilder(
      listenable: portalUiPreferences,
      builder: (context, _) {
        final locale = portalUiPreferences.locale;
        return MaterialApp(
          title: locale.languageCode == 'ar'
              ? 'مدار الأفرع — بوابة الأسرة والطالب'
              : 'Madar Portal — Parent & Student App',
          debugShowCheckedModeBanner: false,
          theme: AppTheme.light,
          darkTheme: reviewDarkTheme,
          themeMode: portalUiPreferences.mode,
          locale: locale,
          supportedLocales: const [Locale('ar'), Locale('en')],
          localizationsDelegates: const [
            GlobalMaterialLocalizations.delegate,
            GlobalWidgetsLocalizations.delegate,
            GlobalCupertinoLocalizations.delegate,
          ],
          home: const PortalLoginScreen(),
        );
      },
    );
  }
}
