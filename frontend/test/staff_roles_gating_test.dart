import 'package:edu_erp_frontend/services/api_client.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  setUp(() {
    ApiClient.instance.currentUser = null;
  });

  test('assigned roles are added to the primary role', () {
    ApiClient.instance.currentUser = {
      'role': 'accountant',
      'roles': ['exam_office'],
    };

    expect(ApiClient.instance.roles, ['accountant', 'exam_office']);
    expect(ApiClient.instance.hasRole('exam_office'), isTrue);
    expect(
      ApiClient.instance.hasAnyRole(const ['teacher', 'exam_office']),
      isTrue,
    );
    expect(ApiClient.instance.hasRole('academic_supervisor'), isFalse);
  });

  test('a single role account keeps working without a roles list', () {
    ApiClient.instance.currentUser = {'role': 'branch_director'};

    expect(ApiClient.instance.roles, ['branch_director']);
    expect(ApiClient.instance.hasAnyRole(const ['branch_director']), isTrue);
    expect(ApiClient.instance.hasRole('super_admin'), isFalse);
  });

  test('the primary role is not duplicated when it is also assigned', () {
    ApiClient.instance.currentUser = {
      'role': 'academic_supervisor',
      'roles': ['academic_supervisor', 'exam_office'],
    };

    expect(ApiClient.instance.roles, ['academic_supervisor', 'exam_office']);
  });

  test('a signed out account has no roles', () {
    expect(ApiClient.instance.roles, isEmpty);
    expect(ApiClient.instance.hasRole('teacher'), isFalse);
  });
}
