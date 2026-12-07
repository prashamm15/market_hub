import 'dart:io';

import 'package:csv/csv.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:market_hub_new/core/services/google_sheets_service.dart';

List<List<String>> _rows(String csv) => const CsvToListConverter(shouldParseNumbers: false, eol: '\n')
    .convert(csv.replaceAll('\r\n', '\n'))
    .map((r) => r.map((c) => c.toString()).toList())
    .toList();

void main() {
  final live = _rows(File('test/fixtures/lme_futures_tab.csv').readAsStringSync());

  test('reads Cash-3M from the ASK SPREAD column of the live FUTURES tab', () {
    final c3m = GoogleSheetsService.parseCashThreeMonth(live);
    expect(c3m['CU'], -56.5);
    expect(c3m['AL'], 131);
    expect(c3m['ZN'], 1.5);
    expect(c3m['NI'], -203);
    expect(c3m['PB'], -22);
    expect(c3m['SN'], 382);
  });

  test('does not use the settlement-block figures (the old -66.50 / 155.50 / -2.75)', () {
    final c3m = GoogleSheetsService.parseCashThreeMonth(live);
    expect(c3m['CU'], isNot(-66.5));
    expect(c3m['AL'], isNot(155.5));
    expect(c3m['ZN'], isNot(-2.75));
  });

  test('follows the column when the client types a new figure', () {
    final changed = live.map((r) => List<String>.from(r)).toList();
    for (final r in changed) {
      if (r.length > 31 && r[26] == 'CU') r[31] = '-72.25';
    }
    expect(GoogleSheetsService.parseCashThreeMonth(changed)['CU'], -72.25);
  });

  test('a metal with a row but an empty figure is left out, not filled with an old settlement number', () {
    final blanked = live.map((r) => List<String>.from(r)).toList();
    for (final r in blanked) {
      if (r.length > 31 && r[26] == 'ZN') r[31] = '';
    }
    expect(GoogleSheetsService.parseCashThreeMonth(blanked).containsKey('ZN'), isFalse);
  });

  test('a metal that is not in the spread table falls back to the settlement block', () {
    final noLead = live.map((r) => List<String>.from(r)).toList();
    for (final r in noLead) {
      if (r.length > 31 && r[26] == 'PB') {
        r[26] = '';
        r[31] = '';
      }
    }
    // Lead settlement: cash 1859.5 / 1860, 3M 1886 / 1887 -> 1859.75 - 1886.5
    expect(GoogleSheetsService.parseCashThreeMonth(noLead)['PB'], closeTo(-26.75, 0.001));
  });
}
