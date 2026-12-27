import 'dart:async';
import 'dart:convert';
import 'dart:typed_data';
import 'package:http/http.dart' as http;

class AdmissionApiError implements Exception {
  const AdmissionApiError(this.statusCode, this.message);

  final int statusCode;
  final String message;
}

class ApiClient {
  ApiClient._();
  static final ApiClient instance = ApiClient._();

  static const String baseUrl = String.fromEnvironment(
    'API_BASE_URL',
    defaultValue: 'http://127.0.0.1:8008/api/v1',
  );

  String? token;
  String? activeRole;
  Map<String, dynamic>? currentUser;
  Map<String, dynamic>? institution;

  int? get activeBranchId {
    final raw = currentUser?['branch_id'];
    if (raw == null) return null;
    return int.tryParse(raw.toString());
  }

  bool get isSuperAdmin => currentUser?['role']?.toString() == 'super_admin';

  /// كل أدوار الحساب: الدور الأساسي + الأدوار المسندة له في الفرع.
  List<String> get roles {
    final assigned =
        List<String>.from(currentUser?['roles'] as List? ?? const []);
    final primary = currentUser?['role']?.toString();
    if (primary != null && primary.isNotEmpty && !assigned.contains(primary)) {
      return [primary, ...assigned];
    }
    return assigned;
  }

  bool hasRole(String code) => roles.contains(code);

  /// يبدّل الواجهة الشغّالة لحساب واحد فيه أكتر من دور.
  Future<void> switchRole(String code) async {
    if (activeRole == code) return;
    activeRole = code;
    await refreshMe();
  }

  bool hasAnyRole(List<String> codes) => codes.any(roles.contains);

  bool hasPermission(String permission) {
    final perms = List<String>.from(currentUser?['permissions'] as List? ?? const []);
    return perms.contains(permission);
  }

  bool hasAddonFeature(String featureKey) {
    final addons = institution?['addon_features'] as Map<String, dynamic>?;
    if (addons == null) return false;
    return addons[featureKey] == true;
  }

  Map<String, dynamic> _decodeJsonMap(http.Response res, {String fallbackError = 'حدث خطأ غير متوقع في الخادم'}) {
    try {
      final decoded = jsonDecode(res.body);
      if (decoded is Map<String, dynamic>) return decoded;
    } catch (_) {}
    return {'message': '$fallbackError (HTTP ${res.statusCode})'};
  }

  Map<String, String> get _headers => {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        if (token != null) 'Authorization': 'Bearer $token',
        if (activeRole != null && activeRole!.isNotEmpty)
          'X-Active-Role': activeRole!,
      };

  Future<Map<String, dynamic>> login(String email, String password) async {
    final res = await http
        .post(
          Uri.parse('$baseUrl/auth/login'),
          headers: {'Content-Type': 'application/json', 'Accept': 'application/json'},
          body: jsonEncode({'email': email, 'password': password}),
        )
        .timeout(const Duration(seconds: 6));

    final data = _decodeJsonMap(res, fallbackError: 'فشل تسجيل الدخول');
    if (res.statusCode == 200) {
      final sessionToken = data['token'];
      final user = data['user'];
      if (sessionToken is! String || sessionToken.isEmpty ||
          user is! Map<String, dynamic> || user['role'] is! String ||
          (user['role'] as String).isEmpty) {
        throw Exception('تعذّر التحقق من استجابة الدخول.');
      }
      token = sessionToken;
      activeRole = user['active_role']?.toString() ?? user['role']?.toString();
      currentUser = user;
      institution = data['institution'] as Map<String, dynamic>?;
      return data;
    }
    throw Exception(data['message'] ?? 'فشل تسجيل الدخول');
  }

