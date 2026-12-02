import 'package:flutter_test/flutter_test.dart';
import 'package:market_hub_new/core/services/google_sheets_service.dart';

void main() {
  group('findSheetDate (Warehouse date banner)', () {
    test('numeric dates still work', () {
      expect(GoogleSheetsService.findSheetDate('26-03-2026'), '26-03-2026');
      expect(GoogleSheetsService.findSheetDate('26/3/26'), '26/3/26');
      expect(GoogleSheetsService.findSheetDate('26.03.2026'), '26.03.2026');
    });

    test('dates with a month name work (the format the sheet uses now)', () {
      expect(GoogleSheetsService.findSheetDate('2-Dec-2026'), '2-Dec-2026');
      expect(GoogleSheetsService.findSheetDate('02 December 2026'), '02 December 2026');
      expect(GoogleSheetsService.findSheetDate('2 Dec, 2026'), '2 Dec, 2026');
      expect(GoogleSheetsService.findSheetDate('DATE 2-Dec-2026'), '2-Dec-2026');
    });

    test('other cells in the header rows are not mistaken for a date', () {
      for (final cell in ['3,05,750', '2,000', '0.65%', '-4.08%', 'December-1', 'November-30',
                          'DATE', 'LIVE-WR', 'CHN %', '', '1122']) {
        expect(GoogleSheetsService.findSheetDate(cell), isNull, reason: cell);
      }
    });
  });
}
