import 'dart:async';
import 'package:flutter/material.dart';
import 'package:get/get.dart';
import '../../../core/services/google_sheets_service.dart';
import '../../../core/services/news_api_service.dart';
import '../../../core/services/rss_news_service.dart';
import '../../../core/services/admin_api_service.dart';
import '../../../core/storage/local_storage.dart';
import '../../../data/models/content/news_model.dart';
import '../../../app/routes/app_routes.dart';
import 'package:webview_flutter/webview_flutter.dart';

class AlertsController extends GetxController with WidgetsBindingObserver {
  final selectedTabIndex = 0.obs;
  final isLoading = true.obs;
  final isRefreshing = false.obs;
  final hasNewContent = false.obs;
  final newContentCount = 0.obs;

  late final WebViewController liveFeedWebController;
  late final WebViewController calendarWebController;

  final liveFeed = <NewsModel>[].obs;
  final news = <NewsModel>[].obs;
  final hindiNews = <NewsModel>[].obs;
  final circulars = <NewsModel>[].obs;
  final economicEvents = <NewsModel>[].obs;

  // Pagination
  final currentPage = 1.obs;
  final itemsPerPage = 10;
  final hasMoreItems = true.obs;
  final isLoadingMore = false.obs;

  StreamSubscription? _wsSubscription;
  Timer? _autoRefreshTimer;

  // Live Feed tab commented out per user request
  final tabs = ['News', 'Hindi', 'Circular', 'Calendar'];

  // Auto-refresh intervals (in seconds)
  static const int liveFeedInterval = 30; // 30 seconds for live feed
  static const int newsInterval = 60; // 1 minute for news
  static const int circularsInterval = 45; // 45 seconds for circulars
  static const int contentCheckInterval = 15; // Check for new content every 15 seconds

  NewsApiService? _newsApiService;
  RssNewsService? _rssNewsService;
  AdminApiService? _adminApiService;

  // Tabs currently being fetched — prevents overlapping requests for the same
  // tab (initial load + auto-refresh + app-resume) from stacking up.
  final Set<int> _fetchingTabs = <int>{};

