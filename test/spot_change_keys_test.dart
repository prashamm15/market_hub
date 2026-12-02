import 'dart:io';

import 'package:csv/csv.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:market_hub_new/core/services/google_sheets_service.dart';
import 'package:market_hub_new/data/models/market/non_ferrous_sheet_data.dart';

// The server tells the app WHEN each spot price last changed, keyed by text built from the
// sheet. The server builds those keys with a PHP port of this app's parsers
// (admin/api/spot_change_tracker.php). These tests pin the app's side to the shared fixtures
// in test/fixtures; admin/tests/check_spot_keys.php checks the PHP side against the same
// files. If either parser changes, one of the two fails.

String norm(String s) => s.replaceAll(RegExp(r'\s+'), ' ').trim().toUpperCase();

List<String> expected(String file) => File('test/fixtures/$file')
    .readAsLinesSync()
    .where((l) => l.trim().isNotEmpty)
    .toList();

void main() {
  test('Non-Ferrous keys match the shared fixture', () {
    final csv = File('test/fixtures/spot_nonferrous.csv').readAsStringSync();
    final data = NonFerrousSheetData.fromCsv(const CsvToListConverter().convert(csv));

    // The same key shapes SpotPriceController looks up.
    final keys = <String>{};
    for (final city in data.cities) {
      for (final section in city.sections) {
        for (final item in section.items) {
          if (item.isSubHeader) continue;
          keys.add(norm('${city.cityName}|${section.sectionName}|${item.name}'));
        }
      }
    }
    for (final section in data.delhiSections) {
      for (final item in section.items) {
        keys.add(norm('DELHI|${section.sectionName}|${item.name}'));
      }
    }

    expect(keys.toList()..sort(), expected('spot_nonferrous.keys.txt'));
  });

  test('Steel keys match the shared fixture', () {
    final csv = File('test/fixtures/spot_ferrous.csv').readAsStringSync();
    final parsed = GoogleSheetsService().parseFerrousCsvForTest(csv);

    final keys = <String>{};
    for (final list in parsed.values) {
      for (final p in list) {
        keys.add(norm('${p.category}|${p.city}'));
      }
    }

    expect(keys.toList()..sort(), expected('spot_ferrous.keys.txt'));
  });
}
