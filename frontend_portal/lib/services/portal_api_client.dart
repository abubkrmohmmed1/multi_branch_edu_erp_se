import 'dart:convert';
import 'dart:typed_data';
import 'package:http/http.dart' as http;

class PortalApiClient {
  PortalApiClient._();
  static final PortalApiClient instance = PortalApiClient._();

  static const String baseUrl = String.fromEnvironment(
    'API_BASE_URL',
    defaultValue: 'http://127.0.0.1:8008/api/v1',
  );

  String? token;
  Map<String, dynamic>? currentUser;
  Map<String, dynamic>? institution;

  Map<String, String> get _headers => {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        if (token != null) 'Authorization': 'Bearer $token',
      };

  Future<Map<String, dynamic>?> fetchBranding() async {
    try {
      final res = await http
          .get(Uri.parse('$baseUrl/branding'), headers: const {'Accept': 'application/json'})
          .timeout(const Duration(seconds: 5));
      if (res.statusCode == 200) {
        final decoded = jsonDecode(res.body) as Map<String, dynamic>;
        institution = {
          ...?institution,
          'name': decoded['institution_name'],
          'logo_url': decoded['logo_url'],
          'exam_header_subtitle': decoded['exam_header_subtitle'],
          'setup_completed': decoded['setup_completed'],
        };
        return decoded;
      }
    } catch (_) {}
    return null;
  }

