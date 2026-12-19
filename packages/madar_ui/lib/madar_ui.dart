import 'package:flutter/material.dart';
import 'package:shared_preferences/shared_preferences.dart';

/// Preferences are device-local and separate for the two apps. No account,
/// session, or credential data passes through this store.
class UiPreferences extends ChangeNotifier {
  UiPreferences(this.namespace, {SharedPreferencesAsync? store})
      : _injectedStore = store;

  final String namespace;
  final SharedPreferencesAsync? _injectedStore;
  late final SharedPreferencesAsync _store =
      _injectedStore ?? SharedPreferencesAsync();
  Locale locale = const Locale('ar');
  ThemeMode mode = ThemeMode.light;
  String get _key => '$namespace.ui';
  Future<void> _pendingSave = Future<void>.value();

  Future<void> restore() async {
    try {
      final saved = await _store.getString(_key);
      final parts = saved?.split(':');
      if (parts?.length != 2) return;
      locale = Locale(parts![0] == 'en' ? 'en' : 'ar');
      mode = ThemeMode.values.firstWhere(
        (m) => m.name == parts[1],
        orElse: () => ThemeMode.light,
      );
      notifyListeners();
    } on Exception {
      // An unavailable preference store must not prevent sign-in.
    } on StateError {
      // A missing platform registration also falls back to the defaults.
    }
  }

  Future<void> update({Locale? language, ThemeMode? theme}) {
    if (language != null) locale = language;
    if (theme != null) mode = theme;
    final value = '${locale.languageCode}:${mode.name}';
    notifyListeners();
    final write = _pendingSave.then((_) => _store.setString(_key, value));
    _pendingSave = write.catchError((Object _) {});
    return write;
  }
}

String tr(BuildContext context, String ar, String en) =>
    Localizations.localeOf(context).languageCode == 'en' ? en : ar;

final reviewDarkTheme = ThemeData(
  useMaterial3: true,
  colorScheme: ColorScheme.fromSeed(
    seedColor: const Color(0xFF277555),
    brightness: Brightness.dark,
  ),
  inputDecorationTheme: const InputDecorationTheme(
    border: OutlineInputBorder(),
    filled: true,
  ),
  navigationBarTheme: const NavigationBarThemeData(height: 72),
);

/// Preserves appearance for embedded views and preference dialogs.
class ReviewTheme extends StatelessWidget {
  const ReviewTheme({
    super.key,
    required this.preferences,
    required this.lightTheme,
    required this.child,
  });
  final UiPreferences preferences;
  final ThemeData lightTheme;
  final Widget child;

  @override
  Widget build(BuildContext context) => ListenableBuilder(
        listenable: preferences,
        builder: (context, _) {
          final systemDark =
              MediaQuery.platformBrightnessOf(context) == Brightness.dark;
          final dark = preferences.mode == ThemeMode.dark ||
              (preferences.mode == ThemeMode.system && systemDark);
          return Theme(data: dark ? reviewDarkTheme : lightTheme, child: child);
        },
      );
}

Future<void> showUiPreferences(
  BuildContext context,
  UiPreferences preferences,
  ThemeData lightTheme,
) =>
    showModalBottomSheet<void>(
      context: context,
      isScrollControlled: true,
      useSafeArea: true,
      backgroundColor: Colors.transparent,
      builder: (_) => ReviewTheme(
        preferences: preferences,
        lightTheme: lightTheme,
        child: _PreferencesPanel(preferences: preferences),
      ),
    );

class _PreferencesPanel extends StatelessWidget {
  const _PreferencesPanel({required this.preferences});
  final UiPreferences preferences;

  Future<void> _save(
    BuildContext context, {
    Locale? language,
    ThemeMode? theme,
  }) async {
    try {
      await preferences.update(language: language, theme: theme);
    } catch (_) {
      if (!context.mounted) return;
      ScaffoldMessenger.maybeOf(context)?.showSnackBar(
        SnackBar(
          content: Text(
            tr(
              context,
              'تعذر حفظ التفضيلات على هذا الجهاز.',
              'Could not save preferences on this device.',
            ),
          ),
        ),
      );
    }
  }