  void logout() {
    activeRole = null;
    final activeToken = token;
    token = null;
    currentUser = null;
    institution = null;
    if (activeToken != null && activeToken.isNotEmpty) {
      unawaited(
        http
            .post(
              Uri.parse('$baseUrl/auth/logout'),
              headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'Authorization': 'Bearer $activeToken',
              },
            )
            .timeout(const Duration(seconds: 4))
            .catchError((_) => http.Response('', 200)),
      );
    }
  }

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

  Future<void> changePassword({
    required String currentPassword,
    required String newPassword,
    required String confirmPassword,
  }) async {
    final res = await http
        .post(
          Uri.parse('$baseUrl/auth/change-password'),
          headers: _headers,
          body: jsonEncode({
            'current_password': currentPassword,
            'new_password': newPassword,
            'new_password_confirmation': confirmPassword,
          }),
        )
        .timeout(const Duration(seconds: 8));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 200) {
      if (currentUser != null) {
        currentUser = {...currentUser!, 'must_change_password': false};
      }
      return;
    }
    throw Exception(decoded['message'] ?? 'تعذر تحديث كلمة المرور');
  }

  Future<void> refreshMe() async {
    if (token == null) return;
    final res = await http.get(Uri.parse('$baseUrl/auth/me'), headers: _headers).timeout(const Duration(seconds: 6));
    if (res.statusCode == 200) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      currentUser = decoded['user'] as Map<String, dynamic>?;
      institution = decoded['institution'] as Map<String, dynamic>?;
      activeRole = currentUser?['active_role']?.toString() ?? activeRole;
    }
  }

  Future<Map<String, dynamic>> fetchTeacherWorkspace() =>
      _fetchTeacher('/teacher/workspace');

  Future<Map<String, dynamic>> fetchTeacherRoster(int section, int subject,
          {int page = 1}) =>
      _fetchTeacher('/teacher/sections/$section/subjects/$subject/students?page=$page');

  Future<Map<String, dynamic>> _fetchTeacher(String path) async {
    final response = await http.get(Uri.parse('$baseUrl$path'), headers: _headers)
        .timeout(const Duration(seconds: 8));
    final data = _decodeJsonMap(response);
    if (response.statusCode != 200) {
      throw Exception(data['message'] ?? 'تعذر جلب بيانات المعلم');
    }
    return data;
  }

  Future<Map<String, dynamic>> fetchAcademicSetup(Map<String, dynamic> scope) {
    final query = scope.map((key, value) => MapEntry(key, value.toString()));
    return _fetchTeacher(Uri(path: '/academic-setup', queryParameters: query).toString());
  }

  Future<Map<String, dynamic>> changeAcademicSetup(String action, Map<String, dynamic> fields) async {
    final res = await http.post(Uri.parse('$baseUrl/academic-setup/$action'), headers: _headers, body: jsonEncode(fields)).timeout(const Duration(seconds: 12));
    final data = _decodeJsonMap(res, fallbackError: 'تعذر حفظ الإعداد الأكاديمي');
    if (res.statusCode != 200) {
      final errors = data['errors'];
      final first = errors is Map && errors.isNotEmpty ? errors.values.first : null;
      throw Exception(first is List && first.isNotEmpty ? first.first : data['message'] ?? 'تعذر حفظ الإعداد الأكاديمي');
    }
    return data;
  }

  String _teacherToolPath(int section, int subject, String path) =>
      '/teacher/sections/$section/subjects/$subject/tools/$path';

  Future<Map<String, dynamic>> fetchTeacherTool(int section, int subject, String path, {int page = 1}) =>
      _fetchTeacher('${_teacherToolPath(section, subject, path)}?page=$page');

  Future<int> saveTeacherTool(int section, int subject, String path, Map<String, dynamic> payload) async {
    final response = await http.post(Uri.parse('$baseUrl${_teacherToolPath(section, subject, path)}'),
      headers: _headers, body: jsonEncode(payload)).timeout(const Duration(seconds: 8));
    final data = _decodeJsonMap(response);
    if (response.statusCode != 201 || data['id'] is! int) {
      final errors = data['errors'];
      if (errors is Map && errors.isNotEmpty) {
        final first = errors.values.first;
        if (first is List && first.isNotEmpty) throw Exception(first.first);
      }
      throw Exception(data['message'] ?? 'تعذر الحفظ');
    }
    return data['id'] as int;
  }

  String _schedulePath(int section, int subject) => '/teacher/sections/$section/subjects/$subject/schedule';

  Future<Map<String, dynamic>> fetchTeacherSchedule(int section, int subject) =>
      _fetchTeacher(_schedulePath(section, subject));

  Future<Map<String, dynamic>> fetchTeacherLesson(int section, int subject, int slot, String date) =>
      _fetchTeacher('${_schedulePath(section, subject)}/$slot/$date');

  Future<void> saveTeacherLesson(int section, int subject, int slot, String date, Map<String, dynamic> lesson) =>
      _writeSchedule('${_schedulePath(section, subject)}/$slot/$date', lesson);

  Future<Map<String, dynamic>> fetchAdminSchedule({int? branch, int? year, int? section}) {
    final params = {if (branch != null) 'branch': '$branch', if (year != null) 'year': '$year', if (section != null) 'section': '$section'};
    return _fetchTeacher(Uri(path: '/academic-schedule', queryParameters: params.isEmpty ? null : params).toString());
  }

  Future<void> createAcademicSlot(int section, Map<String, dynamic> fields) => _writeSchedule('/academic-schedule/sections/$section/slots', fields);
  Future<void> endAcademicSlot(int slot, String date) => _writeSchedule('/academic-schedule/slots/$slot/end', {'ends_before':date});
  Future<Map<String, dynamic>> fetchDailyAttendance(int section, String date, {bool duty = false}) =>
      _fetchTeacher(duty ? '/attendance-duty/sections/$section/$date' : '/academic-schedule/sections/$section/attendance/$date');
  Future<void> saveDailyAttendance(int section, String date, int revision, List<Map<String, dynamic>> marks, {bool duty = false}) =>
      _writeSchedule(duty ? '/attendance-duty/sections/$section/$date' : '/academic-schedule/sections/$section/attendance/$date', {'revision':revision,'marks':marks});
  Future<Map<String, dynamic>> fetchAttendanceDuties() => _fetchTeacher('/attendance-duty');
  Future<void> assignAttendanceDuty(int section, Map<String, dynamic> data) => _writeSchedule('/academic-schedule/sections/$section/duty', data);
  Future<void> endAttendanceDuty(int duty, String date) => _writeSchedule('/academic-schedule/duties/$duty/end', {'ends_before':date});

  Future<void> _writeSchedule(String path, Map<String, dynamic> fields) async {
    final response = await http.post(Uri.parse('$baseUrl$path'), headers: _headers, body: jsonEncode(fields)).timeout(const Duration(seconds: 8));
    if (response.statusCode != 200 && response.statusCode != 201) {
      final data = _decodeJsonMap(response);
      final errors = data['errors'];
      if (errors is Map && errors.isNotEmpty) {
        final first = errors.values.first;
        if (first is List && first.isNotEmpty) throw Exception(first.first);
      }
      throw Exception(data['message'] ?? 'تعذر الحفظ');
    }
  }

  String _coverPath(bool staff) => staff ? '/academic-cover' : '/teacher/cover';
  Future<Map<String, dynamic>> fetchCover({bool staff = false, String? date, int? branch, int page = 1}) => _fetchTeacher(Uri(path: _coverPath(staff), queryParameters: {
    if (date != null) 'date':date, if (branch != null) 'branch':'$branch', 'page':'$page',
  }).toString());
  Future<Map<String, dynamic>> fetchCoverOptions(int slot, String date, {String? swapDate}) => _fetchTeacher(Uri(path:'/teacher/cover/slots/$slot/$date', queryParameters: {if (swapDate != null) 'swap_date':swapDate}).toString());
  Future<int> createCover(Map<String, dynamic> payload) async => (await _writeResult('/teacher/cover/requests',payload))['id'] as int;
  Future<Map<String, dynamic>> fetchCoverRequest(int id, {bool staff = false}) => _fetchTeacher('${_coverPath(staff)}/requests/$id');
  Future<void> decideCover(int id, String action, int revision, {bool staff = false, String? reason}) => _writeResult('${_coverPath(staff)}/requests/$id/$action',{
    'revision':revision, if (reason != null) 'reason':reason,
  });
  Future<Map<String, dynamic>> fetchCoverLesson(int slot, String date) => _fetchTeacher('/teacher/cover/lessons/$slot/$date');
  Future<void> saveCoverLesson(int slot, String date, Map<String, dynamic> payload) => _writeResult('/teacher/cover/lessons/$slot/$date',payload);

  String _learningPath(int section, int subject) => '/teacher/sections/$section/subjects/$subject/learning';

  Future<Map<String, dynamic>> classroomTeacher(int section, int subject, {int? post, bool reviews = false, int page = 1}) => _fetchTeacher(Uri(path: '${_learningPath(section, subject)}${post == null ? '' : '/$post'}${reviews ? '/submissions' : ''}', queryParameters: {'page': '$page'}).toString());

  Future<Map<String, dynamic>> writeClassroomTeacher(int section, int subject, Map<String, dynamic> payload, {int? post, bool publish = false, int? submission}) async {
    final path = '${_learningPath(section, subject)}${post == null ? '' : '/$post'}${publish ? '/publish' : ''}${submission == null ? '' : '/submissions/$submission'}';
    final response = await http.post(Uri.parse('$baseUrl$path'), headers: _headers, body: jsonEncode(payload)).timeout(const Duration(seconds: 30));
    final data = _decodeJsonMap(response);
    if (response.statusCode == 200 || response.statusCode == 201) return data;
    final errors = data['errors'];
    if (errors is Map && errors.isNotEmpty && errors.values.first is List && (errors.values.first as List).isNotEmpty) {
      throw Exception((errors.values.first as List).first);
    }
    throw Exception(data['message'] ?? 'تعذر حفظ المحتوى.');
  }

  Future<Uint8List> classroomTeacherFile(int section, int subject, int post, {int? submission}) async {
    final path = '${_learningPath(section, subject)}/$post${submission == null ? '' : '/submissions/$submission'}/file';
    final response = await http.get(Uri.parse('$baseUrl$path'), headers: _headers).timeout(const Duration(seconds: 30));
    if (response.statusCode == 200) return response.bodyBytes;
    throw Exception('تعذر تنزيل المرفق.');
  }

  Future<Map<String, dynamic>> classroomLog({int? branch, int page = 1}) => _fetchTeacher(Uri(path: '/academic-learning/log', queryParameters: {if (branch != null) 'branch': '$branch', 'page': '$page'}).toString());

  String _teacherResultsPath(int section, int subject) => '/teacher/sections/$section/subjects/$subject/results';
  Future<Map<String, dynamic>> fetchTeacherResults(int section, int subject) => _fetchTeacher(_teacherResultsPath(section, subject));
  Future<int> createResultAssessment(int section, int subject, Map<String, dynamic> payload) async =>
      (await _writeResult(_teacherResultsPath(section, subject), payload))['id'] as int;
  String _resultSheetPath(int section, int subject, int assessment, bool admin) => admin
      ? '/academic-results/sections/$section/subjects/$subject/$assessment'
      : '${_teacherResultsPath(section, subject)}/$assessment';
  Future<Map<String, dynamic>> fetchResultSheet(int section, int subject, int assessment, {bool admin = false}) =>
      _fetchTeacher(_resultSheetPath(section, subject, assessment, admin));
  Future<void> writeResultSheet(int section, int subject, int assessment, String action, Map<String, dynamic> payload, {bool admin = false}) =>
      _writeResult('${_resultSheetPath(section, subject, assessment, admin)}/$action', payload);
  Future<Map<String, dynamic>> fetchExamRounds({int? branch, int? year, int? round, int? section, int page = 1}) => _fetchTeacher(Uri(path: '/academic-results', queryParameters: {
    if (branch != null) 'branch': '$branch', if (year != null) 'year': '$year', if (round != null) 'round': '$round', if (section != null) 'section': '$section', 'page': '$page',
  }).toString());
  Future<Map<String, dynamic>> fetchExamRoundStudents(int round, int section) => _fetchTeacher('/academic-results/rounds/$round/sections/$section/students');
  Future<Map<String, dynamic>> fetchSupervisorSections({int? branch, int? year}) => _fetchTeacher(Uri(path: '/supervisor-sections', queryParameters: {
    if (branch != null) 'branch': '$branch', if (year != null) 'year': '$year',
  }).toString());
  Future<void> writeSupervisorSections(String path, Map<String, dynamic> payload) => _writeResult('/supervisor-sections$path', payload);
  Future<Map<String, dynamic>> fetchExamRoundReport(int round, int section) => _fetchTeacher('/academic-results/rounds/$round/sections/$section/report');
  Future<int> createExamRound(Map<String, dynamic> payload) async => (await _writeResult('/academic-results/rounds', payload))['round'] as int;
  Future<void> updateExamRound(int round, List<String> subjects, int revision) => _writeResult('/academic-results/rounds/$round/plan', {'subjects':subjects,'revision':revision});
  Future<void> publishExamRound(int round, int revision) => _writeResult('/academic-results/rounds/$round/publish', {'confirm':true,'revision':revision});

  Future<Map<String, dynamic>> _writeResult(String path, Map<String, dynamic> payload) async {
    final response = await http.post(Uri.parse('$baseUrl$path'), headers: _headers, body: jsonEncode(payload)).timeout(const Duration(seconds: 12));
    final data = _decodeJsonMap(response);
    if (response.statusCode != 200 && response.statusCode != 201) {
      final errors = data['errors'];
      if (errors is Map && errors.isNotEmpty) {
        final first = errors.values.first;
        if (first is List && first.isNotEmpty) throw Exception(first.first);
      }
      throw Exception(data['message'] ?? 'تعذر الحفظ.');
    }
    return data;
  }

  // Institution Setup & Role Customization
  Future<Map<String, dynamic>> fetchSetupStatus() async {
    final res = await http.get(Uri.parse('$baseUrl/setup/status'), headers: _headers).timeout(const Duration(seconds: 6));
    if (res.statusCode == 200) return jsonDecode(res.body) as Map<String, dynamic>;
    throw Exception('تعذر جلب إعدادات المؤسسة');
  }

  Future<void> configureSetup({
    required String institutionName,
    String? logoUrl,
    String? examHeaderSubtitle,
  }) async {
    final res = await http
        .post(
          Uri.parse('$baseUrl/setup/configure'),
          headers: _headers,
          body: jsonEncode({
            'institution_name': institutionName,
            if (logoUrl != null && logoUrl.trim().isNotEmpty) 'logo_url': logoUrl.trim(),
            if (examHeaderSubtitle != null && examHeaderSubtitle.trim().isNotEmpty)
              'exam_header_subtitle': examHeaderSubtitle.trim(),
          }),
        )
        .timeout(const Duration(seconds: 6));
    if (res.statusCode != 200) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      throw Exception(decoded['message'] ?? 'تعذر حفظ الإعدادات');
    }
    institution = {
      ...?institution,
      'name': institutionName,
      'logo_url': logoUrl,
      'exam_header_subtitle': examHeaderSubtitle,
      'setup_completed': true,
    };
  }

  Future<void> updateRolePermissions(String roleCode, List<String> permissions) async {
    final res = await http
        .put(
          Uri.parse('$baseUrl/roles/$roleCode'),
          headers: _headers,
          body: jsonEncode({'permissions': permissions}),
        )
        .timeout(const Duration(seconds: 6));
    if (res.statusCode != 200) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      throw Exception(decoded['message'] ?? 'تعذر تحديث صلاحيات الدور');
    }
  }

  // Academic Catalog (Grades, Subjects, Teachers, Students, Fee Structures)
  Future<Map<String, dynamic>> fetchAcademicCatalog({int? branchId}) async {
    final uri = branchId != null
        ? Uri.parse('$baseUrl/academic-catalog?branch_id=$branchId')
        : Uri.parse('$baseUrl/academic-catalog');
    final res = await http.get(uri, headers: _headers).timeout(const Duration(seconds: 6));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 200) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر جلب القوائم المرجعية');
  }

  Future<void> createGrade(Map<String, dynamic> payload) async {
    final res = await http
        .post(Uri.parse('$baseUrl/grades'), headers: _headers, body: jsonEncode(payload))
        .timeout(const Duration(seconds: 6));
    if (res.statusCode != 201) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      throw Exception(decoded['message'] ?? 'تعذر إضافة الصف الدراسي');
    }
  }

  Future<Map<String, dynamic>> seedStandardGrades(int branchId) async {
    final res = await http
        .post(Uri.parse('$baseUrl/grades/seed-defaults'), headers: _headers, body: jsonEncode({'branch_id': branchId}))
        .timeout(const Duration(seconds: 6));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 201) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر إضافة الصفوف القياسية');
  }

  Future<void> deleteGrade(int id) async {
    final res = await http.delete(Uri.parse('$baseUrl/grades/$id'), headers: _headers).timeout(const Duration(seconds: 6));
    if (res.statusCode != 200) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      throw Exception(decoded['message'] ?? 'تعذر حذف الصف');
    }
  }

  Future<void> createSubject(Map<String, dynamic> payload) async {
    final res = await http
        .post(Uri.parse('$baseUrl/subjects'), headers: _headers, body: jsonEncode(payload))
        .timeout(const Duration(seconds: 6));
    if (res.statusCode != 201) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      throw Exception(decoded['message'] ?? 'تعذر إضافة المادة الدراسية');
    }
  }

  // Branches
  Future<List<Map<String, dynamic>>> fetchBranches() async {
    final res = await http.get(Uri.parse('$baseUrl/branches'), headers: _headers).timeout(const Duration(seconds: 6));
    if (res.statusCode == 200) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      return List<Map<String, dynamic>>.from(decoded['data'] as List);
    }
    throw Exception('تعذر جلب الأفرع');
  }

  Future<void> createBranch(Map<String, dynamic> payload) async {
    final res = await http
        .post(Uri.parse('$baseUrl/branches'), headers: _headers, body: jsonEncode(payload))
        .timeout(const Duration(seconds: 6));
    if (res.statusCode != 201) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      throw Exception(decoded['message'] ?? 'تعذر إضافة الفرع');
    }
  }

  // Fee Structures
  Future<List<Map<String, dynamic>>> fetchFeeStructures({int? branchId}) async {
    final uri = branchId != null
        ? Uri.parse('$baseUrl/fee-structures?branch_id=$branchId')
        : Uri.parse('$baseUrl/fee-structures');
    final res = await http.get(uri, headers: _headers).timeout(const Duration(seconds: 6));
    if (res.statusCode == 200) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      return List<Map<String, dynamic>>.from(decoded['data'] as List);
    }
    throw Exception('تعذر جلب هياكل الرسوم');
  }

  Future<void> createFeeStructure(Map<String, dynamic> payload) async {
    final res = await http
        .post(Uri.parse('$baseUrl/fee-structures'), headers: _headers, body: jsonEncode(payload))
        .timeout(const Duration(seconds: 6));
    if (res.statusCode != 201) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      throw Exception(decoded['message'] ?? 'تعذر حفظ هيكل الرسوم');
    }
  }

  // Students & Admissions
  Future<List<Map<String, dynamic>>> fetchStudents({int? branchId}) async {
    final uri = branchId != null
        ? Uri.parse('$baseUrl/students?branch_id=$branchId')
        : Uri.parse('$baseUrl/students');
    final res = await http.get(uri, headers: _headers).timeout(const Duration(seconds: 6));
    if (res.statusCode == 200) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      return List<Map<String, dynamic>>.from(decoded['data'] as List);
    }
    throw Exception('تعذر جلب الطلاب');
  }

  Future<List<String>> fetchAdmissionGrades(int branch) async {
    final response = await http.get(
      Uri.parse('$baseUrl/admissions/grades').replace(queryParameters: {'branch_id': '$branch'}),
      headers: _headers,
    ).timeout(const Duration(seconds: 6));
    final body = _admissionResponse(response, 'تعذر جلب الصفوف الدراسية.');
    return List<String>.from(body['data'] as List);
  }

  Future<List<Map<String, dynamic>>> searchAdmissionGuardians({
    required int branch,
    required String kind,
    required String query,
    required String country,
  }) async {
    final body = await _postAdmission('/admissions/guardian-search', {
      'branch_id': branch, 'kind': kind, 'query': query, 'country': country,
    }, 'تعذر البحث عن ولي الأمر.');
    return List<Map<String, dynamic>>.from(body['data'] as List);
  }

  Future<bool> previewAdmissionSiblings({
    required int branch,
    required String relationship,
    required String token,
  }) async {
    final body = await _postAdmission('/admissions/sibling-preview', {
      'branch_id': branch, 'relationship': relationship, 'token': token,
    }, 'تعذر التحقق من وجود إخوة.');
    return body['has_siblings'] as bool;
  }

  Future<Map<String, dynamic>> admitStudent(Map<String, dynamic> payload) =>
      _postAdmission('/students', payload, 'تعذر تسجيل الطالب.');

  Future<Map<String, dynamic>> _postAdmission(
    String path, Map<String, dynamic> payload, String fallback,
  ) async {
    final response = await http.post(
      Uri.parse('$baseUrl$path'), headers: _headers, body: jsonEncode(payload),
    ).timeout(const Duration(seconds: 12));
    return _admissionResponse(response, fallback);
  }

  Map<String, dynamic> _admissionResponse(http.Response response, String fallback) {
    if (response.statusCode == 200 || response.statusCode == 201) {
      final decoded = jsonDecode(response.body);
      if (decoded is Map<String, dynamic>) return decoded;
      throw const FormatException('Invalid admissions response');
    }
    String message = fallback;
    if (response.statusCode == 422) {
      final body = _decodeJsonMap(response);
      final errors = body['errors'];
      if (errors is Map) {
        final first = errors.values.whereType<List>().expand((x) => x.whereType<String>()).firstOrNull;
        message = first ?? fallback;
      } else if (body['message'] is String) {
        message = body['message'] as String;
      }
    } else if (response.statusCode == 429) {
      message = 'تمهل قليلاً ثم حاول مرة أخرى.';
    } else if (response.statusCode == 401 || response.statusCode == 403) {
      message = 'تحقق من تسجيل الدخول وصلاحية التسجيل في هذا الفرع.';
    } else if (response.statusCode == 404) {
      message = 'ميزة التسجيل الجديدة غير متاحة على الخادم حالياً.';
    }
    throw AdmissionApiError(response.statusCode, message);
  }

  Future<Map<String, dynamic>> resetStudentPortalAccounts(int studentId, {bool resetPasswords = true}) async {
    final res = await http
        .post(
          Uri.parse('$baseUrl/students/$studentId/portal-accounts'),
          headers: _headers,
          body: jsonEncode({'reset_passwords': resetPasswords}),
        )
        .timeout(const Duration(seconds: 6));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 200) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر تجهيز أو إعادة ضبط حسابات البوابة');
  }

  Future<Map<String, dynamic>> fetchStudentTransferDestinations(int studentId) async {
    final res = await http.get(Uri.parse('$baseUrl/students/$studentId/transfer-destinations'), headers: _headers)
        .timeout(const Duration(seconds: 6));
    final data = _decodeJsonMap(res, fallbackError: 'تعذر جلب الفروع للنقل');
    if (res.statusCode != 200) throw Exception(data['message'] ?? 'تعذر جلب الفروع للنقل');
    return data;
  }

  Future<void> transferStudent(int studentId, int targetBranchId,
      {int? expectedSourceBranchId}) async {
    final res = await http
        .post(
          Uri.parse('$baseUrl/students/$studentId/transfer'),
          headers: _headers,
          body: jsonEncode({
            'target_branch_id': targetBranchId,
            if (expectedSourceBranchId != null) 'expected_source_branch_id': expectedSourceBranchId,
          }),
        )
        .timeout(const Duration(seconds: 6));
    if (res.statusCode != 200) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      final errors = decoded['errors'];
      final first = errors is Map && errors.isNotEmpty ? errors.values.first : null;
      throw Exception(first is List && first.isNotEmpty ? first.first : decoded['message'] ?? 'تعذر نقل الطالب');
    }
  }

  // Invoices, Payments & Transfer Notices
  Future<List<Map<String, dynamic>>> fetchInvoices({int? branchId}) async {
    final uri = Uri.parse('$baseUrl/invoices').replace(queryParameters: {
      if (branchId != null) 'branch_id': '$branchId',
    });
    final res = await http.get(uri, headers: _headers).timeout(const Duration(seconds: 8));
    final page = _invoiceResponse(res);
    return List<Map<String, dynamic>>.from(page['data'] as List);
  }

  Future<Map<String, dynamic>> fetchInvoicePage({int? branchId, String query = '', String status = '', String? cursor}) async {
    final uri = Uri.parse('$baseUrl/invoices').replace(queryParameters: {
      if (branchId != null) 'branch_id': '$branchId',
      if (query.trim().isNotEmpty) 'q': query.trim(),
      if (status.isNotEmpty) 'status': status,
      'pagination': 'cursor',
      if (cursor != null) 'cursor': cursor,
    });
    final res = await http.get(uri, headers: _headers).timeout(const Duration(seconds: 8));
    return _invoiceResponse(res);
  }

  Future<Map<String, dynamic>> fetchInvoiceDetail(int id, {int? branchId}) async {
    final uri = Uri.parse('$baseUrl/invoices/$id').replace(queryParameters: {
      if (branchId != null) 'branch_id': '$branchId',
    });
    final res = await http.get(uri, headers: _headers).timeout(const Duration(seconds: 8));
    return _invoiceResponse(res);
  }

  Future<Map<String, dynamic>> createInvoice(int studentId, {
    int? feeStructureId, String? academicYear, bool includeTransport = false,
    bool draft = false, String? requestKey,
  }) => _invoiceMutation('invoices', {
    'student_id': studentId,
    if (feeStructureId != null) 'fee_structure_id': feeStructureId,
    if (academicYear != null) 'academic_year': academicYear,
    'include_transport': includeTransport,
    'draft': draft,
    if (requestKey != null) 'request_key': requestKey,
  });

  Future<Map<String, dynamic>> replaceAnnualDraftItems(int id, List<Map<String, String>> items) =>
      _invoiceMutation('invoices/$id/draft-items', {'items': items}, isPut: true);

  Future<Map<String, dynamic>> postAnnualDraft(int id) => _invoiceMutation('invoices/$id/post-draft', {});

  Future<Map<String, dynamic>> appendAnnualInvoiceItem(int id, Map<String, String> item) =>
      _invoiceMutation('invoices/$id/annual-items', item);

  Future<Map<String, dynamic>> creditInvoice(int id, Map<String, String> data) =>
      _invoiceMutation('invoices/$id/credit-note', data);

  Future<Map<String, dynamic>> resolveAnnualDuplicate(int id, String reason) =>
      _invoiceMutation('invoices/$id/resolve-annual-duplicate', {'reason': reason});

  Future<Map<String, dynamic>> fetchAnnualDuplicates(int branch, int page) async {
    final response = await http.get(Uri.parse('$baseUrl/invoices/annual-duplicates?branch_id=$branch&page=$page'), headers: _headers)
        .timeout(const Duration(seconds: 8));
    return _invoiceResponse(response);
  }

  Future<Map<String, dynamic>> _invoiceMutation(String path, Map<String, dynamic> data, {bool isPut = false}) async {
    final uri = Uri.parse('$baseUrl/$path');
    final body = jsonEncode(data);
    final response = await (isPut ? http.put(uri, headers: _headers, body: body) : http.post(uri, headers: _headers, body: body))
        .timeout(const Duration(seconds: 8));
    return _invoiceResponse(response);
  }

  Map<String, dynamic> _invoiceResponse(http.Response response) {
    final decoded = _decodeJsonMap(response, fallbackError: 'تعذر تنفيذ إجراء الفاتورة');
    if (response.statusCode == 200 || response.statusCode == 201) return decoded;
    final errors = decoded['errors'];
    if (errors is Map && errors.isNotEmpty) {
      final first = errors.values.first;
      if (first is List && first.isNotEmpty) throw Exception(first.first);
    }
    throw Exception(decoded['message'] ?? 'تعذر تنفيذ إجراء الفاتورة');
  }

  Future<Map<String, dynamic>> recordPayment(
    int invoiceId, {
    required String amount,
    required String channel,
    String? referenceNo,
  }) async {
    final res = await http
        .post(
          Uri.parse('$baseUrl/invoices/$invoiceId/payments'),
          headers: _headers,
          body: jsonEncode({
            'amount': amount,
            'payment_channel': channel,
            if (referenceNo != null && referenceNo.isNotEmpty) 'reference_no': referenceNo,
          }),
        )
        .timeout(const Duration(seconds: 6));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 201) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر تسجيل السداد');
  }

  Future<Map<String, dynamic>> submitStaffPaymentNotice({
    required int invoiceId,
    required String amount,
    required String referenceNo,
    String bankName = 'بنك الخرطوم - بنكك',
    String? receiptImageBase64,
  }) async {
    final res = await http
        .post(
          Uri.parse('$baseUrl/payment-notices'),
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
    if (res.statusCode == 201) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر رفع إشعار التحويل');
  }

  Future<Map<String, dynamic>> submitPaymentNotice({
    required int invoiceId,
    required String amount,
    required String referenceNo,
    String bankName = 'بنك الخرطوم - بنكك',
    String? receiptImageBase64,
  }) {
    return submitStaffPaymentNotice(
      invoiceId: invoiceId,
      amount: amount,
      referenceNo: referenceNo,
      bankName: bankName,
      receiptImageBase64: receiptImageBase64,
    );
  }

  Future<Uint8List> fetchPaymentNoticeReceiptBytes(int noticeId, {required int branchId}) async {
    final res = await http
        .get(
          Uri.parse('$baseUrl/payment-notices/$noticeId/receipt?branch_id=$branchId'),
          headers: {
            if (token != null) 'Authorization': 'Bearer $token',
          },
        )
        .timeout(const Duration(seconds: 15));
    if (res.statusCode == 200) return res.bodyBytes;
    throw Exception('تعذر تحميل صورة الإيصال');
  }

  Future<List<Map<String, dynamic>>> fetchPaymentNotices({int? branchId}) async {
    final uri = branchId != null
        ? Uri.parse('$baseUrl/payment-notices?branch_id=$branchId')
        : Uri.parse('$baseUrl/payment-notices');
    final res = await http.get(uri, headers: _headers).timeout(const Duration(seconds: 6));
    if (res.statusCode == 200) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      return List<Map<String, dynamic>>.from(decoded['data'] as List);
    }
    throw Exception('تعذر جلب إشعارات الدفع');
  }

  Future<Map<String, dynamic>> approvePaymentNotice(int noticeId, int statementId, {required int branchId, String? studentCredit}) =>
      _confirmBankMatch('payment-notices/$noticeId/approve', statementId, branchId, studentCredit);

  Future<Map<String, dynamic>> confirmBankPayment(int draftId, int statementId, {required int branchId, String? studentCredit}) =>
      _confirmBankMatch('bank-payments/$draftId/confirm', statementId, branchId, studentCredit);

  Future<Map<String, dynamic>> _confirmBankMatch(String path, int statementId, int branchId, String? studentCredit) async {
    final res = await http.post(Uri.parse('$baseUrl/$path'), headers: _headers,
        body: jsonEncode({'branch_id': branchId, 'statement_id': statementId, if (studentCredit != null) 'expected_student_credit': studentCredit})).timeout(const Duration(seconds: 6));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 200) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر تأكيد المطابقة');
  }

  Future<Map<String, dynamic>> confirmPaymentNoticeManually(int noticeId,
      {required int branchId, required String evidence, required String reason, String? accountRef, String? studentCredit}) =>
      _sendReconciliationAction('payment-notices/$noticeId/confirm-manually', {
        'branch_id': branchId,
        'evidence_source': evidence,
        'reason': reason,
        if (accountRef != null) 'bank_account_ref': accountRef,
        if (studentCredit != null) 'expected_student_credit': studentCredit,
      });

  Future<Map<String, dynamic>> linkManualBankPayment(int statementId, int paymentId, {required int branchId}) =>
      _sendReconciliationAction('bank-reconciliations/$statementId/link-payment', {'branch_id': branchId, 'payment_id': paymentId});

  Future<Map<String, dynamic>> _sendReconciliationAction(String path, Map<String, dynamic> payload) async {
    final res = await http.post(Uri.parse('$baseUrl/$path'), headers: _headers,
        body: jsonEncode(payload)).timeout(const Duration(seconds: 6));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 200) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر إكمال الإجراء');
  }

  Future<Map<String, dynamic>> analyzePaymentNoticeReceipt(int noticeId, {required int branchId}) async {
    final res = await http.post(Uri.parse('$baseUrl/payment-notices/$noticeId/analyze-receipt'),
      headers: _headers, body: jsonEncode({'branch_id': branchId})).timeout(const Duration(seconds: 16));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 200) return decoded;
    throw Exception(decoded['message'] ?? 'تعذرت القراءة الآلية للإيصال');
  }

  Future<void> rejectPaymentNotice(int noticeId, {required int branchId}) async {
    final res = await http.post(Uri.parse('$baseUrl/payment-notices/$noticeId/reject?branch_id=$branchId'), headers: _headers).timeout(const Duration(seconds: 6));
    if (res.statusCode != 200) throw Exception('تعذر رفض الإشعار');
  }

  Future<Map<String, dynamic>> fetchBankReconciliations({int? branchId}) async {
    final uri = branchId != null
        ? Uri.parse('$baseUrl/bank-reconciliations?branch_id=$branchId')
        : Uri.parse('$baseUrl/bank-reconciliations');
    final res = await http.get(uri, headers: _headers).timeout(const Duration(seconds: 6));
    if (res.statusCode == 200) return jsonDecode(res.body) as Map<String, dynamic>;
    throw Exception('تعذر جلب المطابقة البنكية');
  }

  Future<Map<String, dynamic>> importBankStatement(Map<String, dynamic> payload) async {
    final res = await http
        .post(Uri.parse('$baseUrl/bank-reconciliations/import'), headers: _headers, body: jsonEncode(payload))
        .timeout(const Duration(seconds: 6));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 201) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر استيراد كشف البنك');
  }

  // Attendance
  Future<List<Map<String, dynamic>>> fetchAttendances(String date, {int? branchId}) async {
    final uri = branchId != null
        ? Uri.parse('$baseUrl/attendances?date=$date&branch_id=$branchId')
        : Uri.parse('$baseUrl/attendances?date=$date');
    final res = await http.get(uri, headers: _headers).timeout(const Duration(seconds: 6));
    if (res.statusCode == 200) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      return List<Map<String, dynamic>>.from(decoded['data'] as List);
    }
    throw Exception('تعذر جلب سجل الحضور');
  }

  Future<Map<String, dynamic>> markAttendance(int studentId, String date, String status) async {
    final res = await http
        .post(
          Uri.parse('$baseUrl/attendances'),
          headers: _headers,
          body: jsonEncode({'student_id': studentId, 'attendance_date': date, 'status': status}),
        )
        .timeout(const Duration(seconds: 6));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 201) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر تسجيل الحضور');
  }

  // Staff Attendance
  Future<List<Map<String, dynamic>>> fetchEmployeeAttendances(String date, {int? branchId}) async {
    final uri = branchId != null
        ? Uri.parse('$baseUrl/employee-attendances?date=$date&branch_id=$branchId')
        : Uri.parse('$baseUrl/employee-attendances?date=$date');
    final res = await http.get(uri, headers: _headers).timeout(const Duration(seconds: 6));
    if (res.statusCode == 200) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      return List<Map<String, dynamic>>.from(decoded['data'] as List);
    }
    throw Exception('تعذر جلب سجل حضور الموظفين');
  }

  Future<Map<String, dynamic>> markEmployeeAttendance(
    int employeeId,
    String date,
    String status, {
    String? checkInAt,
    String? checkOutAt,
    String? notes,
  }) async {
    final res = await http
        .post(
          Uri.parse('$baseUrl/employee-attendances'),
          headers: _headers,
          body: jsonEncode({
            'employee_id': employeeId,
            'attendance_date': date,
            'status': status,
            if (checkInAt != null && checkInAt.isNotEmpty) 'check_in_at': checkInAt,
            if (checkOutAt != null && checkOutAt.isNotEmpty) 'check_out_at': checkOutAt,
            if (notes != null && notes.isNotEmpty) 'notes': notes,
          }),
        )
        .timeout(const Duration(seconds: 6));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 201) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر تسجيل حضور الموظف');
  }

  Future<Map<String, dynamic>> fetchBranchBarcode({int? branchId}) async {
    final uri = branchId != null
        ? Uri.parse('$baseUrl/employee-attendances/branch-barcode?branch_id=$branchId')
        : Uri.parse('$baseUrl/employee-attendances/branch-barcode');
    final res = await http.get(uri, headers: _headers).timeout(const Duration(seconds: 6));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 200) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر تحميل باركود الفرع والموظفين');
  }

  Future<Map<String, dynamic>> scanStaffBarcode({required String barcode, String cutoffTime = '08:15'}) async {
    final res = await http
        .post(
          Uri.parse('$baseUrl/employee-attendances/scan-barcode'),
          headers: _headers,
          body: jsonEncode({'barcode': barcode, 'cutoff_time': cutoffTime}),
        )
        .timeout(const Duration(seconds: 6));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 200 || res.statusCode == 201) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر مسح الباركود');
  }

  // Timetables
  Future<List<Map<String, dynamic>>> fetchTimetables({int? branchId}) async {
    final uri = branchId != null
        ? Uri.parse('$baseUrl/timetables?branch_id=$branchId')
        : Uri.parse('$baseUrl/timetables');
    final res = await http.get(uri, headers: _headers).timeout(const Duration(seconds: 6));
    if (res.statusCode == 200) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      return List<Map<String, dynamic>>.from(decoded['data'] as List);
    }
    throw Exception('تعذر جلب الجدول الدراسي');
  }

  Future<void> createTimetableSlot(Map<String, dynamic> payload) async {
    final res = await http
        .post(Uri.parse('$baseUrl/timetables'), headers: _headers, body: jsonEncode(payload))
        .timeout(const Duration(seconds: 6));
    if (res.statusCode != 201) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      throw Exception(decoded['message'] ?? 'تعذر حفظ الحصة');
    }
  }

  // Exams, Templates, Paper Builder & Certificates
  Future<List<Map<String, dynamic>>> fetchExams({int? branchId}) async {
    final uri = branchId != null
        ? Uri.parse('$baseUrl/exams?branch_id=$branchId')
        : Uri.parse('$baseUrl/exams');
    final res = await http.get(uri, headers: _headers).timeout(const Duration(seconds: 6));
    if (res.statusCode == 200) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      return List<Map<String, dynamic>>.from(decoded['data'] as List);
    }
    throw Exception('تعذر جلب الامتحانات');
  }

  Future<Map<String, dynamic>> createExam(Map<String, dynamic> payload) async {
    final res = await http
        .post(Uri.parse('$baseUrl/exams'), headers: _headers, body: jsonEncode(payload))
        .timeout(const Duration(seconds: 6));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 201) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر إنشاء الامتحان');
  }

  Future<Map<String, dynamic>> recordExamGrade(
    int examId, {
    required int studentId,
    required String subjectName,
    required double score,
  }) async {
    final res = await http
        .post(
          Uri.parse('$baseUrl/exams/$examId/grades'),
          headers: _headers,
          body: jsonEncode({'student_id': studentId, 'subject_name': subjectName, 'score': score}),
        )
        .timeout(const Duration(seconds: 6));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 201) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر رصد الدرجة');
  }

  Future<Map<String, dynamic>> fetchExamQuestions(int examId) async {
    final res = await http.get(Uri.parse('$baseUrl/exams/$examId/questions'), headers: _headers).timeout(const Duration(seconds: 6));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 200) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر جلب أسئلة الامتحان');
  }

  Future<void> addExamQuestion(int examId, Map<String, dynamic> payload) async {
    final res = await http
        .post(Uri.parse('$baseUrl/exams/$examId/questions'), headers: _headers, body: jsonEncode(payload))
        .timeout(const Duration(seconds: 6));
    if (res.statusCode != 201) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      throw Exception(decoded['message'] ?? 'تعذر إضافة السؤال');
    }
  }

  Future<Map<String, dynamic>> importQuestionsFromBank(int examId, List<int> questionIds, {double marks = 2}) async {
    final res = await http
        .post(
          Uri.parse('$baseUrl/exams/$examId/import-from-bank'),
          headers: _headers,
          body: jsonEncode({'question_ids': questionIds, 'marks': marks}),
        )
        .timeout(const Duration(seconds: 6));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 201) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر استيراد الأسئلة من البنك');
  }

  Future<void> deleteExamQuestion(int examId, int questionId) async {
    final res = await http
        .delete(Uri.parse('$baseUrl/exams/$examId/questions/$questionId'), headers: _headers)
        .timeout(const Duration(seconds: 6));
    if (res.statusCode != 200) {
      throw Exception('تعذر حذف السؤال');
    }
  }

  Future<Map<String, dynamic>> toggleExamPrintAccess(int examId, bool allow) async {
    final res = await http
        .post(
          Uri.parse('$baseUrl/exams/$examId/toggle-print'),
          headers: _headers,
          body: jsonEncode({'allow_exam_office_print': allow}),
        )
        .timeout(const Duration(seconds: 6));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 200) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر تحديث صلاحية مكتب الامتحانات');
  }

  Future<Map<String, dynamic>> fetchExamPaper(int examId, {bool includeAnswers = false}) async {
    final uri = Uri.parse('$baseUrl/exams/$examId/paper${includeAnswers ? '?include_answers=1' : ''}');
    final res = await http.get(uri, headers: _headers).timeout(const Duration(seconds: 6));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 200) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر تجهيز ورقة الامتحان');
  }

  Future<Map<String, dynamic>> fetchStudentCertificate(int studentId) async {
    final res = await http.get(Uri.parse('$baseUrl/students/$studentId/certificate'), headers: _headers).timeout(const Duration(seconds: 6));
    if (res.statusCode == 200) return jsonDecode(res.body) as Map<String, dynamic>;
    throw Exception('تعذر إصدار الشهادة');
  }

  // Courses, Lessons & Assignments
  Future<List<Map<String, dynamic>>> fetchCourses({int? branchId}) async {
    final uri = branchId != null
        ? Uri.parse('$baseUrl/courses?branch_id=$branchId')
        : Uri.parse('$baseUrl/courses');
    final res = await http.get(uri, headers: _headers).timeout(const Duration(seconds: 6));
    if (res.statusCode == 200) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      return List<Map<String, dynamic>>.from(decoded['data'] as List);
    }
    throw Exception('تعذر جلب المقررات');
  }

  Future<void> createCourse(Map<String, dynamic> payload) async {
    final res = await http
        .post(Uri.parse('$baseUrl/courses'), headers: _headers, body: jsonEncode(payload))
        .timeout(const Duration(seconds: 6));
    if (res.statusCode != 201) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      throw Exception(decoded['message'] ?? 'تعذر إضافة المادة');
    }
  }

  Future<void> addLesson(int courseId, Map<String, dynamic> payload) async {
    final res = await http
        .post(Uri.parse('$baseUrl/courses/$courseId/lessons'), headers: _headers, body: jsonEncode(payload))
        .timeout(const Duration(seconds: 6));
    if (res.statusCode != 201) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      throw Exception(decoded['message'] ?? 'تعذر إضافة الدرس');
    }
  }

  Future<void> addAssignment(
    int courseId,
    Map<String, dynamic> payload, {
    String? attachmentBase64,
    String? attachmentName,
  }) async {
    final body = <String, dynamic>{
      ...payload,
      if (attachmentBase64 != null && attachmentBase64.isNotEmpty) 'attachment_base64': attachmentBase64,
      if (attachmentName != null && attachmentName.isNotEmpty) 'attachment_name': attachmentName,
    };
    final res = await http
        .post(Uri.parse('$baseUrl/courses/$courseId/assignments'), headers: _headers, body: jsonEncode(body))
        .timeout(Duration(seconds: attachmentBase64 != null && attachmentBase64.isNotEmpty ? 25 : 6));
    if (res.statusCode != 201) {
      final decoded = _decodeJsonMap(res, fallbackError: 'تعذر إضافة الواجب');
      throw Exception(decoded['message'] ?? 'تعذر إضافة الواجب');
    }
  }

  Future<Uint8List> downloadCourseMaterialBytes(int courseId, int materialId) async {
    final res = await http
        .get(
          Uri.parse('$baseUrl/courses/$courseId/materials/$materialId/download'),
          headers: {if (token != null) 'Authorization': 'Bearer $token'},
        )
        .timeout(const Duration(seconds: 25));
    if (res.statusCode == 200) return res.bodyBytes;
    throw Exception('تعذر تنزيل ملف المذكرة');
  }

  Future<Uint8List> downloadAssignmentAttachmentBytes(int courseId, int assignmentId) async {
    final res = await http
        .get(
          Uri.parse('$baseUrl/courses/$courseId/assignments/$assignmentId/attachment'),
          headers: {if (token != null) 'Authorization': 'Bearer $token'},
        )
        .timeout(const Duration(seconds: 25));
    if (res.statusCode == 200) return res.bodyBytes;
    throw Exception('تعذر تنزيل مرفق الواجب');
  }

  Future<List<Map<String, dynamic>>> fetchAssignmentSubmissions(int courseId, int assignmentId) async {
    final res = await http
        .get(Uri.parse('$baseUrl/courses/$courseId/assignments/$assignmentId/submissions'), headers: _headers)
        .timeout(const Duration(seconds: 8));
    final decoded = _decodeJsonMap(res, fallbackError: 'تعذر جلب تسليمات الطلاب');
    if (res.statusCode == 200) {
      final list = decoded['data'] ?? decoded['submissions'] ?? const [];
      return List<Map<String, dynamic>>.from(list as List);
    }
    throw Exception(decoded['message'] ?? 'تعذر جلب تسليمات الطلاب');
  }

  Future<Uint8List> downloadSubmissionBytes(int courseId, int assignmentId, int submissionId) async {
    final res = await http
        .get(
          Uri.parse('$baseUrl/courses/$courseId/assignments/$assignmentId/submissions/$submissionId/download'),
          headers: {if (token != null) 'Authorization': 'Bearer $token'},
        )
        .timeout(const Duration(seconds: 25));
    if (res.statusCode == 200) return res.bodyBytes;
    throw Exception('تعذر تنزيل ملف تسليم الطالب');
  }

  Future<Map<String, dynamic>> uploadCoursePdf({
    required int courseId,
    required String title,
    required String fileName,
    required List<int> bytes,
  }) async {
    final res = await http
        .post(
          Uri.parse('$baseUrl/courses/$courseId/materials'),
          headers: _headers,
          body: jsonEncode({
            'title': title,
            'file_name': fileName,
            'pdf_base64': base64Encode(bytes),
          }),
        )
        .timeout(const Duration(seconds: 25));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 201) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر رفع ملف PDF');
  }

  // Behavior, Question Bank & Transport
  Future<List<Map<String, dynamic>>> fetchBehaviors({int? branchId}) async {
    final uri = branchId != null
        ? Uri.parse('$baseUrl/behaviors?branch_id=$branchId')
        : Uri.parse('$baseUrl/behaviors');
    final res = await http.get(uri, headers: _headers).timeout(const Duration(seconds: 6));
    if (res.statusCode == 200) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      return List<Map<String, dynamic>>.from(decoded['data'] as List);
    }
    throw Exception('تعذر جلب السلوك');
  }

  Future<void> recordBehavior(Map<String, dynamic> payload) async {
    final res = await http.post(Uri.parse('$baseUrl/behaviors'), headers: _headers, body: jsonEncode(payload)).timeout(const Duration(seconds: 6));
    if (res.statusCode != 201) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      throw Exception(decoded['message'] ?? 'تعذر تسجيل الملاحظة');
    }
  }

  Future<List<Map<String, dynamic>>> fetchQuestions({int? branchId}) async {
    final uri = branchId != null
        ? Uri.parse('$baseUrl/question-bank?branch_id=$branchId')
        : Uri.parse('$baseUrl/question-bank');
    final res = await http.get(uri, headers: _headers).timeout(const Duration(seconds: 6));
    if (res.statusCode == 200) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      return List<Map<String, dynamic>>.from(decoded['data'] as List);
    }
    throw Exception('تعذر جلب بنك الأسئلة');
  }

  Future<void> createQuestion(Map<String, dynamic> payload) async {
    final res = await http.post(Uri.parse('$baseUrl/question-bank'), headers: _headers, body: jsonEncode(payload)).timeout(const Duration(seconds: 6));
    if (res.statusCode != 201) throw Exception('تعذر حفظ السؤال');
  }

  Future<List<Map<String, dynamic>>> fetchTransportRoutes({int? branchId}) async {
    final uri = branchId != null
        ? Uri.parse('$baseUrl/transport-routes?branch_id=$branchId')
        : Uri.parse('$baseUrl/transport-routes');
    final res = await http.get(uri, headers: _headers).timeout(const Duration(seconds: 6));
    if (res.statusCode == 200) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      return List<Map<String, dynamic>>.from(decoded['data'] as List);
    }
    throw Exception('تعذر جلب خطوط الترحيل');
  }

  Future<void> createTransportRoute(Map<String, dynamic> payload) async {
    final res = await http.post(Uri.parse('$baseUrl/transport-routes'), headers: _headers, body: jsonEncode(payload)).timeout(const Duration(seconds: 6));
    if (res.statusCode != 201) throw Exception('تعذر إضافة الخط');
  }

  // HR, Payroll & Fiscal Closing
  Future<List<Map<String, dynamic>>> fetchEmployees({int? branchId}) async {
    final uri = branchId != null
        ? Uri.parse('$baseUrl/employees?branch_id=$branchId')
        : Uri.parse('$baseUrl/employees');
    final res = await http.get(uri, headers: _headers).timeout(const Duration(seconds: 6));
    if (res.statusCode == 200) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      return List<Map<String, dynamic>>.from(decoded['data'] as List);
    }
    throw Exception('تعذر جلب الموظفين');
  }

  Future<List<Map<String, dynamic>>> fetchAssignableRoles() async {
    final res = await http.get(Uri.parse('$baseUrl/employees/roles'), headers: _headers).timeout(const Duration(seconds: 6));
    if (res.statusCode == 200) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      return List<Map<String, dynamic>>.from(decoded['data'] as List);
    }
    throw Exception('تعذر جلب الأدوار الوظيفية');
  }

  Future<Map<String, dynamic>> createEmployee(Map<String, dynamic> payload) async {
    final res = await http
        .post(Uri.parse('$baseUrl/employees'), headers: _headers, body: jsonEncode(payload))
        .timeout(const Duration(seconds: 6));
    if (res.statusCode != 201) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      throw Exception(decoded['message'] ?? 'تعذر حفظ ملف الموظف');
    }
    return _decodeJsonMap(res);
  }

  // Financial Settings & Reports
  Future<Map<String, dynamic>> fetchFinancialSettings({int? branchId}) async {
    final uri = branchId != null
        ? Uri.parse('$baseUrl/financial-settings?branch_id=$branchId')
        : Uri.parse('$baseUrl/financial-settings');
    final res = await http.get(uri, headers: _headers).timeout(const Duration(seconds: 6));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 200) {
      return Map<String, dynamic>.from(decoded['settings'] as Map? ?? {});
    }
    throw Exception(decoded['message'] ?? 'تعذر جلب الإعدادات المالية');
  }

  Future<Map<String, dynamic>> updateFinancialSettings(Map<String, dynamic> payload) async {
    final res = await http
        .put(Uri.parse('$baseUrl/financial-settings'), headers: _headers, body: jsonEncode(payload))
        .timeout(const Duration(seconds: 6));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 200) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر حفظ الإعدادات المالية');
  }

  Future<Map<String, dynamic>> fetchReports({int? branchId, String? fromDate, String? toDate}) async {
    final params = <String, String>{};
    if (branchId != null) params['branch_id'] = branchId.toString();
    if (fromDate != null && fromDate.isNotEmpty) params['from_date'] = fromDate;
    if (toDate != null && toDate.isNotEmpty) params['to_date'] = toDate;
    final uri = Uri.parse('$baseUrl/reports/overview').replace(queryParameters: params.isEmpty ? null : params);
    final res = await http.get(uri, headers: _headers).timeout(const Duration(seconds: 8));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 200) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر جلب التقارير');
  }

  Future<String> exportReportHtml({int? branchId, String? fromDate, String? toDate}) async {
    final params = <String, String>{};
    if (branchId != null) params['branch_id'] = branchId.toString();
    if (fromDate != null && fromDate.isNotEmpty) params['from_date'] = fromDate;
    if (toDate != null && toDate.isNotEmpty) params['to_date'] = toDate;
    final uri = Uri.parse('$baseUrl/reports/export').replace(queryParameters: params.isEmpty ? null : params);
    final res = await http.get(uri, headers: _headers).timeout(const Duration(seconds: 8));
    if (res.statusCode == 200) return res.body;
    throw Exception('تعذر تصدير التقرير');
  }

  Future<Map<String, dynamic>> fetchReportAiInsights({
    int? branchId,
    String? fromDate,
    String? toDate,
  }) async {
    final res = await http
        .post(
          Uri.parse('$baseUrl/reports/ai-insights'),
          headers: _headers,
          body: jsonEncode({
            if (branchId != null) 'branch_id': branchId,
            if (fromDate != null && fromDate.isNotEmpty) 'from_date': fromDate,
            if (toDate != null && toDate.isNotEmpty) 'to_date': toDate,
          }),
        )
        .timeout(const Duration(seconds: 45));
    final decoded = _decodeJsonMap(res, fallbackError: 'تعذر جلب تحليل الذكاء الاصطناعي');
    if (res.statusCode == 200) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر جلب تحليل الذكاء الاصطناعي');
  }

  Future<List<Map<String, dynamic>>> fetchPayrolls({int? branchId}) async {
    final uri = branchId != null
        ? Uri.parse('$baseUrl/payrolls?branch_id=$branchId')
        : Uri.parse('$baseUrl/payrolls');
    final res = await http.get(uri, headers: _headers).timeout(const Duration(seconds: 6));
    if (res.statusCode == 200) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      return List<Map<String, dynamic>>.from(decoded['data'] as List);
    }
    throw Exception('تعذر جلب مسيرات الرواتب');
  }

  Future<Map<String, dynamic>> fetchPayrollDetails(int payrollRunId) async {
    final res = await http.get(Uri.parse('$baseUrl/payrolls/$payrollRunId'), headers: _headers).timeout(const Duration(seconds: 6));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 200) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر جلب تفاصيل مسير الرواتب');
  }

  Future<Map<String, dynamic>> generatePayroll(
    int branchId,
    String month, {
    double extraAllowance = 0,
    double extraDeduction = 0,
  }) async {
    final res = await http
        .post(
          Uri.parse('$baseUrl/payrolls/generate'),
          headers: _headers,
          body: jsonEncode({
            'branch_id': branchId,
            'payroll_month': month,
            'default_allowance': extraAllowance,
            'default_deduction': extraDeduction,
          }),
        )
        .timeout(const Duration(seconds: 6));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 201) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر إصدار مسير الرواتب');
  }

  Future<List<Map<String, dynamic>>> fetchFiscalClosings({int? branchId}) async {
    final uri = branchId != null
        ? Uri.parse('$baseUrl/fiscal-closings?branch_id=$branchId')
        : Uri.parse('$baseUrl/fiscal-closings');
    final res = await http.get(uri, headers: _headers).timeout(const Duration(seconds: 6));
    if (res.statusCode == 200) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      return List<Map<String, dynamic>>.from(decoded['period_locks'] as List? ?? []);
    }
    throw Exception('تعذر جلب أقفال الترحيل');
  }

  Future<Map<String, dynamic>> lockFiscalPeriod(int branchId, String throughDate, String reason) async {
    final res = await http.post(
      Uri.parse('$baseUrl/fiscal-closings/lock-period'),
      headers: _headers,
      body: jsonEncode({'branch_id': branchId, 'locked_through': throughDate, 'reason': reason, 'reconciliations_reviewed': true}),
    ).timeout(const Duration(seconds: 6));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 201) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر قفل الفترة');
  }

  // Inventory & Custodies
  Future<List<Map<String, dynamic>>> fetchInventoryItems({int? branchId}) async {
    final uri = branchId != null
        ? Uri.parse('$baseUrl/inventory/items?branch_id=$branchId')
        : Uri.parse('$baseUrl/inventory/items');
    final res = await http.get(uri, headers: _headers).timeout(const Duration(seconds: 6));
    if (res.statusCode == 200) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      return List<Map<String, dynamic>>.from(decoded['data'] as List);
    }
    throw Exception('تعذر جلب المخزون');
  }

  Future<void> createInventoryItem(Map<String, dynamic> payload) async {
    final res = await http
        .post(Uri.parse('$baseUrl/inventory/items'), headers: _headers, body: jsonEncode(payload))
        .timeout(const Duration(seconds: 6));
    if (res.statusCode != 201) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      throw Exception(decoded['message'] ?? 'تعذر إضافة الصنف');
    }
  }

  Future<void> issueInventoryItem(int itemId, int quantity) async {
    final res = await http
        .post(
          Uri.parse('$baseUrl/inventory/items/$itemId/issue'),
          headers: _headers,
          body: jsonEncode({'quantity': quantity}),
        )
        .timeout(const Duration(seconds: 6));
    if (res.statusCode != 200) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      throw Exception(decoded['message'] ?? 'تعذر صرف الكمية');
    }
  }

  Future<List<Map<String, dynamic>>> fetchCustodies({int? branchId}) async {
    final uri = branchId != null
        ? Uri.parse('$baseUrl/inventory/custodies?branch_id=$branchId')
        : Uri.parse('$baseUrl/inventory/custodies');
    final res = await http.get(uri, headers: _headers).timeout(const Duration(seconds: 6));
    if (res.statusCode == 200) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      return List<Map<String, dynamic>>.from(decoded['data'] as List);
    }
    throw Exception('تعذر جلب العهد');
  }

  Future<void> assignCustody(Map<String, dynamic> payload) async {
    final res = await http
        .post(Uri.parse('$baseUrl/inventory/custodies'), headers: _headers, body: jsonEncode(payload))
        .timeout(const Duration(seconds: 6));
    if (res.statusCode != 201) {
      final decoded = jsonDecode(res.body) as Map<String, dynamic>;
      throw Exception(decoded['message'] ?? 'تعذر إسناد العهدة');
    }
  }

  Future<void> returnCustody(int custodyId) async {
    final res = await http
        .post(Uri.parse('$baseUrl/inventory/custodies/$custodyId/return'), headers: _headers)
        .timeout(const Duration(seconds: 6));
    if (res.statusCode != 200) {
      throw Exception('تعذر إرجاع العهدة');
    }
  }

  // AI Assistant (Gemini Backend Proxy + Queue + Cache + EDoS Guards)
  Future<Map<String, dynamic>> fetchAiGenerations({int? courseId}) async {
    final uri = courseId != null
        ? Uri.parse('$baseUrl/ai/generations?course_id=$courseId')
        : Uri.parse('$baseUrl/ai/generations');
    final res = await http.get(uri, headers: _headers).timeout(const Duration(seconds: 8));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 200) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر جلب سجلات المساعد الذكي');
  }

  Future<List<Map<String, dynamic>>> fetchCourseVisuals(int courseId) async {
    final res = await http
        .get(Uri.parse('$baseUrl/courses/$courseId/visuals'), headers: _headers)
        .timeout(const Duration(seconds: 8));
    final decoded = _decodeJsonMap(res, fallbackError: 'تعذر جلب الوسائط البصرية للمقرر');
    if (res.statusCode == 200) {
      final list = decoded['data'] ?? decoded['visuals'] ?? const [];
      return List<Map<String, dynamic>>.from(list as List);
    }
    throw Exception(decoded['message'] ?? 'تعذر جلب الوسائط البصرية للمقرر');
  }

  Future<Uint8List> fetchCourseVisualImageBytes(int courseId, int visualId) async {
    final res = await http
        .get(
          Uri.parse('$baseUrl/courses/$courseId/visuals/$visualId/image'),
          headers: {
            if (token != null) 'Authorization': 'Bearer $token',
          },
        )
        .timeout(const Duration(seconds: 15));
    if (res.statusCode == 200) return res.bodyBytes;
    throw Exception('تعذر تحميل صورة المورد البصري');
  }

  Future<Map<String, dynamic>> requestAiGeneration({
    required int courseId,
    int? lessonId,
    int? materialId,
    required String actionType,
    String? sourceText,
    int questionCount = 5,
    int? pageFrom,
    int? pageTo,
  }) async {
    final client = http.Client();
    try {
      final res = await client
          .post(
            Uri.parse('$baseUrl/ai/generate'),
            headers: _headers,
            body: jsonEncode({
              'course_id': courseId,
              if (lessonId != null) 'lesson_id': lessonId,
              if (materialId != null) 'material_id': materialId,
              'action_type': actionType,
              if (sourceText != null && sourceText.trim().isNotEmpty) 'source_text': sourceText.trim(),
              'question_count': questionCount,
              if (pageFrom != null) 'page_from': pageFrom,
              if (pageTo != null) 'page_to': pageTo,
            }),
          )
          .timeout(const Duration(seconds: 70));
      final decoded = _decodeJsonMap(res, fallbackError: 'تعذر تنفيذ طلب الذكاء الاصطناعي');
      if (res.statusCode == 200 || res.statusCode == 201 || res.statusCode == 202) {
        return decoded;
      }
      throw Exception(decoded['message'] ?? 'تعذر تنفيذ طلب الذكاء الاصطناعي');
    } on TimeoutException {
      throw Exception('استغرقت معالجة الذكاء الاصطناعي وقتاً أطول من المتوقع. يرجى المحاولة مرة أخرى.');
    } finally {
      client.close();
    }
  }

  Future<Map<String, dynamic>> fetchAiGeneration(int id) async {
    final res = await http.get(Uri.parse('$baseUrl/ai/generations/$id'), headers: _headers).timeout(const Duration(seconds: 8));
    final decoded = _decodeJsonMap(res, fallbackError: 'تعذر متابعة حالة الطلب');
    if (res.statusCode == 200) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر متابعة حالة الطلب');
  }

  Future<Map<String, dynamic>> approveAiGeneration(
    int id, {
    int? examId,
    int? lessonId,
    bool saveToBank = false,
  }) async {
    final res = await http
        .post(
          Uri.parse('$baseUrl/ai/generations/$id/approve'),
          headers: _headers,
          body: jsonEncode({
            if (examId != null) 'exam_id': examId,
            if (lessonId != null) 'lesson_id': lessonId,
            if (saveToBank) 'save_to_bank': true,
          }),
        )
        .timeout(const Duration(seconds: 8));
    final decoded = jsonDecode(res.body) as Map<String, dynamic>;
    if (res.statusCode == 200) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر اعتماد المسودة');
  }

  Future<void> rejectAiGeneration(int id) async {
    final res = await http.post(Uri.parse('$baseUrl/ai/generations/$id/reject'), headers: _headers).timeout(const Duration(seconds: 6));
    if (res.statusCode != 200) throw Exception('تعذر رفض المسودة');
  }

  Future<Map<String, dynamic>> fetchAuditLogs({int? branchId, String? search}) async {
    final params = <String, String>{};
    if (branchId != null) params['branch_id'] = branchId.toString();
    if (search != null && search.trim().isNotEmpty) params['search'] = search.trim();
    final uri = Uri.parse('$baseUrl/audit-logs').replace(queryParameters: params.isEmpty ? null : params);
    final res = await http.get(uri, headers: _headers).timeout(const Duration(seconds: 8));
    final decoded = _decodeJsonMap(res, fallbackError: 'تعذر جلب سجل المراجعة');
    if (res.statusCode == 200) return decoded;
    throw Exception(decoded['message'] ?? 'تعذر جلب سجل المراجعة');
  }
}
