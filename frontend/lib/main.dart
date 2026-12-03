import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'screens/login_screen.dart';
import 'theme/app_theme.dart';

final ValueNotifier<Locale> staffAppLocale = ValueNotifier(const Locale('ar'));

void main() {
  runApp(const MadarErpApp());
}

class MadarErpApp extends StatelessWidget {
  const MadarErpApp({super.key});

  @override
  Widget build(BuildContext context) {
    return ValueListenableBuilder<Locale>(
      valueListenable: staffAppLocale,
      builder: (context, locale, _) {
        return MaterialApp(
          title: locale.languageCode == 'ar'
              ? 'مدار الأفرع — نظام إدارة المؤسسات التعليمية'
              : 'Madar ERP — Multi-Branch School Management',
          debugShowCheckedModeBanner: false,
          theme: AppTheme.light,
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
