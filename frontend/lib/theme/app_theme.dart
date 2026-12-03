import 'package:flutter/material.dart';
import 'package:google_fonts/google_fonts.dart';

/// Unified 60-30-10 Forest Green & Butter Cream Academic Theme with Material 3 tokens
class AppTheme {
  // 60% Dominant Surfaces (Butter Cream & Pure White)
  static const Color canvas = Color(0xFFFAF7F0);
  static const Color surfacePrimary = Color(0xFFFFFFFF);
  static const Color surfaceSecondary = Color(0xFFF3EFE4);
  static const Color surfaceHigh = Color(0xFFEBE5D5);

  // 30% Secondary Structure & Typography
  static const Color textPrimary = Color(0xFF1D2923);
  static const Color textSecondary = Color(0xFF5C6B63);
  static const Color textTertiary = Color(0xFF74847C);
  static const Color borderPrimary = Color(0xFFE6E0D3);

  // Backward-compatible typography aliases
  static const Color navyPrimary = textPrimary;
  static const Color navySecondary = textSecondary;
  static const Color navyTertiary = textTertiary;

  // Primary (Forest Green) & Accent (Academic Matte Gold)
  static const Color forestPrimary = Color(0xFF1B4332);
  static const Color forestTint = Color(0xFFE6EFEA);
  static const Color goldAccent = Color(0xFFC8963E);
  static const Color goldTint = Color(0xFFF6EFE0);

  // Backward-compatible primary aliases
  static const Color skyPrimary = forestPrimary;
  static const Color skyBright = goldAccent;

  // 4 Module Accents harmonized with Forest Green & Academic Gold
  static const Color financeBg = goldTint;
  static const Color financeFg = Color(0xFF9A6F22);
  static const Color academicBg = forestTint;
  static const Color academicFg = forestPrimary;
  static const Color hrBg = Color(0xFFFEF3C7);
  static const Color hrFg = Color(0xFFB45309);
  static const Color inventoryBg = Color(0xFFECEAE4);
  static const Color inventoryFg = Color(0xFF3E4E46);

  static const Color success = Color(0xFF16A34A);
  static const Color warning = Color(0xFFB45309);
  static const Color error = Color(0xFFB91C1C);

  static ThemeData get light {
    final baseTextTheme = GoogleFonts.nunitoTextTheme();

    return ThemeData(
      useMaterial3: true,
      scaffoldBackgroundColor: canvas,
      colorScheme: const ColorScheme.light(
        primary: forestPrimary,
        onPrimary: Colors.white,
        primaryContainer: forestTint,
        onPrimaryContainer: forestPrimary,
        secondary: goldAccent,
        onSecondary: Colors.white,
        secondaryContainer: goldTint,
        onSecondaryContainer: textPrimary,
        surface: surfacePrimary,
        onSurface: textPrimary,
        onSurfaceVariant: textSecondary,
        surfaceContainerLowest: surfacePrimary,
        surfaceContainerLow: canvas,
        surfaceContainer: surfaceSecondary,
        surfaceContainerHigh: surfaceHigh,
        outline: borderPrimary,
        outlineVariant: borderPrimary,
        error: error,
        onError: Colors.white,
      ),
      appBarTheme: const AppBarTheme(
        backgroundColor: forestPrimary,
        foregroundColor: Colors.white,
        elevation: 0,
        surfaceTintColor: Colors.transparent,
      ),
      dividerTheme: const DividerThemeData(
        color: borderPrimary,
        thickness: 1,
      ),
      dataTableTheme: const DataTableThemeData(
        headingRowColor: WidgetStatePropertyAll(surfaceSecondary),
        dataRowColor: WidgetStatePropertyAll(surfacePrimary),
        dividerThickness: 1,
      ),
      textTheme: baseTextTheme.copyWith(
        headlineMedium: baseTextTheme.headlineMedium?.copyWith(
          fontSize: 24,
          height: 32 / 24,
          fontWeight: FontWeight.w700,
          color: textPrimary,
        ),
        titleMedium: baseTextTheme.titleMedium?.copyWith(
          fontSize: 16,
          height: 24 / 16,
          fontWeight: FontWeight.w600,
          color: textPrimary,
        ),
        bodyMedium: baseTextTheme.bodyMedium?.copyWith(
          fontSize: 14,
          height: 20 / 14,
          fontWeight: FontWeight.w400,
          color: textSecondary,
        ),
      ),
      cardTheme: CardThemeData(
        color: surfacePrimary,
        surfaceTintColor: Colors.transparent,
        elevation: 0,
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(16),
          side: const BorderSide(color: borderPrimary),
        ),
      ),
      chipTheme: ChipThemeData(
        backgroundColor: surfacePrimary,
        selectedColor: forestTint,
        side: const BorderSide(color: borderPrimary),
        labelStyle: const TextStyle(color: textPrimary, fontWeight: FontWeight.w600, fontSize: 13),
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(10)),
      ),
      filledButtonTheme: FilledButtonThemeData(
        style: FilledButton.styleFrom(
          backgroundColor: forestPrimary,
          foregroundColor: Colors.white,
          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(8)),
        ),
      ),
      floatingActionButtonTheme: const FloatingActionButtonThemeData(
        backgroundColor: goldAccent,
        foregroundColor: Colors.white,
      ),
      outlinedButtonTheme: OutlinedButtonThemeData(
        style: OutlinedButton.styleFrom(
          foregroundColor: textPrimary,
          side: const BorderSide(color: borderPrimary),
          backgroundColor: surfacePrimary,
          shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(8)),
        ),
      ),
      navigationBarTheme: NavigationBarThemeData(
        backgroundColor: surfacePrimary,
        surfaceTintColor: Colors.transparent,
        indicatorColor: forestTint,
        iconTheme: WidgetStateProperty.resolveWith((states) {
          if (states.contains(WidgetState.selected)) {
            return const IconThemeData(color: forestPrimary);
          }
          return const IconThemeData(color: textTertiary);
        }),
        labelTextStyle: WidgetStateProperty.resolveWith((states) {
          if (states.contains(WidgetState.selected)) {
            return const TextStyle(color: forestPrimary, fontWeight: FontWeight.w700, fontSize: 12);
          }
          return const TextStyle(color: textTertiary, fontWeight: FontWeight.w500, fontSize: 12);
        }),
      ),
      dialogTheme: DialogThemeData(
        backgroundColor: surfacePrimary,
        surfaceTintColor: Colors.transparent,
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(16)),
      ),
      snackBarTheme: SnackBarThemeData(
        backgroundColor: forestPrimary,
        contentTextStyle: const TextStyle(color: Colors.white),
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(8)),
        behavior: SnackBarBehavior.floating,
      ),
      inputDecorationTheme: InputDecorationTheme(
        filled: true,
        fillColor: canvas,
        border: OutlineInputBorder(
          borderRadius: BorderRadius.circular(8),
          borderSide: const BorderSide(color: borderPrimary),
        ),
        enabledBorder: OutlineInputBorder(
          borderRadius: BorderRadius.circular(8),
          borderSide: const BorderSide(color: borderPrimary),
        ),
        focusedBorder: OutlineInputBorder(
          borderRadius: BorderRadius.circular(8),
          borderSide: const BorderSide(color: forestPrimary, width: 1.5),
        ),
      ),
    );
  }
}
