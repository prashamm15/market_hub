import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:market_hub_new/core/services/scraper/fx678_scraper_service.dart';

const _lmeHtml = '''
<html><body><table>
<tr><td>LME铜</td><td>12,320.5</td><td>68.5</td><td>0.56%</td><td>12,356.5</td><td>12,168.5</td></tr>
<tr><td>LME铝</td><td>2,852.5</td><td>14.0</td><td>0.49%</td><td>2,860.5</td><td>2,820.0</td></tr>
</table></body></html>
''';

http.Response _page(String html, [int status = 200]) => http.Response.bytes(
      utf8.encode(html),
      status,
      headers: {'content-type': 'text/html; charset=utf-8'},
    );

void main() {
  setUp(FX678ScraperService.resetRoutePreference);

  // The scraper remembers which route worked; a fresh exchange name per test
  // keeps the tests independent of each other.
  test('uses fx678 directly when the phone can reach it', () async {
    final hosts = <String>[];
    final client = MockClient((req) async {
      hosts.add(req.url.host);
      return _page(_lmeHtml);
    });

    final result = await http.runWithClient(
      () => FX678ScraperService().fetchLME(),
      () => client,
    );

    expect(result.map((m) => m.symbol), containsAll(['CU', 'AL']));
    expect(result.firstWhere((m) => m.symbol == 'CU').price, 12320.5);
    expect(hosts, ['quote.fx678.com']);
  });

  test('falls back to our server when fx678 cannot be reached', () async {
    final hosts = <String>[];
    final client = MockClient((req) async {
      hosts.add(req.url.host);
      if (req.url.host == 'quote.fx678.com') {
        throw const SocketException('Connection timed out');
      }
      expect(req.url.path, endsWith('market_proxy.php'));
      expect(req.url.queryParameters['exchange'], 'SHFE');
      return _page(
        _lmeHtml.replaceAll('LME铜', '沪铜连续').replaceAll('LME铝', '沪铝连续'),
      );
    });

    final result = await http.runWithClient(
      () => FX678ScraperService().fetchSHFE(),
      () => client,
    );

    expect(result.map((m) => m.symbol), containsAll(['CU', 'AL']));
    expect(hosts, contains('quote.fx678.com'));
    expect(hosts, contains('evolinkai.com'));
  });

  test('falls back when fx678 answers with a page that has no prices', () async {
    final client = MockClient((req) async {
      if (req.url.host == 'quote.fx678.com') {
        return _page('<html><body>Access denied</body></html>');
      }
      return _page(_lmeHtml);
    });

    final result = await http.runWithClient(
      () => FX678ScraperService().fetchLME(),
      () => client,
    );

    expect(result, isNotEmpty);
  });

  test('returns an empty list, not an exception, when every route fails', () async {
    final client = MockClient((req) async => http.Response('nope', 500));

    final result = await http.runWithClient(
      () => FX678ScraperService().fetchCOMEX(),
      () => client,
    );

    expect(result, isEmpty);
  });

  test('does not wait for a hanging fx678 before using our server', () async {
    // The phone's connection to fx678 never answers. The old code waited for the whole direct
    // timeout (8 s) before it even tried the server; now the server route starts after 2.5 s.
    final client = MockClient((req) async {
      if (req.url.host == 'quote.fx678.com') {
        await Completer<void>().future; // never completes
      }
      return _page(_lmeHtml);
    });

    final watch = Stopwatch()..start();
    final result = await http.runWithClient(
      () => FX678ScraperService().fetchLME(),
      () => client,
    );
    watch.stop();

    expect(result.map((m) => m.symbol), containsAll(['CU', 'AL']));
    expect(watch.elapsed, lessThan(const Duration(seconds: 5)));
  });

  test('does not call our server at all when fx678 answers quickly', () async {
    final hosts = <String>[];
    final client = MockClient((req) async {
      hosts.add(req.url.host);
      return _page(_lmeHtml);
    });

    await http.runWithClient(
      () => FX678ScraperService().fetchLME(),
      () => client,
    );
    // Give the delayed second route time to start if it were going to.
    await Future<void>.delayed(const Duration(seconds: 3));

    expect(hosts, ['quote.fx678.com']);
  });
}
