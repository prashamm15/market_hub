import 'dart:io';

import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:get/get.dart';
import 'package:hive_flutter/hive_flutter.dart';
import 'package:market_hub_new/core/services/admin_api_service.dart';
import 'package:market_hub_new/core/storage/local_storage.dart';
import 'package:market_hub_new/features/auth/login/controller/login_controller.dart';

/// Fails every request the way an expired server certificate does.
class _ExpiredCertClient implements HttpClient {
  @override
  Future<HttpClientRequest> openUrl(String method, Uri url) async =>
      throw const HandshakeException('CERTIFICATE_VERIFY_FAILED');

  @override
  dynamic noSuchMethod(Invocation invocation) => null;
}

class _ExpiredCertOverrides extends HttpOverrides {
  @override
  HttpClient createHttpClient(SecurityContext? context) => _ExpiredCertClient();
}

class _RejectingApi extends AdminApiService {
  @override
  Future<Map<String, dynamic>> login({
    required String email,
    required String pin,
  }) async =>
      {'success': false, 'error': 'Invalid PIN', 'unreachable': false};
}

void main() {
  late Directory tmp;

  setUpAll(() async {
    tmp = await Directory.systemTemp.createTemp('mh_login_test');
    Hive.init(tmp.path);
    FlutterSecureStorage.setMockInitialValues({});
    await LocalStorage.init();
  });

  tearDownAll(() async {
    await Hive.close();
    await tmp.delete(recursive: true);
  });

  setUp(() async {
    Get.reset();
    await LocalStorage.clearLockout();
  });

  LoginController controllerFor(AdminApiService api) {
    Get.put<AdminApiService>(api);
    return LoginController()
      ..emailController.text = 'nobody@example.invalid'
      ..pinController.text = '0000';
  }

  test('server certificate failure is explained and costs no attempt', () async {
    await HttpOverrides.runWithHttpOverrides(() async {
      final controller = controllerFor(await AdminApiService().init());

      await controller.login();

      expect(controller.errorMessage.value,
          startsWith('Cannot connect securely'));
      expect(controller.failedAttempts.value, 0);
      expect(await LocalStorage.getFailedAttempts(), 0);
    }, _ExpiredCertOverrides());
  });

  test('a PIN the server rejects still counts towards lockout', () async {
    final controller = controllerFor(_RejectingApi());

    await controller.login();

    expect(controller.errorMessage.value, 'Invalid PIN');
    expect(controller.failedAttempts.value, 1);
  });
}
