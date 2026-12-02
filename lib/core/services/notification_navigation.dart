import 'package:flutter/material.dart';
import 'package:get/get.dart';
import '../../features/navigation/controller/navigation_controller.dart';
import '../../features/alerts/controller/alerts_controller.dart';
import '../../features/future/controller/future_controller.dart';
import '../../features/spot_price/controller/spot_price_controller.dart';

String? _pendingType;
Map<String, dynamic>? _pendingData;
String? _pendingTitle;
bool _hasPending = false;

/// The city a price-alert notification is about. Taken from the payload when
/// it carries one; otherwise from the title, which the server words as
/// "<City> Price Update" (e.g. "Pune Price Update", "Bme Price Update").
String cityForPriceAlert(Map<String, dynamic>? data, String? title) {
  final fromData = data?['city']?.toString().trim() ?? '';
  if (fromData.isNotEmpty) return fromData;
  final match = RegExp(r'^(.+?)\s+Price Update\s*$', caseSensitive: false)
      .firstMatch(title?.trim() ?? '');
  return match?.group(1)?.trim() ?? '';
}

/// Drops any tap that was waiting for the main screen (e.g. the user ended up
/// on the login screen instead, so it must not fire after a later login).
void clearPendingNotificationNavigation() {
  _hasPending = false;
  _pendingType = null;
  _pendingData = null;
  _pendingTitle = null;
}

/// Called by the main screen once its controllers exist. Applies a tap that
/// arrived earlier, while the app was still cold-starting.
void consumePendingNotificationNavigation() {
  if (!_hasPending) return;
  final type = _pendingType;
  final data = _pendingData;
  final title = _pendingTitle;
  clearPendingNotificationNavigation();
  _navigate(type, data, title: title, alreadyOnMain: true);
}

/// Single place that decides where a notification's source screen is,
/// shared by a push-notification tap (FirebaseMessagingService, where
/// [type]/[data] come straight off the FCM payload) and an in-app tap on a
/// row in the Notifications list (NotificationsController, where they come
/// from the stored NotificationModel). Keeping one function means both
/// cannot silently drift apart on where a given notification type goes.
///
/// On a cold start (app was killed) FCM hands us the tapped notification
/// before the splash screen has finished, and the splash then rebuilds the
/// main screen with default state — which wiped whatever this function had
/// just selected and left the user on the plain Spot tab. So when the main
/// screen isn't up yet, the tap is parked and replayed by
/// [consumePendingNotificationNavigation] once it is.
void navigateForNotificationType(String? type, {Map<String, dynamic>? data, String? title}) {
  const authScreens = {'approval'};
  if (!authScreens.contains(type) && !Get.isRegistered<NavigationController>()) {
    _pendingType = type;
    _pendingData = data;
    _pendingTitle = title;
    _hasPending = true;
    debugPrint('Notification navigation parked until main screen is ready: type=$type');
    return;
  }
  _navigate(type, data, title: title);
}

/// Futures tab sub-tab indexes: London 0, China 1, COMEX 2, FX 3, Reference 4,
/// Warehouse 5, Settlement 6 (FutureController.tabs).
void _openFuture(int subTab) {
  Get.find<NavigationController>().changePage(1);
  if (Get.isRegistered<FutureController>()) {
    Get.find<FutureController>().selectedTabIndex.value = subTab;
  }
}

void _openTab(bool alreadyOnMain, void Function() apply) {
  if (alreadyOnMain) {
    // Controllers were just created by NavigationBinding; let the first
    // frame (and the spot sheet's own initial load) settle before selecting.
    Future.delayed(const Duration(milliseconds: 300), apply);
    return;
  }

  if (Get.isRegistered<NavigationController>()) {
    // The app is already running: the main screen (and every tab's controller
    // with its data) still exists underneath whatever is on top. Go back to it
    // and select on those live controllers. Rebuilding main here with
    // offAllNamed would replace them with fresh default ones, throwing away
    // the city/sub-tab chosen for this notification.
    Get.until((route) => route.settings.name == '/main' || route.isFirst);
    WidgetsBinding.instance.addPostFrameCallback((_) => apply());
    return;
  }

  Get.offAllNamed('/main');
  Future.delayed(const Duration(milliseconds: 500), apply);
}

