import 'package:flutter_test/flutter_test.dart';
import 'package:market_hub_new/core/services/notification_navigation.dart';

void main() {
  group('cityForPriceAlert', () {
    test('uses the city in the payload when there is one', () {
      expect(cityForPriceAlert({'city': 'PUNE'}, 'Delhi Price Update'), 'PUNE');
    });

    test('reads the city from the title when the payload has none', () {
      expect(cityForPriceAlert({'city': ''}, 'Pune Price Update'), 'Pune');
      expect(cityForPriceAlert(null, 'Bme Price Update'), 'Bme');
      expect(cityForPriceAlert({'tab': 2}, 'Delhi Price Update'), 'Delhi');
    });

    test('handles extra spaces and case', () {
      expect(cityForPriceAlert({}, '  Navi Mumbai   price update '), 'Navi Mumbai');
    });

    test('returns empty when there is nothing to go on', () {
      expect(cityForPriceAlert(null, null), '');
      expect(cityForPriceAlert({}, 'MH Spot Update'), '');
      expect(cityForPriceAlert({'city': '  '}, 'Hello'), '');
    });
  });
}