  @override
  Widget build(BuildContext context) => ListenableBuilder(
        listenable: preferences,
        builder: (context, _) {
          final colors = Theme.of(context).colorScheme;
          return Material(
            color: colors.surface,
            borderRadius: const BorderRadius.vertical(top: Radius.circular(24)),
            child: SafeArea(
              top: false,
              child: SingleChildScrollView(
                padding: const EdgeInsets.fromLTRB(20, 8, 20, 24),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Text(
                      tr(context, 'اللغة والمظهر', 'Language and appearance'),
                      style: Theme.of(context).textTheme.titleLarge,
                    ),
                    const SizedBox(height: 16),
                    Text(tr(context, 'اللغة', 'Language')),
                    Wrap(
                      spacing: 8,
                      runSpacing: 8,
                      children: [
                        for (final entry in const {
                          'ar': 'العربية',
                          'en': 'English',
                        }.entries)
                          ChoiceChip(
                            label: Text(
                              entry.value,
                              textDirection: entry.key == 'ar'
                                  ? TextDirection.rtl
                                  : TextDirection.ltr,
                            ),
                            selected:
                                preferences.locale.languageCode == entry.key,
                            onSelected: (selected) {
                              if (selected)
                                _save(context, language: Locale(entry.key));
                            },
                          ),
                      ],
                    ),
                    const SizedBox(height: 12),
                    Text(tr(context, 'المظهر', 'Appearance')),
                    Wrap(
                      spacing: 8,
                      runSpacing: 8,
                      children: [
                        for (final mode in ThemeMode.values)
                          ChoiceChip(
                            label: Text(switch (mode) {
                              ThemeMode.system => tr(
                                  context,
                                  'حسب الجهاز',
                                  'System',
                                ),
                              ThemeMode.light => tr(context, 'فاتح', 'Light'),
                              ThemeMode.dark => tr(context, 'داكن', 'Dark'),
                            }),
                            selected: preferences.mode == mode,
                            onSelected: (selected) {
                              if (selected) _save(context, theme: mode);
                            },
                          ),
                      ],
                    ),
                    const SizedBox(height: 16),
                    Text(
                      tr(
                        context,
                        'بعض عبارات التطبيق ما زالت بالعربية عند اختيار الإنجليزية.',
                        'Some app text is still in Arabic when English is selected.',
                      ),
                      style: Theme.of(context).textTheme.bodySmall,
                    ),
                    const SizedBox(height: 8),
                    Align(
                      alignment: AlignmentDirectional.centerEnd,
                      child: TextButton(
                        onPressed: () => Navigator.of(context).pop(),
                        child: Text(tr(context, 'تم', 'Done')),
                      ),
                    ),
                  ],
                ),
              ),
            ),
          );
        },
      );
}

/// Gives the description its full width and puts controls on their own row.
/// Long labels no longer compete with buttons or status chips in ListTile.trailing.
class ActionCard extends StatelessWidget {
  const ActionCard({
    super.key,
    required this.icon,
    required this.title,
    this.details = const [],
    this.actions = const [],
  });
  final Widget icon;
  final Widget title;
  final List<Widget> details;
  final List<Widget> actions;

  @override
  Widget build(BuildContext context) => Card(
        child: Padding(
          padding: const EdgeInsets.all(12),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Row(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  icon,
                  const SizedBox(width: 10),
                  Expanded(
                    child: DefaultTextStyle.merge(
                      style: Theme.of(context).textTheme.titleMedium,
                      child: title,
                    ),
                  ),
                ],
              ),
              for (final detail in details) ...[
                const SizedBox(height: 4),
                detail
              ],
              if (actions.isNotEmpty) ...[
                const SizedBox(height: 8),
                Wrap(spacing: 8, runSpacing: 4, children: actions),
              ],
            ],
          ),
        ),
      );
}

