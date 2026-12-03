import 'dart:convert';
import 'dart:typed_data';
import 'package:flutter/material.dart';
import '../theme/app_theme.dart';

class InstitutionLogo extends StatelessWidget {
  final String? logoUrl;
  final double size;
  final IconData fallbackIcon;
  final Color backgroundColor;
  final Color iconColor;
  final double borderRadius;

  const InstitutionLogo({
    super.key,
    required this.logoUrl,
    this.size = 44,
    this.fallbackIcon = Icons.apartment_rounded,
    this.backgroundColor = AppTheme.skyPrimary,
    this.iconColor = Colors.white,
    this.borderRadius = 10,
  });

  Uint8List? _decodeDataUri(String raw) {
    final idx = raw.indexOf('base64,');
    if (idx == -1) return null;
    try {
      return base64Decode(raw.substring(idx + 7).trim());
    } catch (_) {
      return null;
    }
  }

  Widget _fallback() {
    return Container(
      width: size,
      height: size,
      decoration: BoxDecoration(
        color: backgroundColor,
        borderRadius: BorderRadius.circular(borderRadius),
      ),
      child: Icon(fallbackIcon, color: iconColor, size: size * 0.56),
    );
  }

  @override
  Widget build(BuildContext context) {
    final trimmed = logoUrl?.trim() ?? '';
    if (trimmed.isEmpty) return _fallback();

    if (trimmed.startsWith('data:image/')) {
      final bytes = _decodeDataUri(trimmed);
      if (bytes == null || bytes.isEmpty) return _fallback();
      return ClipRRect(
        borderRadius: BorderRadius.circular(borderRadius),
        child: Container(
          width: size,
          height: size,
          color: Colors.white,
          child: Image.memory(
            bytes,
            width: size,
            height: size,
            fit: BoxFit.contain,
            errorBuilder: (_, __, ___) => _fallback(),
          ),
        ),
      );
    }

    if (trimmed.startsWith('http://') || trimmed.startsWith('https://')) {
      return ClipRRect(
        borderRadius: BorderRadius.circular(borderRadius),
        child: Container(
          width: size,
          height: size,
          color: Colors.white,
          child: Image.network(
            trimmed,
            width: size,
            height: size,
            fit: BoxFit.contain,
            errorBuilder: (_, __, ___) => _fallback(),
          ),
        ),
      );
    }

    return _fallback();
  }
}