  @override
  void onInit() {
    super.onInit();
    WidgetsBinding.instance.addObserver(this);
    _initWebControllers();
    _initServices();
    _subscribeToSheetUpdates();
    _handleArguments();
    // Show cached content first so the tabs are never blank, then refresh.
    _loadFromCache();
    _fetchAllNews();
    _startAutoRefresh();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) {
      // App came back to foreground — refresh news if data is missing or stale
      if (_adminApiService != null) {
        if (news.isEmpty && hindiNews.isEmpty) {
          _fetchAllNews();
        } else {
          _fetchFromAdminApi(silent: true);
        }
      }
    }
  }

  void _handleArguments() {
    final args = Get.arguments;
    if (args is Map) {
      if (args['tabIndex'] != null) {
        selectedTabIndex.value = args['tabIndex'];
      } else if (args['sub_tab'] != null) {
        selectedTabIndex.value = args['sub_tab'];
      }
    }
  }

  void _initWebControllers() {
    // Initialize Live News Controller
    liveFeedWebController = WebViewController()
      ..setJavaScriptMode(JavaScriptMode.unrestricted)
      ..setBackgroundColor(Colors.white)
      ..setNavigationDelegate(
        NavigationDelegate(
          onProgress: (int progress) {
            // Update loading bar.
          },
          onPageStarted: (String url) {},
          onPageFinished: (String url) {},
          onWebResourceError: (WebResourceError error) {},
          onNavigationRequest: (NavigationRequest request) {
            return NavigationDecision.navigate;
          },
        ),
      )
      ..loadRequest(Uri.parse('https://widgets.tradingeconomics.com/news?utm_source=te-section'));

    // Initialize Calendar Controller
    calendarWebController = WebViewController()
      ..setJavaScriptMode(JavaScriptMode.unrestricted)
      ..setBackgroundColor(Colors.white)
      ..setNavigationDelegate(
        NavigationDelegate(
          onProgress: (int progress) {},
          onPageStarted: (String url) {},
          onPageFinished: (String url) {},
          onWebResourceError: (WebResourceError error) {},
          onNavigationRequest: (NavigationRequest request) {
            return NavigationDecision.navigate;
          },
        ),
      )
      ..loadRequest(Uri.parse('https://sslecal2.investing.com?columns=exc_flags,exc_currency,exc_importance,exc_actual,exc_forecast,exc_previous&features=datepicker,timezone&countries=25,34,32,6,37,72,71,22,17,51,39,14,33,10,35,42,43,45,38,56,36,110,11,26,9,12,41,4,5,178&calType=week&timeZone=23&lang=56'));
  }

  void _initServices() {
    try {
      _adminApiService = Get.find<AdminApiService>();
    } catch (e) {
      debugPrint('AdminApiService not found');
    }

    try {
      _rssNewsService = Get.find<RssNewsService>();
    } catch (e) {
      debugPrint('RssNewsService not found');
    }

    try {
      _newsApiService = Get.find<NewsApiService>();
    } catch (e) {
      debugPrint('NewsApiService not found');
    }
  }

  void _subscribeToSheetUpdates() {
    // Removed Google Sheets subscription for circulars
    // Circulars now only come from Admin API
    // Keep method for potential future use with other sheet updates
  }
  
  /// Cache keys for the three Admin API content tabs.
  static const String _kCacheNews = 'alerts_cache_news';
  static const String _kCacheHindi = 'alerts_cache_hindi';
  static const String _kCacheCirculars = 'alerts_cache_circulars';

  static String _cacheKeyForTab(int tab) {
    switch (tab) {
      case 1:
        return _kCacheHindi;
      case 2:
        return _kCacheCirculars;
      default:
        return _kCacheNews;
    }
  }

  static String _typeForTab(int tab) {
    switch (tab) {
      case 1:
        return 'hindi_news';
      case 2:
        return 'circular';
      default:
        return 'news';
    }
  }

  RxList<NewsModel> _listForTab(int tab) {
    switch (tab) {
      case 1:
        return hindiNews;
      case 2:
        return circulars;
      default:
        return news;
    }
  }

  /// Convert raw API/cache maps into NewsModel items tagged with their type.
  List<NewsModel> _mapContent(Iterable<dynamic> raw, String type) {
    final result = <NewsModel>[];
    for (final entry in raw) {
      try {
        final json = Map<String, dynamic>.from(entry as Map);
        final item = NewsModel.fromJson(json);
        result.add(NewsModel(
          id: item.id,
          title: item.title,
          description: item.description,
          imageUrl: item.imageUrl,
          pdfUrl: item.pdfUrl,
          sourceLink: item.sourceLink,
          newsType: type,
          targetPlanIds: item.targetPlanIds,
          publishedAt: item.publishedAt,
          createdAt: item.createdAt,
        ));
      } catch (e) {
        debugPrint('Skipping malformed content item: $e');
      }
    }
    return result;
  }

  /// Show previously cached content immediately so the tabs are never empty
  /// while the (large) network request is still in flight — or when it fails.
  void _loadFromCache() {
    for (final tab in [0, 1, 2]) {
      try {
        final cached = LocalStorage.getCachedData(_cacheKeyForTab(tab));
        if (cached is List && cached.isNotEmpty) {
          _listForTab(tab).assignAll(_mapContent(cached, _typeForTab(tab)));
        }
      } catch (e) {
        debugPrint('Failed to read cache for tab $tab: $e');
      }
    }

    if (news.isNotEmpty || hindiNews.isNotEmpty || circulars.isNotEmpty) {
      isLoading.value = false;
      debugPrint(
        'Loaded from cache: ${news.length} news, ${hindiNews.length} hindi, ${circulars.length} circulars',
      );
    }
  }

  /// Fetch news from Admin API (primary source)
  Future<void> _fetchAllNews() async {
    if (_adminApiService != null) {
      // Only load the tab the user is actually looking at. Fetching all three
      // meant downloading the entire news + hindi + circular feeds at once.
      await _fetchTab(selectedTabIndex.value);
    } else {
      isLoading.value = true;
      await _fetchFromFallbackSources();
      isLoading.value = false;
    }

    hasMoreItems.value = false;
  }

  /// Fetch a single tab's content from the Admin API, then cache it.
  Future<void> _fetchTab(int tab, {bool silent = true}) async {
    if (_adminApiService == null) return;
    if (tab < 0 || tab > 2) return; // tab 3 (Calendar) is a WebView
    if (_fetchingTabs.contains(tab)) return;

    _fetchingTabs.add(tab);
    final target = _listForTab(tab);

    // Only show the loading state when we have nothing to display yet.
    if (target.isEmpty) isLoading.value = true;

    try {
      List<Map<String, dynamic>> raw;
      switch (tab) {
        case 1:
          raw = await _adminApiService!.getHindiNews();
          break;
        case 2:
          raw = await _adminApiService!.getCirculars();
          break;
        default:
          raw = await _adminApiService!.getNews();
      }

      if (raw.isNotEmpty) {
        // Cap to the 50 newest (server returns newest-first) so a server that
        // still sends the full unbounded set can't stall the UI.
        final trimmed = raw.take(50).toList();
        final mapped = _mapContent(trimmed, _typeForTab(tab));

        final previous = target.length;
        target.assignAll(mapped);
        await LocalStorage.cacheData(_cacheKeyForTab(tab), trimmed);

        debugPrint('Loaded ${mapped.length} items for tab $tab from Admin API');
        _notifyIfNewContent(tab, mapped.length, previous, silent);
      } else if (tab == 0 && news.isEmpty && hindiNews.isEmpty) {
        // Nothing from the Admin API and nothing cached — try RSS/NewsApi.
        debugPrint('Admin API returned no news, trying fallback sources...');
        await _fetchFromFallbackSources();
      }
    } catch (e) {
      // Network/timeout failure: keep whatever cached content is on screen.
      debugPrint('Error fetching tab $tab: $e');
    } finally {
      _fetchingTabs.remove(tab);
      isLoading.value = false;
    }
  }

  void _notifyIfNewContent(int tab, int current, int previous, bool silent) {
    if (silent || previous <= 0 || current <= previous) return;

    const labels = ['News', 'Hindi', 'Circular'];
    Get.snackbar(
      'New Content Available',
      '${current - previous} ${labels[tab]}',
      snackPosition: SnackPosition.TOP,
      duration: const Duration(seconds: 3),
      backgroundColor: Get.theme.colorScheme.primary,
      colorText: Get.theme.colorScheme.onPrimary,
    );
  }

  /// Refresh the currently visible tab from the Admin API.
  Future<void> _fetchFromAdminApi({bool silent = false}) async {
    await _fetchTab(selectedTabIndex.value, silent: silent);
  }

  void _startAutoRefresh() {
    // Refresh only the visible tab, and infrequently. The old 30s cycle
    // re-downloaded every feed and kept the UI thrashing on slow connections.
    _autoRefreshTimer = Timer.periodic(const Duration(minutes: 5), (timer) {
      debugPrint('Auto-refreshing alerts content...');
      if (_adminApiService != null) {
        _fetchFromAdminApi(silent: false); // Show toast if new content
      }
    });
  }

  /// Fallback to RSS/NewsApi sources
  Future<void> _fetchFromFallbackSources() async {
    // Use RSS feeds for English news
    if (_rssNewsService != null) {
      final rssNews = await _rssNewsService!.fetchNews();
      if (rssNews.isNotEmpty) {
        news.assignAll(rssNews);
      }
    }

    // Use NewsApiService for Hindi news
    if (_newsApiService != null) {
      await _newsApiService!.fetchHindiNews();
      hindiNews.assignAll(_newsApiService!.hindiNews);
    }

    // Removed Google Sheets fallback for circulars
    // Circulars should only come from Admin API
  }

  /// Update circulars from Google Sheets (DEPRECATED - keeping for backwards compatibility)
  /// Circulars now come from Admin API only
  void _updateCircularsFromSheets() {
    // This method is deprecated and no longer used
    // Circulars are fetched from Admin API only
    debugPrint('Warning: _updateCircularsFromSheets is deprecated, circulars come from Admin API');
  }

  @override
  void onClose() {
    WidgetsBinding.instance.removeObserver(this);
    _wsSubscription?.cancel();
    _autoRefreshTimer?.cancel();
    super.onClose();
  }

  // --- Legacy / Unused Methods (Kept as no-ops or simplified for UI compatibility) ---
  
  /// Open Economic Calendar WebView (Investing.com real-time)
  void openEconomicCalendarWebView() {
    Get.toNamed(AppRoutes.economicCalendarWebView);
  }

  /// Open Live News WebView (Trading Economics)
  void openLiveNewsWebView() {
    Get.toNamed(AppRoutes.liveNewsWebView);
  }

  Future<void> refreshData() async {
    isRefreshing.value = true;

    // Primary: Refresh from Admin API
    if (_adminApiService != null) {
      await _fetchFromAdminApi();
    } else {
      // Fallback refresh
      if (_rssNewsService != null) {
        final rssNews = await _rssNewsService!.refreshNews();
        if (rssNews.isNotEmpty) {
          news.assignAll(rssNews);
        }
      }

      if (_newsApiService != null) {
        await _newsApiService!.fetchHindiNews(forceRefresh: true);
        hindiNews.assignAll(_newsApiService!.hindiNews);
      }

      _updateCircularsFromSheets();
    }

    isRefreshing.value = false;
  }

  void changeTab(int index) {
    selectedTabIndex.value = index;
    // Load this tab's content on demand (each feed is fetched separately).
    _fetchTab(index);
  }
  
  void loadMoreItems() async {
    // No-op for now, sheet data is all-in-one
  }

  void loadNewContent() {
    hasNewContent.value = false;
    newContentCount.value = 0;
  }

  List<NewsModel> getCurrentTabItems() {
    switch (selectedTabIndex.value) {
      case 0: return news;
      case 1: return hindiNews;
      case 2: return circulars;
      case 3: return economicEvents;
      default: return [];
    }
  }

  // Public fetch method - triggers a full refresh
  Future<void> fetchAllData() async {
    await refreshData();
  }
  Future<void> fetchLiveFeed() async {}
  Future<void> fetchNews() async {}
  Future<void> fetchHindiNews() async {}
  Future<void> fetchCirculars() async {}
  Future<void> fetchEconomicCalendar() async {}
}

