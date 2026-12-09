import 'package:flutter/material.dart';
import 'package:firebase_core/firebase_core.dart';
import 'package:firebase_messaging/firebase_messaging.dart';
import 'package:get/get.dart';
import '../storage/local_storage.dart';
import 'notification_navigation.dart';
import 'admin_api_service.dart';

/// Background message handler (must be top-level function)
@pragma('vm:entry-point')
Future<void> firebaseMessagingBackgroundHandler(RemoteMessage message) async {
  await Firebase.initializeApp();
  debugPrint('FCM Background Message: ${message.messageId}');
  
  // Store background notification for later display
  final notification = message.notification;
  if (notification != null) {
    final data = message.data;
    final notificationData = {
      'id': message.messageId ?? DateTime.now().millisecondsSinceEpoch.toString(),
      'title': notification.title ?? 'Market Hub',
      'message': notification.body ?? '',
      'type': _getNotificationType(data['type']),
      'timestamp': DateTime.now().toIso8601String(),
      'isRead': false,
      'data': data,
    };
    
    // Note: We can't access LocalStorage directly in background handler
    // The notifications will be handled when app opens
  }
}

/// Helper to map FCM type to NotificationType
String _getNotificationType(String? type) {
  switch (type) {
    case 'news':
    case 'hindi_news':
      return 'newsUpdate';
    case 'circular':
    case 'home_update':
      return 'system';
    case 'price_alert':
      return 'priceAlert';
    case 'approval':
      return 'account';
    case 'subscription_update':
      return 'subscription';
    default:
      return 'system';
  }
}

/// FirebaseMessagingService handles push notifications
/// Integrates with Market Hub admin dashboard
class FirebaseMessagingService extends GetxService {
  static FirebaseMessagingService get to => Get.find();

  final _fcmToken = Rxn<String>();
  final _notificationsEnabled = true.obs;

  String? get fcmToken => _fcmToken.value;
  bool get notificationsEnabled => _notificationsEnabled.value;

  /// Initialize Firebase Messaging
  /// Call this after Firebase.initializeApp()
  Future<FirebaseMessagingService> init() async {
    try {
      // Request notification permissions
      final settings = await FirebaseMessaging.instance.requestPermission(
        alert: true,
        announcement: false,
        badge: true,
        carPlay: false,
        criticalAlert: false,
        provisional: false,
        sound: true,
      );

      if (settings.authorizationStatus == AuthorizationStatus.authorized) {
        _notificationsEnabled.value = true;
        debugPrint('FCM: Notifications authorized');

        // Get FCM token
        _fcmToken.value = await FirebaseMessaging.instance.getToken();
        debugPrint('FCM Token: ${_fcmToken.value}');

        // Listen for token refresh
        FirebaseMessaging.instance.onTokenRefresh.listen((token) {
          _fcmToken.value = token;
          debugPrint('FCM Token Refreshed');
          // Login sends the token; a later change has to be sent too, or this phone stops getting pushes.
          try {
            AdminApiService.to.syncFcmToken(force: true);
          } catch (_) {}
        });

        // Configure foreground notification handling
        await FirebaseMessaging.instance
            .setForegroundNotificationPresentationOptions(
          alert: true,
          badge: true,
          sound: true,
        );

        // Listen for foreground messages
        FirebaseMessaging.onMessage.listen(_handleForegroundMessage);

        // Handle notification tap when app is in background
        FirebaseMessaging.onMessageOpenedApp.listen(_handleNotificationTap);

        // Check for initial message (app opened from notification)
        final initialMessage =
            await FirebaseMessaging.instance.getInitialMessage();
        if (initialMessage != null) {
          _handleNotificationTap(initialMessage);
        }
      } else {
        debugPrint('FCM: Notifications not authorized');
        _notificationsEnabled.value = false;
      }
    } catch (e) {
      debugPrint('Firebase Messaging initialization error: $e');
    }

    return this;
  }

  /// Subscribe to a topic (e.g., plan-based notifications)
  Future<void> subscribeToTopic(String topic) async {
    await FirebaseMessaging.instance.subscribeToTopic(topic);
    debugPrint('FCM: Subscribed to topic: $topic');
  }

  /// Unsubscribe from a topic
  Future<void> unsubscribeFromTopic(String topic) async {
    await FirebaseMessaging.instance.unsubscribeFromTopic(topic);
    debugPrint('FCM: Unsubscribed from topic: $topic');
  }

  void _handleForegroundMessage(RemoteMessage message) {
    // Store notification for the Notifications tab
    final notification = message.notification;
    if (notification != null) {
      final data = message.data;
      final typeStr = _getNotificationType(data['type']);
      debugPrint('FCM foreground: data=$data title=${notification.title}');

      // Build navigationArgs for price alerts so Notifications tab tap works
      Map<String, dynamic>? navigationArgs;
      if (data['type'] == 'price_alert') {
        navigationArgs = {
          'tab': 2, // Spot tab
          'category': data['category'] ?? 'Non-Ferrous',
          'city': cityForPriceAlert(data, notification.title),
        };
      }

      final notificationData = {
        'id': message.messageId ?? DateTime.now().millisecondsSinceEpoch.toString(),
        'title': notification.title ?? 'Market Hub',
        'message': notification.body ?? '',
        'type': typeStr,
        // The raw FCM type (e.g. 'hindi_news', 'circular') — kept separately
        // from the collapsed `type` above, which groups several distinct
        // sources under one NotificationType. Without this, a tap on this
        // notification later from the in-app list has no way to tell which
        // exact source screen it came from.
        'fcmType': data['type'],
        'timestamp': DateTime.now().toIso8601String(),
        'isRead': false,
        'data': data,
        if (navigationArgs != null) 'navigationArgs': navigationArgs,
      };
      
      // Store in local storage for persistence
      LocalStorage.addNotification(notificationData);
      debugPrint('FCM: Stored notification: ${notification.title}');
      
      // Show snackbar
      Get.snackbar(
        notification.title ?? 'Market Hub',
        notification.body ?? '',
        snackPosition: SnackPosition.TOP,
        duration: const Duration(seconds: 4),
        onTap: (_) => _handleNotificationTap(message),
      );
    }
  }

  void _handleNotificationTap(RemoteMessage message) {
    debugPrint('FCM tap: data=${message.data} title=${message.notification?.title}');
    navigateForNotificationType(
      message.data['type'],
      data: message.data,
      title: message.notification?.title,
    );
  }

  /// Toggle notifications
  Future<void> toggleNotifications(bool enabled) async {
    _notificationsEnabled.value = enabled;

    if (!enabled) {
      // Delete token to stop receiving notifications
      await FirebaseMessaging.instance.deleteToken();
      _fcmToken.value = null;
      debugPrint('FCM: Token deleted, notifications disabled');
    } else {
      // Re-request token
      _fcmToken.value = await FirebaseMessaging.instance.getToken();
      debugPrint('FCM: Notifications re-enabled, new token: ${_fcmToken.value}');
    }
  }
}
