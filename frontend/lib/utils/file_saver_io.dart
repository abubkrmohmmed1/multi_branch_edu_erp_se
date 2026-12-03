import 'dart:io';

String _sanitizeFilename(String filename) {
  final cleaned = filename.replaceAll(RegExp(r'[\\/:*?"<>|]'), '_').trim();
  return cleaned.isEmpty ? 'download.bin' : cleaned;
}

Future<Directory> _resolveDownloadDirectory() async {
  final home = Platform.environment['USERPROFILE'] ?? Platform.environment['HOME'];
  if (home != null && home.isNotEmpty) {
    final downloads = Directory('$home${Platform.pathSeparator}Downloads');
    if (await downloads.exists()) {
      return downloads;
    }
  }
  return Directory.systemTemp;
}

Future<String> saveHtmlExamFile(String filename, String htmlContent) async {
  final file = File('${Directory.systemTemp.path}${Platform.pathSeparator}$filename');
  await file.writeAsString(htmlContent);
  return 'تم حفظ ملف الامتحان القابل للطباعة: ${file.path}';
}

Future<String> saveBytesFile(String filename, List<int> bytes) async {
  final dir = await _resolveDownloadDirectory();
  final safeName = _sanitizeFilename(filename);
  var target = File('${dir.path}${Platform.pathSeparator}$safeName');
  if (await target.exists()) {
    final dot = safeName.lastIndexOf('.');
    final stem = dot > 0 ? safeName.substring(0, dot) : safeName;
    final ext = dot > 0 ? safeName.substring(dot) : '';
    final ts = DateTime.now().millisecondsSinceEpoch;
    target = File('${dir.path}${Platform.pathSeparator}${stem}_$ts$ext');
  }
  await target.writeAsBytes(bytes, flush: true);
  return target.path;
}