void _navigate(String? type, Map<String, dynamic>? data,
    {String? title, bool alreadyOnMain = false}) {
  data ??= const {};
  debugPrint('Notification navigation: type=$type');

  void guarded(void Function() body) {
    try {
      body();
    } catch (e) {
      debugPrint('Notification navigation error: $e');
    }
  }

  switch (type) {
    case 'news':
      _openTab(alreadyOnMain, () => guarded(() {
            Get.find<NavigationController>().changePage(3); // Alerts Tab
            Get.find<AlertsController>().changeTab(0); // News sub-tab
          }));
      break;

    case 'hindi_news':
      _openTab(alreadyOnMain, () => guarded(() {
            Get.find<NavigationController>().changePage(3); // Alerts Tab
            Get.find<AlertsController>().changeTab(1); // Hindi News sub-tab
          }));
      break;

    case 'circular':
      _openTab(alreadyOnMain, () => guarded(() {
            Get.find<NavigationController>().changePage(3); // Alerts Tab
            Get.find<AlertsController>().changeTab(2); // Circular sub-tab
          }));
      break;

    case 'home_update':
      _openTab(alreadyOnMain, () => guarded(() {
            Get.find<NavigationController>().changePage(0); // Home Tab
          }));
      break;

    case 'price_alert':
      _openTab(alreadyOnMain, () => guarded(() {
            final category = data?['category']?.toString() ?? 'Non-Ferrous';
            final city = cityForPriceAlert(data, title);
            // Unified-sheet alerts are labelled by their own source, and those
            // sources live under the Futures tab, not Spot.
            final lower = category.toLowerCase();
            if (lower.contains('settlement')) {
              _openFuture(6);
              return;
            }
            if (lower.contains('warehouse')) {
              _openFuture(5);
              return;
            }
            if (lower.contains('forex')) {
              _openFuture(3);
              return;
            }
            if (lower.contains('futures')) {
              _openFuture(0);
              return;
            }

            Get.find<NavigationController>().changePage(2); // Spot Tab
            if (Get.isRegistered<SpotPriceController>()) {
              final spot = Get.find<SpotPriceController>();
              // A label that isn't one of the three category chips (e.g. a
              // BME alert) is a Non-Ferrous city: keep the chip valid and let
              // the city carry the destination.
              final isChip = spot.spotCategories.contains(category);
              spot.selectedCategory.value = isChip ? category : 'Non-Ferrous';
              if (city.isNotEmpty && spot.selectedCategory.value == 'Non-Ferrous') {
                spot.selectedNonFerrousCity.value = city.toUpperCase();
              }
            }
          }));
      break;

    case 'forex_update':
      _openTab(alreadyOnMain, () => guarded(() => _openFuture(3)));
      break;

    case 'futures_update':
      _openTab(alreadyOnMain, () => guarded(() => _openFuture(0)));
      break;

    case 'settlement_update':
      _openTab(alreadyOnMain, () => guarded(() => _openFuture(6)));
      break;

    case 'approval':
      Get.snackbar(
        'Account Approved!',
        'Your account has been approved. Please login to continue.',
        snackPosition: SnackPosition.TOP,
        duration: const Duration(seconds: 5),
        backgroundColor: const Color(0xFF4CAF50),
        colorText: const Color(0xFFFFFFFF),
      );
      Get.offAllNamed('/login');
      break;

    case 'subscription_update':
      Get.toNamed('/profile/subscription');
      break;

    default:
      Get.toNamed('/notifications');
  }
}
