import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'screens/portal_login_screen.dart';
import 'theme/app_theme.dart';

final ValueNotifier<Locale> portalAppLocale = ValueNotifier(const Locale('ar'));

void main() {
  runApp(const MadarPortalApp());
}

class MadarPortalApp extends StatelessWidget {
  const MadarPortalApp({super.key});

  @override
  Widget build(BuildContext context) {
    return ValueListenableBuilder<Locale>(
      valueListenable: portalAppLocale,
      builder: (context, locale, _) {
        return MaterialApp(
          title: locale.languageCode == 'ar'
              ? 'مدار الأفرع — بوابة الأسرة والطالب'
              : 'Madar Portal — Parent & Student App',
          debugShowCheckedModeBanner: false,
          theme: AppTheme.light,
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
