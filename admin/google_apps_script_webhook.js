/**
 * Google Apps Script – Per-Cell Timestamp Tracker & Instant Webhook
 *
 * This script combines the original Timestamp logic (required for the
 * app to show new Hindi News) with the NEW Instant Push logic (for
 * instant 0-second price notifications).
 */

var TIMESTAMP_SHEET_NAME = "_timestamps";
var TIMEZONE = "Asia/Kolkata";
var DATE_FORMAT = "dd-MM-yyyy HH:mm:ss";

var CRON_SECRET = "PASTE_YOUR_CRON_SECRET_HERE"; // must equal cron_secret on the server
var WEBHOOK_URL = "https://evolinkai.com/market_hub/api/spot_price_monitor.php?key=" + CRON_SECRET;

// ─── Main Trigger ────────────────────────────────────────────────
function onSheetEdit(e) {
  try {
    var ss = SpreadsheetApp.getActiveSpreadsheet();
    var editedSheet = e.source.getActiveSheet();
    var editedSheetName = editedSheet.getName();

    // Skip if editing the timestamp sheet itself
    if (editedSheetName === TIMESTAMP_SHEET_NAME) return;

    var now = new Date();
    var formattedTime = Utilities.formatDate(now, TIMEZONE, DATE_FORMAT);

    // ─── 1. Write timestamp to _timestamps sheet (Restored) ───
    // This is required so the Mobile App knows there's new News or Prices
    var tsSheet = ss.getSheetByName(TIMESTAMP_SHEET_NAME);
    if (!tsSheet) {
      tsSheet = ss.insertSheet(TIMESTAMP_SHEET_NAME);
      tsSheet.getRange("A1").setValue("Sheet Name");
      tsSheet.getRange("B1").setValue("Last Updated");
      tsSheet.getRange("C1").setValue("Cell Edited");
      tsSheet.getRange("D1").setValue("Global Last Updated");
      tsSheet.hideSheet();
    }

    var data = tsSheet.getDataRange().getValues();
    var rowIndex = -1;
    for (var i = 1; i < data.length; i++) {
      if (data[i][0] === editedSheetName) {
        rowIndex = i + 1; // 1-indexed
        break;
      }
    }

    var editedCell = e.range ? e.range.getA1Notation() : "unknown";

    if (rowIndex === -1) {
      // Append new row
      var newRow = data.length + 1;
      tsSheet.getRange(newRow, 1).setValue(editedSheetName);
      tsSheet.getRange(newRow, 2).setValue(formattedTime);
      tsSheet.getRange(newRow, 3).setValue(editedCell);
    } else {
      // Update existing row
      tsSheet.getRange(rowIndex, 2).setValue(formattedTime);
      tsSheet.getRange(rowIndex, 3).setValue(editedCell);
    }

    // Always update Global Last Updated in D2
    tsSheet.getRange("D2").setValue(formattedTime);
    // ────────────────────────────────────────────────────────

    // ─── 2. Instant Webhook Push for Prices ───
    // NOTE: "FOR APP" is the non-ferrous price sheet and MUST trigger notifications.
    // The other tabs of that spreadsheet (DELHI, COPY, Other Rate, ALL INDIA MSG ...) are where the
    // rates are typed; FOR APP is filled from them by formulas, and formula changes do not fire this
    // trigger. So an edit on any of those tabs sends the FOR APP tab, not the tab that was edited.
    // (Sending the edited tab itself used to make the server read it with the FOR APP layout and
    // report wrong "Delhi" changes.)

    // Wait for Sheets to finish recalculating formulas before reading values
    // (Google Sheets has a ~3s sync delay after edits; without this sleep we
    //  capture the old formula results and detect no price change)
    Utilities.sleep(3000);

    // Map sheet names to the types expected by spot_price_monitor.php
    var sheetTypeMap = {
      "FOR APP STOCK-SETTELMENT-SBI-RBI": "app_unified",
      "FOR APP": "non_ferrous",
      "FOR APP MINOR & FERRO": "key_value",
      "Steel": "key_value"
    };

    var sheetType = sheetTypeMap[editedSheetName];
    var dataSheet = editedSheet;
    if (!sheetType) {
      // Not a price tab. If this spreadsheet has the FOR APP tab, its prices are fed from the edited
      // tab, so send that; otherwise there is nothing to push.
      dataSheet = ss.getSheetByName("FOR APP");
      if (!dataSheet) return;
      sheetType = "non_ferrous";
    }

    // Grab the LIVE data array (after the recalculation wait above)
    var gridData = dataSheet.getDataRange().getValues();

    // For non_ferrous sheet: detect which city was edited so PHP can filter
    // changes to only that city (prevents formula-cascaded changes in other cities
    // from appearing in the notification, e.g. Delhi edit showing Chennai rates).
    var filterCity = '';
    // Only when FOR APP itself was edited: then the edited column tells us the city. Each city is a
    // block of three columns (name, price 1, price 2).
    if (sheetType === 'non_ferrous' && editedSheetName === 'FOR APP' && e.range) {
      var editedCol = e.range.columnStart - 1; // convert to 0-indexed
      var cityStarts = [
        [0, 'DELHI'], [4, 'MUMBAI'], [7, 'HYDERABAD'], [10, 'AHMEDABAD'], [13, 'PUNE'],
        [16, 'CHENNAI'], [19, 'JODHPUR'], [22, 'KOLKATA'], [25, 'JAMNAGAR'], [28, 'JAGADHRI'],
        [31, 'MORADABAD'], [34, 'HATHRAS'], [37, 'JALANDHAR'], [40, 'BME']
      ];
      for (var c = 0; c < cityStarts.length; c++) {
        if (editedCol >= cityStarts[c][0] && editedCol <= cityStarts[c][0] + 2) {
          filterCity = cityStarts[c][1];
          break;
        }
      }
    }

    // Convert 2D array to CSV string
    var csvLines = [];
    for (var i = 0; i < gridData.length; i++) {
      var rowStr = gridData[i].map(function (cell) {
        var str = String(cell);
        // Simple CSV escaping
        if (str.indexOf(',') !== -1 || str.indexOf('"') !== -1 || str.indexOf('\n') !== -1) {
          str = '"' + str.replace(/"/g, '""') + '"';
        }
        return str;
      });
      csvLines.push(rowStr.join(","));
    }

    // Build POST payload
    var payload = {
      "key": CRON_SECRET,
      "sheet_type": sheetType,
      "csv_data": csvLines.join("\n"),
      "filter_city": filterCity
    };

    var options = {
      "method": "post",
      "payload": payload,
      "muteHttpExceptions": true
    };

    // Push instantly
    UrlFetchApp.fetch(WEBHOOK_URL, options);

  } catch (err) {
    console.error(err.toString());
  }
}