  Future<Map<String, dynamic>> login(String email, String password) async {
    final res = await http
        .post(
          Uri.parse('$baseUrl/auth/login'),
          headers: {'Content-Type': 'application/json', 'Accept': 'application/json'},
          body: jsonEncode({'email': email, 'password': password}),
        )
        .timeout(const Duration(seconds: 5));

    final data = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 200) {
      final role = data['user']?['role']?.toString() ?? '';
      if (role != 'guardian' && role != 'student') {
        throw Exception('هذه البوابة مخصصة لأولياء الأمور والطلاب فقط.');
      }
      token = data['token'] as String?;
      currentUser = data['user'] as Map<String, dynamic>?;
      institution = data['institution'] as Map<String, dynamic>?;
      return data;
    }
    throw Exception(data['message'] ?? 'فشل تسجيل الدخول');
  }

  void logout() {
    token = null;
    currentUser = null;
  }

  Future<Map<String, dynamic>> fetchOverview() async {
    final res = await http
        .get(Uri.parse('$baseUrl/portal/overview'), headers: _headers)
        .timeout(const Duration(seconds: 5));
    if (res.statusCode == 200) return jsonDecode(res.body) as Map<String, dynamic>;
    throw Exception('تعذر تحميل بيانات البوابة');
  }

  Future<Map<String, dynamic>> classroom({int? post, int? child, int page = 1}) async {
    final uri = Uri.parse('$baseUrl/portal/learning${post == null ? '' : '/$post'}').replace(queryParameters: {if (child != null) 'student': '$child', 'page': '$page'});
    final res = await http.get(uri, headers: _headers).timeout(const Duration(seconds: 10));
    return _classroomJson(res);
  }

  Future<void> submitClassroomHomework(int post, Map<String, dynamic> payload) async {
    final res = await http.post(Uri.parse('$baseUrl/portal/learning/$post/submission'), headers: _headers, body: jsonEncode(payload)).timeout(const Duration(seconds: 30));
    _classroomJson(res);
  }

  Map<String, dynamic> _classroomJson(http.Response res) {
    final data = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 200 || res.statusCode == 201) return data;
    final errors = data['errors'];
    if (errors is Map && errors.isNotEmpty && errors.values.first is List && (errors.values.first as List).isNotEmpty) {
      throw Exception((errors.values.first as List).first);
    }
    throw Exception(data['message'] ?? 'تعذر تحميل محتوى الفصل.');
  }

  Future<Uint8List> downloadClassroomFile(int post, {bool submission = false}) async {
    final res = await http.get(Uri.parse('$baseUrl/portal/learning/$post${submission ? '/submission' : ''}/file'), headers: _headers).timeout(const Duration(seconds: 30));
    if (res.statusCode == 200) return res.bodyBytes;
    throw Exception('تعذر تنزيل المرفق.');
  }

  Future<String> submitPaymentNotice({
    required int invoiceId,
    required String amount,
    required String referenceNo,
    String bankName = 'بنك الخرطوم - بنكك',
    String? receiptImageBase64,
  }) async {
    final res = await http
        .post(
          Uri.parse('$baseUrl/portal/payment-notices'),
          headers: _headers,
          body: jsonEncode({
            'invoice_id': invoiceId,
            'amount': amount,
            'reference_no': referenceNo,
            'bank_name': bankName,
            if (receiptImageBase64 != null && receiptImageBase64.isNotEmpty)
              'receipt_image_base64': receiptImageBase64,
          }),
        )
        .timeout(const Duration(seconds: 15));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 201) return decoded['message']?.toString() ?? 'تم الإرسال';
    throw Exception(decoded['message'] ?? 'تعذر إرسال الإشعار');
  }

  Future<Uint8List> fetchLessonVisualBytes(int lessonId, int visualId) async {
    final res = await http
        .get(
          Uri.parse('$baseUrl/portal/lessons/$lessonId/visuals/$visualId/image'),
          headers: {
            if (token != null) 'Authorization': 'Bearer $token',
          },
        )
        .timeout(const Duration(seconds: 15));
    if (res.statusCode == 200) return res.bodyBytes;
    throw Exception('تعذر تحميل الرسم التوضيحي');
  }

  Future<Uint8List> downloadCourseMaterialBytes(int courseId, int materialId) async {
    final res = await http
        .get(
          Uri.parse('$baseUrl/portal/courses/$courseId/materials/$materialId/download'),
          headers: {
            if (token != null) 'Authorization': 'Bearer $token',
          },
        )
        .timeout(const Duration(seconds: 25));
    if (res.statusCode == 200) return res.bodyBytes;
    throw Exception('تعذر تنزيل ملف المذكرة');
  }

  Future<Uint8List> downloadPortalAssignmentAttachmentBytes(int assignmentId) async {
    final res = await http
        .get(
          Uri.parse('$baseUrl/portal/assignments/$assignmentId/attachment'),
          headers: {
            if (token != null) 'Authorization': 'Bearer $token',
          },
        )
        .timeout(const Duration(seconds: 25));
    if (res.statusCode == 200) return res.bodyBytes;
    throw Exception('تعذر تنزيل مرفق الواجب');
  }

  Future<Map<String, dynamic>> submitAssignment(
    int assignmentId, {
    String? notes,
    String? fileBase64,
    String? fileName,
  }) async {
    final res = await http
        .post(
          Uri.parse('$baseUrl/portal/assignments/$assignmentId/submit'),
          headers: _headers,
          body: jsonEncode({
            if (notes != null && notes.trim().isNotEmpty) 'notes': notes.trim(),
            if (fileBase64 != null && fileBase64.isNotEmpty) 'file_base64': fileBase64,
            if (fileName != null && fileName.isNotEmpty) 'file_name': fileName,
          }),
        )
        .timeout(const Duration(seconds: 25));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 200 || res.statusCode == 201) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر رفع حل الواجب');
  }

  Future<Map<String, dynamic>> requestLessonAiStudy({
    required int lessonId,
    required String actionType,
    String? question,
  }) async {
    final res = await http
        .post(
          Uri.parse('$baseUrl/portal/lessons/$lessonId/ai-study'),
          headers: _headers,
          body: jsonEncode({
            'action_type': actionType,
            if (question != null && question.trim().isNotEmpty) 'question': question.trim(),
          }),
        )
        .timeout(const Duration(seconds: 40));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 200) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر استخدام المساعد الذكي للدرس');
  }
}
