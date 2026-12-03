// ignore_for_file: avoid_web_libraries_in_flutter, deprecated_member_use
import 'dart:html' as html;
import 'dart:typed_data';
import 'package:flutter/services.dart';

Future<String> saveHtmlExamFile(String filename, String htmlContent) async {
  await Clipboard.setData(ClipboardData(text: htmlContent));
  return 'تم نسخ كود ورقة الامتحان ($filename) إلى الحافظة لحفظها أو طباعتها.';
}

Future<String> saveBytesFile(String filename, List<int> bytes) async {
  try {
    final data = bytes is Uint8List ? bytes : Uint8List.fromList(bytes);
    final blob = html.Blob([data]);
    final url = html.Url.createObjectUrlFromBlob(blob);
    final anchor = html.AnchorElement(href: url)
      ..setAttribute('download', filename)
      ..style.display = 'none';
    html.document.body?.children.add(anchor);
    anchor.click();
    anchor.remove();
    html.Url.revokeObjectUrl(url);
    return 'تم بدء تنزيل الملف: $filename';
  } catch (_) {
    return 'تعذر تنزيل الملف ($filename) في هذا المتصفح.';
  }
}