/// Keep business identifiers left-to-right without changing the surrounding locale.
class LtrLabel extends StatelessWidget {
  const LtrLabel(this.value, {super.key});
  final String value;
  @override
  Widget build(BuildContext context) => Text(
        value,
        textDirection: TextDirection.ltr,
        textAlign: Directionality.of(context) == TextDirection.rtl
            ? TextAlign.right
            : TextAlign.left,
      );
}

/// Pairs a readable foreground and panel for each module status in either mode.
class ReviewPalette {
  ReviewPalette.of(BuildContext context)
      : scheme = Theme.of(context).colorScheme;

  final ColorScheme scheme;
  bool get dark => scheme.brightness == Brightness.dark;
  Color get academicBg =>
      dark ? scheme.primaryContainer : const Color(0xFFE6EFEA);
  Color get academicFg =>
      dark ? scheme.onPrimaryContainer : const Color(0xFF1B4332);
  Color get financeBg =>
      dark ? scheme.tertiaryContainer : const Color(0xFFF6EFE0);
  Color get financeFg =>
      dark ? scheme.onTertiaryContainer : const Color(0xFF9A6F22);
  Color get hrBg => dark ? scheme.secondaryContainer : const Color(0xFFFEF3C7);
  Color get hrFg =>
      dark ? scheme.onSecondaryContainer : const Color(0xFFB45309);
  Color get inventoryBg =>
      dark ? scheme.surfaceContainerHighest : const Color(0xFFECEAE4);
  Color get inventoryFg => dark ? scheme.onSurface : const Color(0xFF3E4E46);
  Color get errorBg => dark ? scheme.errorContainer : const Color(0xFFFEE2E2);
  Color get error => dark ? scheme.error : const Color(0xFFB91C1C);
  Color get errorFg => dark ? scheme.onErrorContainer : const Color(0xFFB91C1C);
  Color get canvas =>
      dark ? scheme.surfaceContainerLow : const Color(0xFFFAF7F0);
  Color get borderPrimary =>
      dark ? scheme.outlineVariant : const Color(0xFFE6E0D3);
  Color get navyPrimary => dark ? scheme.onSurface : const Color(0xFF1D2923);
  Color get navySecondary =>
      dark ? scheme.onSurfaceVariant : const Color(0xFF5C6B63);
  Color get textPrimary => navyPrimary;
  Color get forestTint => academicBg;
  Color get goldTint => financeBg;
  Color get forestPrimary => dark ? scheme.primary : const Color(0xFF1B4332);
  Color get skyPrimary => forestPrimary;
  Color get bar => dark ? scheme.surface : const Color(0xFF1B4332);
  Color get onBar => dark ? scheme.onSurface : Colors.white;
  Color get surface => dark ? scheme.surface : Colors.white;
  Color get surfaceSecondary =>
      dark ? scheme.surfaceContainer : const Color(0xFFF3EFE4);
  Color get goldAccent => dark ? scheme.tertiary : const Color(0xFFC8963E);
  Color get onPrimaryAction => dark ? scheme.onPrimary : Colors.white;
  Color get onBarMuted => dark ? scheme.onSurfaceVariant : Colors.white70;
}

/// Informational label, without Chip's fixed text baseline on narrow screens.
class ReviewBadge extends StatelessWidget {
  const ReviewBadge(this.label, {super.key});
  final String label;
  @override
  Widget build(BuildContext context) {
    final colors = Theme.of(context).colorScheme;
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 4),
      decoration: BoxDecoration(
        color: colors.surface,
        border: Border.all(color: colors.outlineVariant),
        borderRadius: BorderRadius.circular(8),
      ),
      child: Text(label, style: Theme.of(context).textTheme.labelMedium),
    );
  }
}
