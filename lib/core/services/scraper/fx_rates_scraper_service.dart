import 'dart:convert';

import 'package:dio/dio.dart';
import 'package:flutter/foundation.dart';
import 'package:get/get.dart';
import 'fx678_scraper_service.dart';

/// Live FX quotes for the FX tab.
///
/// Primary source is moneycontrol.com/markets/currencies (the page ships its
/// quotes as JSON inside `__NEXT_DATA__`, so no brittle table scraping).
/// Moneycontrol has no Dollar Index or USD/CNY, so those two come from Yahoo
/// Finance's public chart endpoint, which is also used as a per-pair fallback
/// when Moneycontrol is unreachable.
class FxRatesScraperService extends GetxService {
  final Dio _dio = Dio(BaseOptions(
    connectTimeout: const Duration(seconds: 15),
    receiveTimeout: const Duration(seconds: 15),
    responseType: ResponseType.plain,
    headers: {
      'User-Agent':
          'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Mobile Safari/537.36',
      'Accept': 'text/html,application/json;q=0.9,*/*;q=0.8',
    },
  ));

  static const _moneycontrolUrl = 'https://www.moneycontrol.com/markets/currencies/';

  /// Moneycontrol display name -> app pair id.
  static const _moneycontrolPairs = {
    'USD/INR': 'usd_inr',
    'EUR/USD': 'eur_usd',
    'GBP/USD': 'gbp_usd',
    'USD/JPY': 'usd_jpy',
  };

  /// App pair id -> (Yahoo symbol, display name).
  static const _yahooPairs = {
    'usd_inr': ('INR=X', 'USDINR'),
    'dxy': ('DX-Y.NYB', 'DXY'),
    'eur_usd': ('EURUSD=X', 'EURUSD'),
    'gbp_usd': ('GBPUSD=X', 'GBPUSD'),
    'usd_jpy': ('JPY=X', 'USDJPY'),
    'usd_cny': ('CNY=X', 'USDCNY'),
  };

  Future<List<ScrapedMetal>> fetchFX() async {
    final byId = <String, ScrapedMetal>{};

    final results = await Future.wait([
      _fetchMoneycontrol(),
      _fetchYahooAll(),
    ]);

    // Yahoo first, then Moneycontrol overwrites: Moneycontrol is the
    // user-specified source wherever it has the pair.
    for (final m in results[1]) {
      byId[m.symbol] = m;
    }
    for (final m in results[0]) {
      byId[m.symbol] = m;
    }
    return byId.values.toList();
  }

  Future<List<ScrapedMetal>> _fetchMoneycontrol() async {
    try {
      final response = await _dio.get<String>(_moneycontrolUrl);
      final html = response.data ?? '';
      final match = RegExp(
        r'<script id="__NEXT_DATA__"[^>]*>(.*?)</script>',
        dotAll: true,
      ).firstMatch(html);
      if (match == null) {
        debugPrint('FX moneycontrol: __NEXT_DATA__ not found');
        return const [];
      }

      final data = jsonDecode(match.group(1)!);
      final list = data['props']?['pageProps']?['data']?['currenciesDataArr'];
      if (list is! List) return const [];

      final out = <ScrapedMetal>[];
      for (final raw in list) {
        if (raw is! Map) continue;
        final id = _moneycontrolPairs[raw['name']?.toString().toUpperCase()];
        if (id == null) continue;

        final price = _num(raw['ltp']);
        final prev = _num(raw['prevclose']);
        if (price == null || price == 0) continue;

        final change = prev != null && prev != 0 ? price - prev : 0.0;
        final pct = prev != null && prev != 0 ? change / prev * 100 : 0.0;
        out.add(ScrapedMetal(
          name: raw['name'].toString(),
          symbol: id,
          price: price,
          change: change,
          changePercent: pct,
          high: _num(raw['high']) ?? 0,
          low: _num(raw['low']) ?? 0,
          open: _num(raw['open']) ?? 0,
          prev: prev ?? 0,
          exchange: 'Moneycontrol',
        ));
      }
      return out;
    } catch (e) {
      debugPrint('FX moneycontrol error: $e');
      return const [];
    }
  }

  Future<List<ScrapedMetal>> _fetchYahooAll() async {
    final futures = _yahooPairs.entries
        .map((e) => _fetchYahoo(e.key, e.value.$1, e.value.$2))
        .toList();
    final all = await Future.wait(futures);
    return all.whereType<ScrapedMetal>().toList();
  }

  Future<ScrapedMetal?> _fetchYahoo(String id, String yahooSymbol, String name) async {
    try {
      final response = await _dio.get<String>(
        'https://query1.finance.yahoo.com/v8/finance/chart/${Uri.encodeComponent(yahooSymbol)}',
        queryParameters: {'interval': '1d', 'range': '5d'},
      );
      final body = jsonDecode(response.data ?? '{}');
      final result = body['chart']?['result'];
      if (result is! List || result.isEmpty) return null;

      final meta = result[0]['meta'];
      final price = _num(meta['regularMarketPrice']);
      final prev = _num(meta['chartPreviousClose']);
      if (price == null || price == 0) return null;

      final change = prev != null && prev != 0 ? price - prev : 0.0;
      final pct = prev != null && prev != 0 ? change / prev * 100 : 0.0;
      return ScrapedMetal(
        name: name,
        symbol: id,
        price: price,
        change: change,
        changePercent: pct,
        high: _num(meta['regularMarketDayHigh']) ?? 0,
        low: _num(meta['regularMarketDayLow']) ?? 0,
        prev: prev ?? 0,
        exchange: 'Yahoo Finance',
      );
    } catch (e) {
      debugPrint('FX yahoo $yahooSymbol error: $e');
      return null;
    }
  }

  double? _num(dynamic v) {
    if (v == null) return null;
    if (v is num) return v.toDouble();
    return double.tryParse(v.toString().replaceAll(',', '').trim());
  }
}
