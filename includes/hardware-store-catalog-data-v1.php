<?php
declare(strict_types=1);

/**
 * Generated from tools/research/hardware-store/catalog-v1.json.
 * Preserve its JSON verbatim when regenerating; the core test checks parity.
 * Procurement research is internal setup data, never a public JSON asset.
 */
if (($vp3HardwareStoreCatalogSeedInternalV1 ?? false) !== true) {
    http_response_code(404);
    return [];
}

return json_decode(<<<'VP3_HARDWARE_STORE_CATALOG_JSON_V1'
{
  "schema": "vp3.hardware-store.catalog.v1",
  "components": [
    {
      "seed_key": "component:espressif.lyrat-mini.1_2",
      "id": "5bd1742b-860e-4136-8a85-e0bc4044bd12",
      "sku": "VP3-PART-LYRAT-MINI",
      "title": "ESP32-LyraT-Mini audio development board",
      "description": "Mono ESP32 audio development board with microphone, audio electronics, external speaker output, headphone output, microSD and USB programming. V1.2 is the requested VP3 builder revision; confirm the supplied board and module before fulfillment.",
      "hardware_revision": "V1.2 requested; confirm supplier lot",
      "image_url": "",
      "details": {
        "manufacturer": "Espressif Systems",
        "mpn": "ESP32-LYRAT-MINI",
        "hardware_catalog_ref": "espressif.lyrat-mini.1_2",
        "specs": [
          {
            "name": "Board revision",
            "value": "V1.2 target; the distributor order code does not guarantee the revision."
          },
          {
            "name": "Module",
            "value": "V1.2 guide: ESP32-WROVER-E. Some supplier text still lists WROVER-B."
          },
          {
            "name": "Memory",
            "value": "8 MB PSRAM. Flash size must be confirmed from the supplied module; manufacturer pages differ."
          },
          {
            "name": "Wireless",
            "value": "2.4 GHz 802.11 b/g/n Wi-Fi and Bluetooth Classic/BLE."
          },
          {
            "name": "Audio",
            "value": "ES8311 mono codec, ES7243 microphone ADC, onboard microphone and 3.5 mm headphones."
          },
          {
            "name": "External speaker",
            "value": "One 4 ohm speaker, up to 3 W; 2-pin JST-PH / 2.0 mm connection."
          },
          {
            "name": "Power",
            "value": "Dedicated 5 V Micro-B input. Separate Micro-B USB-UART connection."
          },
          {
            "name": "Battery",
            "value": "Single-cell 3.7 V protected battery; onboard AP5056 charging. Check actual connector polarity."
          },
          {
            "name": "PCB outline",
            "value": "72.0 x 77.0 mm; populated height and enclosure fit are not established."
          },
          {
            "name": "Software",
            "value": "Espressif ESP-IDF / ESP-ADF development support; VP3 SDK adapter is not released."
          }
        ],
        "sources": [
          {
            "label": "Espressif LyraT-Mini V1.2 guide",
            "url": "https://docs.espressif.com/projects/esp-adf/en/latest/multimedia-boards/dev-boards/get-started-esp32-lyrat-mini.html"
          },
          {
            "label": "Manufacturer mechanical drawing",
            "url": "https://dl.espressif.com/dl/schematics/Layout_ESP32-LyraT-Mini_V1.2_20220317.pdf"
          }
        ],
        "supplier_offers": [
          {
            "supplier": "DigiKey",
            "sku": "1965-ESP32-LYRAT-MINI-ND",
            "url": "https://www.digikey.com/en/products/detail/espressif-systems/ESP32-LYRAT-MINI/11310550",
            "currency": "usd",
            "unit_price_cents": 2200,
            "availability": "in_stock",
            "stock_quantity": 36,
            "checked_at": "2026-12-01",
            "evidence": "search_index",
            "notes": "DigiKey US direct page returned HTTP 403 during research. Official indexed listing observed 2026-12-01; stock and price require a fresh procurement check. USD quantity-one reference, excluding delivery, tax and any tariff. US category index crawled about two weeks earlier; 36 units shown."
          },
          {
            "supplier": "Mouser",
            "sku": "356-ESP32-LYRAT-MINI",
            "url": "https://www.mouser.com/en/ProductDetail/Espressif-Systems/ESP32-LyraT-Mini?qs=Cb2nCFKsA8pQPMrYjINZiw%3D%3D",
            "currency": "usd",
            "unit_price_cents": 2244,
            "availability": "in_stock",
            "stock_quantity": 74,
            "checked_at": "2026-12-01",
            "evidence": "page",
            "notes": "Retrieved product page: 74 available. Confirm exact V1.2/WROVER-E board lot; purchase-page description includes older WROVER-B wording."
          }
        ],
        "notes": "Board only. The speaker, battery, USB leads and wall supply are separate kit products. Existing computer, microSD, enclosure and a released VP3 SDK installer are not included."
      }
    },
    {
      "seed_key": "component:espressif.s31-korvo-1.1_1",
      "id": "1fe1a037-0354-49e2-8f38-2406a34f019f",
      "sku": "VP3-PART-S31-KORVO-1",
      "title": "ESP32-S31-Korvo-1 multimedia board package",
      "description": "ESP32-S31 multimedia development package with dual microphones, speaker outputs, a factory-fitted DVP camera and the supplied 4.3-inch touch LCD subboard. The camera and display are itemized as included components, without a second charge.",
      "hardware_revision": "V1.1 target; confirm supplied package",
      "image_url": "",
      "details": {
        "manufacturer": "Espressif Systems",
        "mpn": "ESP32-S31-KORVO-1",
        "hardware_catalog_ref": "espressif.s31-korvo-1.1_1",
        "specs": [
          {
            "name": "Module",
            "value": "ESP32-S31-WROOM-3; 16 MB flash and 16 MB PSRAM."
          },
          {
            "name": "Wireless",
            "value": "2.4 GHz Wi-Fi 6, Bluetooth 5.4 including Classic, and IEEE 802.15.4."
          },
          {
            "name": "Audio",
            "value": "Dual microphone array, ES8389 audio processing and two external speaker outputs."
          },
          {
            "name": "Power",
            "value": "Separate USB-C power input; provide 3 A capability for high-power speakers plus powered USB peripherals."
          },
          {
            "name": "Programming",
            "value": "Separate USB-C UART/data port. Board also provides a USB 2.0 Type-A host port."
          },
          {
            "name": "Display in package",
            "value": "ESP32-S3-LCD-EV-Board-SUB3: 4.3-inch, 800 x 480 capacitive-touch RGB display."
          },
          {
            "name": "Camera in package",
            "value": "DVP camera is fitted. Exact sensor depends on the shipped board variant."
          },
          {
            "name": "Storage",
            "value": "microSD/TF card slot; a card is not included in this VP3 kit."
          },
          {
            "name": "PCB outline",
            "value": "106.50 x 89.20 mm overall; 83.20 mm is the main rectangular body only."
          },
          {
            "name": "Software",
            "value": "Espressif development framework support; a released VP3 board adapter is not available."
          }
        ],
        "sources": [
          {
            "label": "Espressif S31-Korvo-1 V1.1 guide",
            "url": "https://docs.espressif.com/projects/esp-dev-kits/en/latest/esp32s31/esp32-s31-korvo-1/user_guide.html"
          },
          {
            "label": "Manufacturer mechanical drawing",
            "url": "https://dl.espressif.com/schematics/esp32-s31-korvo-1-dimensions.pdf"
          }
        ],
        "supplier_offers": [
          {
            "supplier": "DigiKey",
            "sku": "1965-ESP32-S31-KORVO-1-ND",
            "url": "https://www.digikey.com/en/products/detail/espressif-systems/ESP32-S31-KORVO-1/29821764",
            "currency": "usd",
            "unit_price_cents": 6307,
            "availability": "backorder",
            "stock_quantity": 0,
            "checked_at": "2026-12-01",
            "evidence": "search_index",
            "notes": "DigiKey US direct page returned HTTP 403 during research. Official indexed listing observed 2026-12-01; stock and price require a fresh procurement check. USD quantity-one reference, excluding delivery, tax and any tariff. Index: zero stock and 21-week standard lead time. Regional USD page estimates one unit on 2027-04-13; this is not a VP3 delivery commitment."
          },
          {
            "supplier": "Mouser",
            "sku": "356-ESP32S31KORVO1",
            "url": "https://www.mouser.com/en/ProductDetail/Espressif-Systems/ESP32-S31-Korvo-1?qs=bDnubaabCY%2FyC%2FSm%252BuAIkg%3D%3D",
            "currency": "usd",
            "unit_price_cents": 6234,
            "availability": "backorder",
            "stock_quantity": 0,
            "checked_at": "2026-12-01",
            "evidence": "page",
            "notes": "Retrieved page: zero stock; estimated incoming 45 on 2027-01-05 and 198 on 2027-02-01; 20-week factory lead. Dates are supplier estimates, not guaranteed availability."
          },
          {
            "supplier": "Espressif sample channel (AliExpress)",
            "sku": "ESP32-S31-KORVO-1",
            "url": "https://fr.aliexpress.com/item/1005013174194846.html?gatewayAdapt=glo2fra",
            "currency": "usd",
            "unit_price_cents": null,
            "availability": "unknown",
            "stock_quantity": null,
            "checked_at": "2026-12-01",
            "evidence": "unknown",
            "notes": "The official Espressif devkit catalog links this exact item and shows a USD 59 sample reference price: https://www.espressif.com/en/products/devkits . The merchant page returned HTTP 403 during research. Current checkout price, stock, quantity and delivery are unverified; the sample reference is not used in the kit procurement estimate."
          }
        ],
        "notes": "The exact S31 package is backordered at the checked distributors. ESP32-S3-Korvo-2 is a different board, display, pinout and firmware target and must not be substituted automatically. The V25 battery path is approximately 2 A per USB-A port; use the listed 3 A wall supply for a full-load bench configuration and validate portable operating loads."
      }
    },
    {
      "seed_key": "component:adafruit.2011",
      "id": "4ddf4a4f-1b2b-49a5-8557-70e1fc2b8dec",
      "sku": "VP3-PART-LIPO-2000",
      "title": "Adafruit 2011 protected 2000 mAh LiPo battery",
      "description": "Protected 3.7 V single-cell lithium-ion polymer battery for the audio kit, with a two-pin JST-PH lead. Match the received battery polarity to the LyraT socket before connecting it.",
      "hardware_revision": "Adafruit product 2011",
      "image_url": "",
      "details": {
        "manufacturer": "Adafruit Industries",
        "mpn": "2011",
        "hardware_catalog_ref": "adafruit.2011",
        "specs": [
          {
            "name": "Capacity",
            "value": "2000 mAh; 3.7 V nominal, single cell."
          },
          {
            "name": "Charging",
            "value": "4.2 V charge cutoff. Manufacturer describes 500 mA as a recommended charge rate."
          },
          {
            "name": "Protection",
            "value": "Overcharge, overdischarge and short-circuit protection; 3.0 V discharge cutoff."
          },
          {
            "name": "Connector",
            "value": "2-pin JST-PH lead; Adafruit polarity is not a guarantee of compatibility with other boards."
          },
          {
            "name": "Dimensions",
            "value": "60 x 36 x 7 mm."
          },
          {
            "name": "Weight",
            "value": "34 g."
          },
          {
            "name": "Builder compatibility",
            "value": "Audio LyraT kit after polarity verification. S31 has no verified direct raw-LiPo charging connection."
          }
        ],
        "sources": [
          {
            "label": "Adafruit product and technical details",
            "url": "https://www.adafruit.com/product/2011"
          }
        ],
        "supplier_offers": [
          {
            "supplier": "DigiKey",
            "sku": "1528-1857-ND",
            "url": "https://www.digikey.com/en/products/detail/adafruit-industries-llc/2011/6612469",
            "currency": "usd",
            "unit_price_cents": 1250,
            "availability": "in_stock",
            "stock_quantity": 4069,
            "checked_at": "2026-12-01",
            "evidence": "search_index",
            "notes": "DigiKey US direct page returned HTTP 403 during research. Official indexed listing observed 2026-12-01; stock and price require a fresh procurement check. USD quantity-one reference, excluding delivery, tax and any tariff. Index crawled about two weeks earlier, 4069 units shown. Supplier lists ground-only shipping for this battery."
          },
          {
            "supplier": "Adafruit",
            "sku": "2011",
            "url": "https://www.adafruit.com/product/2011",
            "currency": "usd",
            "unit_price_cents": 1250,
            "availability": "in_stock",
            "stock_quantity": null,
            "checked_at": "2026-12-01",
            "evidence": "page",
            "notes": "Manufacturer product page lists in stock without a quantity; supplier shipping eligibility must be checked for the actual order."
          }
        ],
        "notes": ""
      }
    },
    {
      "seed_key": "component:voltaic.v25",
      "id": "c8c40809-4df5-463c-8db0-686a3c8ba624",
      "sku": "VP3-PART-V25",
      "title": "Voltaic V25 always-on USB battery pack",
      "description": "USB battery pack with always-on USB-A outputs for portable prototypes. The current manufacturer listing is SKU V25; confirm the actual supplied enclosure revision and output limits before approving an installation.",
      "hardware_revision": "V25 listing; supplied enclosure revision unconfirmed",
      "image_url": "",
      "details": {
        "manufacturer": "Voltaic Systems",
        "mpn": "V25",
        "hardware_catalog_ref": "voltaic.v25",
        "specs": [
          {
            "name": "Listed capacity",
            "value": "6700 mAh / 24 Wh in the current product body."
          },
          {
            "name": "Always-on output",
            "value": "Product page: 5 V / 2 A per USB-A output, 3 A combined across two outputs."
          },
          {
            "name": "Input",
            "value": "Dedicated solar USB-C input and 3.5 x 1.1 mm input: 5-6 V / 2 A."
          },
          {
            "name": "PD port",
            "value": "Top USB-C PD input/output must not be used while relying on the documented Always On mode."
          },
          {
            "name": "Listed dimensions",
            "value": "80 x 82 x 24 mm, 230 g; manufacturer documentation also lists a newer aluminum-body revision."
          },
          {
            "name": "Included cable",
            "value": "One USB-to-USB-C charging cable. Data-transfer capability is not documented."
          },
          {
            "name": "Revision status",
            "value": "Documentation index marks original V25 EOL and lists V25-AL; both link to the same current V25 product page."
          },
          {
            "name": "Screen-kit limit",
            "value": "The documented V25 plus USB-A-to-C cable path is about 2 A; full S31 speaker/peripheral loading calls for 3 A."
          }
        ],
        "sources": [
          {
            "label": "Current Voltaic V25 product listing",
            "url": "https://voltaicsystems.com/v25/"
          },
          {
            "label": "Manufacturer revision / drawings index",
            "url": "https://voltaicsystems.com/drawings-models/"
          },
          {
            "label": "2025 aluminum-family instructions",
            "url": "https://voltaicsystems.com/content/batteries/V25_50_75_Instructions_2025.pdf"
          }
        ],
        "supplier_offers": [
          {
            "supplier": "Voltaic Systems",
            "sku": "V25",
            "url": "https://voltaicsystems.com/v25/",
            "currency": "usd",
            "unit_price_cents": 4500,
            "availability": "in_stock",
            "stock_quantity": 1735,
            "checked_at": "2026-12-01",
            "evidence": "page",
            "notes": "Manufacturer page retrieved 2026-12-01: $45.00, Current Stock 1735. Documentation index marks the original V25 EOL and lists V25-AL; confirm supplied body revision and per-port current before purchase. No distinct V25-AL quote is assumed."
          }
        ],
        "notes": "Existing builder geometry describes the earlier plastic V25. It must not be treated as verified geometry for an aluminum replacement. The 2025 instructions and product page do not fully reconcile their output-current statements; use the conservative documented 2 A per-port limit pending confirmation."
      }
    },
    {
      "seed_key": "component:adafruit.3351",
      "id": "d739cf08-d76b-48be-80c0-1974f76e4672",
      "sku": "VP3-PART-SPEAKER-4R-3W",
      "title": "Adafruit 3351 enclosed 4 ohm 3 W speaker",
      "description": "Compact enclosed mono speaker with an attached JST-PH lead. One is included in each starter kit; an additional speaker can be sourced separately for a validated stereo configuration.",
      "hardware_revision": "Adafruit product 3351",
      "image_url": "",
      "details": {
        "manufacturer": "Adafruit Industries",
        "mpn": "3351",
        "hardware_catalog_ref": "adafruit.3351",
        "specs": [
          {
            "name": "Impedance and power",
            "value": "4 ohms, up to 3 W."
          },
          {
            "name": "Dimensions",
            "value": "70 x 30 x 17 mm."
          },
          {
            "name": "Weight",
            "value": "26.4 g."
          },
          {
            "name": "Attached lead",
            "value": "22.5 inches / 571.5 mm; two-pin JST-PH connector, approximately 2 mm pitch."
          },
          {
            "name": "Mounting",
            "value": "Nominal 63 x 24 mm mounting rectangle and 3.4 mm holes; manufacturer notes variation."
          },
          {
            "name": "Compatibility",
            "value": "LyraT recommends a 4 ohm speaker up to 3 W. Verify S31 housing/keying and physical mounting before fulfillment."
          }
        ],
        "sources": [
          {
            "label": "Adafruit speaker technical details",
            "url": "https://www.adafruit.com/product/3351"
          }
        ],
        "supplier_offers": [
          {
            "supplier": "DigiKey",
            "sku": "3351-ND",
            "url": "https://www.digikey.com/en/products/detail/adafruit-industries-llc/3351/6612456",
            "currency": "usd",
            "unit_price_cents": 395,
            "availability": "in_stock",
            "stock_quantity": null,
            "checked_at": "2026-12-01",
            "evidence": "search_index",
            "notes": "DigiKey US direct page returned HTTP 403 during research. Official indexed listing observed 2026-12-01; stock and price require a fresh procurement check. USD quantity-one reference, excluding delivery, tax and any tariff. Indexed pages disagree on stock quantity and crawl age; recorded only as observed in stock, without claiming a current count."
          },
          {
            "supplier": "Adafruit",
            "sku": "3351",
            "url": "https://www.adafruit.com/product/3351",
            "currency": "usd",
            "unit_price_cents": 395,
            "availability": "in_stock",
            "stock_quantity": 59,
            "checked_at": "2026-12-01",
            "evidence": "page",
            "notes": "Manufacturer page retrieved 2026-12-01 showed 59 available."
          }
        ],
        "notes": ""
      }
    },
    {
      "seed_key": "component:espressif.lcd-sub3",
      "id": "4e2997ff-b7fe-46f4-816b-a0c2de3c49a0",
      "sku": "VP3-PART-SUB3-LCD",
      "title": "ESP32-S3-LCD-EV-Board-SUB3 touch display",
      "description": "The 4.3-inch touch LCD subboard supplied with the S31-Korvo-1 package. It is an individual component identity in the kit; the supplier board-package price already includes it.",
      "hardware_revision": "SUB3 V1.3 reference; confirm supplied revision",
      "image_url": "",
      "details": {
        "manufacturer": "Espressif Systems",
        "mpn": "ESP32-S3-LCD-EV-Board-SUB3",
        "hardware_catalog_ref": "espressif.lcd-sub3",
        "specs": [
          {
            "name": "Display",
            "value": "4.3-inch, 800 x 480 pixels."
          },
          {
            "name": "Interface",
            "value": "RGB565 parallel display interface."
          },
          {
            "name": "Controller",
            "value": "ST7262E43 LCD controller; GT1151 capacitive-touch controller."
          },
          {
            "name": "PCB outline",
            "value": "106.50 x 83.20 mm."
          },
          {
            "name": "Package relationship",
            "value": "Included with ESP32-S31-Korvo-1; no extra display charge in the kit."
          },
          {
            "name": "Replacement availability",
            "value": "No exact standalone SUB3 replacement offer was verified. Request a supplier quote for a separate replacement."
          }
        ],
        "sources": [
          {
            "label": "Espressif LCD subboard guide",
            "url": "https://docs.espressif.com/projects/esp-dev-kits/en/latest/esp32s3/esp32-s3-lcd-ev-board/user_guide.html"
          },
          {
            "label": "S31 package contents",
            "url": "https://docs.espressif.com/projects/esp-dev-kits/en/latest/esp32s31/esp32-s31-korvo-1/user_guide.html"
          }
        ],
        "supplier_offers": [
          {
            "supplier": "Espressif package contents",
            "sku": "Included with ESP32-S31-KORVO-1",
            "url": "https://docs.espressif.com/projects/esp-dev-kits/en/latest/esp32s31/esp32-s31-korvo-1/user_guide.html",
            "currency": "usd",
            "unit_price_cents": 0,
            "availability": "included",
            "stock_quantity": null,
            "checked_at": "2026-12-01",
            "evidence": "manufacturer_included",
            "notes": "Zero incremental cost within the purchased S31 package. This is not a separately free or stocked product."
          }
        ],
        "notes": "Do not substitute the similarly named ESP32-S3-LCD-EV-BOARD 3.95-inch package or an S3-Korvo-2 2.4-inch SPI display."
      }
    },
    {
      "seed_key": "component:espressif.s31-korvo-1.1_1.camera",
      "id": "d7289479-d1c9-46f9-8ef0-daca4f24ba0b",
      "sku": "VP3-PART-S31-CAMERA",
      "title": "S31-Korvo-1 factory-fitted DVP camera",
      "description": "Camera component already installed on the S31-Korvo-1 mainboard. The actual sensor and replacement ordering code must be confirmed from the supplied board.",
      "hardware_revision": "Factory-fitted variant; sensor confirmation required",
      "image_url": "",
      "details": {
        "manufacturer": "Espressif Systems",
        "mpn": "",
        "hardware_catalog_ref": "espressif.s31-korvo-1.1_1.camera",
        "specs": [
          {
            "name": "Interface",
            "value": "DVP camera connection on the S31-Korvo-1."
          },
          {
            "name": "Supported sensor variants",
            "value": "Espressif Board Manager supports OV3660 or SC101IOT; it can detect the populated sensor at runtime."
          },
          {
            "name": "Guaranteed sensor",
            "value": "Not established from the distributor order code; confirm the actual lot."
          },
          {
            "name": "Package relationship",
            "value": "Already fitted to the S31 mainboard; no second camera charge."
          },
          {
            "name": "Replacement availability",
            "value": "Exact replacement SKU, price, dimensions and stock are not verified."
          }
        ],
        "sources": [
          {
            "label": "Espressif Board Manager sensor variants",
            "url": "https://docs.espressif.com/projects/esp-board-manager/en/latest/references/boards/esp32_s31_korvo_1.html"
          },
          {
            "label": "S31 package contents",
            "url": "https://docs.espressif.com/projects/esp-dev-kits/en/latest/esp32s31/esp32-s31-korvo-1/user_guide.html"
          }
        ],
        "supplier_offers": [
          {
            "supplier": "Espressif package contents",
            "sku": "Factory-fitted camera",
            "url": "https://docs.espressif.com/projects/esp-dev-kits/en/latest/esp32s31/esp32-s31-korvo-1/user_guide.html",
            "currency": "usd",
            "unit_price_cents": 0,
            "availability": "included",
            "stock_quantity": null,
            "checked_at": "2026-12-01",
            "evidence": "manufacturer_included",
            "notes": "Included in the S31 board-package price; standalone replacement needs a verified sensor and supplier quote."
          }
        ],
        "notes": "An installed camera does not enable capture permission. No fixed resolution or exact sensor is promised without a supplied-unit identification."
      }
    },
    {
      "seed_key": "component:same-sky.cbl-ua-mub-10bp",
      "id": "296add93-dab6-4db4-8a95-0b1fff808b39",
      "sku": "VP3-PART-USB-A-MICRO-B-1M",
      "title": "Same Sky 1 m USB-A to Micro-B data cable",
      "description": "Shielded USB 2.0 data and charging cable with USB-A and Micro-B male connectors. The audio kit uses two: one for power and one for the UART programming connection.",
      "hardware_revision": "CBL-UA-MUB-10BP",
      "image_url": "",
      "details": {
        "manufacturer": "Same Sky",
        "mpn": "CBL-UA-MUB-10BP",
        "hardware_catalog_ref": "same-sky.cbl-ua-mub-10bp",
        "specs": [
          {
            "name": "Connectors",
            "value": "USB-A male to Micro-B male."
          },
          {
            "name": "Data",
            "value": "USB 2.0, up to 480 Mbps; data and charging."
          },
          {
            "name": "Length",
            "value": "1000 mm / 1 m."
          },
          {
            "name": "Current rating",
            "value": "Manufacturer rating: 1 A."
          },
          {
            "name": "Construction",
            "value": "Black PVC, shielded, nominal diameter 4.7 mm."
          },
          {
            "name": "Operating temperature",
            "value": "-20 to 80 C."
          },
          {
            "name": "Kit quantity",
            "value": "Two per audio starter kit."
          }
        ],
        "sources": [
          {
            "label": "Same Sky manufacturer specifications",
            "url": "https://www.sameskydevices.com/product/interconnect/cable-assemblies/usb-cables/cbl-ua-mub-10bp"
          }
        ],
        "supplier_offers": [
          {
            "supplier": "DigiKey",
            "sku": "2223-CBL-UA-MUB-10BP-ND",
            "url": "https://www.digikey.com/en/products/detail/same-sky-formerly-cui-devices/CBL-UA-MUB-10BP/13680702",
            "currency": "usd",
            "unit_price_cents": 540,
            "availability": "in_stock",
            "stock_quantity": 2752,
            "checked_at": "2026-12-01",
            "evidence": "search_index",
            "notes": "DigiKey US direct page returned HTTP 403 during research. Official indexed listing observed 2026-12-01; stock and price require a fresh procurement check. USD quantity-one reference, excluding delivery, tax and any tariff. US category index crawled about two weeks earlier; 2752 units shown. Chosen over the lower-stock Adafruit 592 cable."
          }
        ],
        "notes": "Manufacturer and distributor conductor-gauge descriptions differ. The listing intentionally does not promise a specific wire gauge."
      }
    },
    {
      "seed_key": "component:adafruit.4474",
      "id": "2a817071-3fac-4119-8b9b-5d5b6187f248",
      "sku": "VP3-PART-USB-A-C-DATA",
      "title": "Adafruit 4474 USB-A to USB-C data cable",
      "description": "USB-A to USB-C cable for UART/data and a validated USB-A battery-power path. Two are listed in the screen kit; the wall power supply has its own captive USB-C lead.",
      "hardware_revision": "Adafruit product 4474",
      "image_url": "",
      "details": {
        "manufacturer": "Adafruit Industries",
        "mpn": "4474",
        "hardware_catalog_ref": "adafruit.4474",
        "specs": [
          {
            "name": "Connectors",
            "value": "USB-A male to USB-C male."
          },
          {
            "name": "Data and power",
            "value": "USB data and 5 V power; manufacturer states approximately 2 A maximum."
          },
          {
            "name": "Length",
            "value": "Approximately 3 feet / 1 m."
          },
          {
            "name": "Construction",
            "value": "Nominal 4.5 mm diameter; 28 AWG data and 24 AWG power conductors."
          },
          {
            "name": "USB-C negotiation",
            "value": "Not a USB-C PD negotiating cable; do not advertise it as the 3 A screen wall-power lead."
          },
          {
            "name": "Kit quantity",
            "value": "Two per screen kit for UART/data and the optional USB-A battery path."
          }
        ],
        "sources": [
          {
            "label": "Adafruit cable specifications",
            "url": "https://www.adafruit.com/product/4474"
          }
        ],
        "supplier_offers": [
          {
            "supplier": "DigiKey",
            "sku": "1528-4474-ND",
            "url": "https://www.digikey.com/en/products/detail/adafruit-industries-llc/4474/11587355",
            "currency": "usd",
            "unit_price_cents": 495,
            "availability": "in_stock",
            "stock_quantity": 927,
            "checked_at": "2026-12-01",
            "evidence": "search_index",
            "notes": "DigiKey US direct page returned HTTP 403 during research. Official indexed listing observed 2026-12-01; stock and price require a fresh procurement check. USD quantity-one reference, excluding delivery, tax and any tariff. Index crawled about two weeks earlier; 927 units shown."
          },
          {
            "supplier": "Adafruit",
            "sku": "4474",
            "url": "https://www.adafruit.com/product/4474",
            "currency": "usd",
            "unit_price_cents": 495,
            "availability": "out_of_stock",
            "stock_quantity": 0,
            "checked_at": "2026-12-01",
            "evidence": "page",
            "notes": "Manufacturer listing retrieved 2026-12-01 was out of stock."
          }
        ],
        "notes": ""
      }
    },
    {
      "seed_key": "component:phihong.psaa05a-050ql6-r",
      "id": "7563731d-da61-4515-80b6-79242550d4f9",
      "sku": "VP3-PART-USB-A-5V-1A",
      "title": "Phihong 5 V 1 A USB-A wall supply",
      "description": "Compact US-plug USB-A power supply for the audio bench kit. Its USB cable is a separate listed kit item.",
      "hardware_revision": "PSAA05A-050QL6-R",
      "image_url": "",
      "details": {
        "manufacturer": "Phihong USA",
        "mpn": "PSAA05A-050QL6-R",
        "hardware_catalog_ref": "phihong.psaa05a-050ql6-r",
        "specs": [
          {
            "name": "Output",
            "value": "5.0 V DC, 1.0 A, 5 W; USB-A receptacle."
          },
          {
            "name": "Input",
            "value": "90-264 VAC, 47-63 Hz; fixed US blades."
          },
          {
            "name": "Body",
            "value": "55.5 x 33.5 x 20.8 mm; 25 g."
          },
          {
            "name": "USB charging",
            "value": "BC1.2 charging identification; D+ and D- shorted in the supply."
          },
          {
            "name": "Cable",
            "value": "Sold separately; the kit includes the selected Micro-B cable."
          },
          {
            "name": "Manufacturer ratings",
            "value": "Datasheet lists Level VI efficiency and cULus 62368-1 / PSE approvals."
          }
        ],
        "sources": [
          {
            "label": "Phihong product",
            "url": "https://www.phihong.com/products/adapters/psaa05a-050ql6-r/"
          },
          {
            "label": "Phihong datasheet",
            "url": "https://www.phihong.com/wp-content/uploads/PSAA05A-050QL6.pdf"
          }
        ],
        "supplier_offers": [
          {
            "supplier": "DigiKey",
            "sku": "993-1394-ND",
            "url": "https://www.digikey.com/en/products/detail/phihong-usa/PSAA05A-050QL6-R/6560437",
            "currency": "usd",
            "unit_price_cents": 416,
            "availability": "in_stock",
            "stock_quantity": 9264,
            "checked_at": "2026-12-01",
            "evidence": "search_index",
            "notes": "DigiKey US direct page returned HTTP 403 during research. Official indexed listing observed 2026-12-01; stock and price require a fresh procurement check. USD quantity-one reference, excluding delivery, tax and any tariff. The newer product index was about two weeks old and showed 9264 available; an older category index showed 9500."
          }
        ],
        "notes": ""
      }
    },
    {
      "seed_key": "component:raspberry-pi.sc0445",
      "id": "0926a38f-e0bf-4ba3-8a21-e48d873a0c76",
      "sku": "VP3-PART-USB-C-5V-3A-US",
      "title": "Raspberry Pi SC0445 15 W USB-C supply, white US",
      "description": "Official white US-plug Raspberry Pi USB-C power supply with a captive cable. Selected for the S31 screen kit as a 3 A wall-power source; validate the completed kit under its intended load.",
      "hardware_revision": "SC0445 / KSA-15E-051300HU",
      "image_url": "",
      "details": {
        "manufacturer": "Raspberry Pi",
        "mpn": "SC0445",
        "hardware_catalog_ref": "raspberry-pi.sc0445",
        "specs": [
          {
            "name": "Output",
            "value": "5.1 V DC / 3.0 A via USB-C."
          },
          {
            "name": "Input",
            "value": "100-240 VAC rated, 50/60 Hz; US Type A plug."
          },
          {
            "name": "Hardware model",
            "value": "KSA-15E-051300HU; SC0445 is white US, SC0218 is black US."
          },
          {
            "name": "Captive lead",
            "value": "1.5 m, 18 AWG USB-C cable included; do not add a separate power-lead charge."
          },
          {
            "name": "Body",
            "value": "Distributor dimensions: 45 x 45 x 27 mm."
          },
          {
            "name": "Protection",
            "value": "Short-circuit, overcurrent and temperature protection described by the manufacturer."
          },
          {
            "name": "Screen-kit use",
            "value": "3 A wall-power candidate for high-load S31 operation; USB UART uses a separate cable."
          }
        ],
        "sources": [
          {
            "label": "Official Raspberry Pi supply product brief",
            "url": "https://pip-assets.raspberrypi.com/categories/501-raspberry-pi-15w-usb-c-power-supply/documents/RP-008244-DS-1-15w-usb-c-power-supply-product-brief"
          }
        ],
        "supplier_offers": [
          {
            "supplier": "DigiKey",
            "sku": "2648-SC0445-ND",
            "url": "https://www.digikey.com/en/products/detail/raspberry-pi/SC0445/10258760",
            "currency": "usd",
            "unit_price_cents": 800,
            "availability": "in_stock",
            "stock_quantity": null,
            "checked_at": "2026-12-01",
            "evidence": "search_index",
            "notes": "DigiKey US direct page returned HTTP 403 during research. Official indexed listing observed 2026-12-01; stock and price require a fresh procurement check. USD quantity-one reference, excluding delivery, tax and any tariff. Newer product/category index observations were about two weeks old and disagreed (7396 vs 7391); older entries showed 2850 or 6076. Current count is deliberately not asserted. White US chosen to consolidate sourcing; confirm stock before procurement."
          }
        ],
        "notes": ""
      }
    },
    {
      "seed_key": "component:voltaic.v25.included-charge-cable",
      "id": "a3bc1955-638c-4a4d-808d-9950eef138a6",
      "sku": "VP3-PART-V25-CHARGE-CABLE",
      "title": "USB-to-USB-C charging cable supplied with V25",
      "description": "The loose charging cable supplied in the Voltaic V25 package, retained as an itemized component identity. The manufacturer listing does not establish it as a data/programming cable.",
      "hardware_revision": "Included cable; exact part code unconfirmed",
      "image_url": "",
      "details": {
        "manufacturer": "Voltaic Systems",
        "mpn": "",
        "hardware_catalog_ref": "voltaic.v25.included-charge-cable",
        "specs": [
          {
            "name": "Package relationship",
            "value": "One USB-to-USB-C charging cable is included with the V25."
          },
          {
            "name": "Data capability",
            "value": "Not documented; retain the specified UART/data cables in the kit."
          },
          {
            "name": "Standalone SKU",
            "value": "No separate ordering code or price was verified."
          },
          {
            "name": "Dimensions / current",
            "value": "Not specified by the V25 product listing; confirm supplied cable."
          }
        ],
        "sources": [
          {
            "label": "V25 package contents",
            "url": "https://voltaicsystems.com/v25/"
          }
        ],
        "supplier_offers": [
          {
            "supplier": "Voltaic package contents",
            "sku": "Included V25 charging cable",
            "url": "https://voltaicsystems.com/v25/",
            "currency": "usd",
            "unit_price_cents": 0,
            "availability": "included",
            "stock_quantity": null,
            "checked_at": "2026-12-01",
            "evidence": "manufacturer_included",
            "notes": "Included with V25 purchase; no extra charge or independent stock claim."
          }
        ],
        "notes": ""
      }
    },
    {
      "seed_key": "component:adafruit.592",
      "id": "dc97f069-b7c1-49d8-8172-f2754d6873ee",
      "sku": "VP3-PART-USB-A-MICRO-B-592",
      "title": "Adafruit 592 USB-A to Micro-B data cable",
      "description": "Lower-cost alternative audio USB cable. It is a separate product, and is not silently substituted for the selected Same Sky cable in the standard kit.",
      "hardware_revision": "Adafruit product 592",
      "image_url": "",
      "details": {
        "manufacturer": "Adafruit Industries",
        "mpn": "592",
        "hardware_catalog_ref": "adafruit.592",
        "specs": [
          {
            "name": "Connectors",
            "value": "USB-A male to Micro-B male."
          },
          {
            "name": "Data",
            "value": "USB 1.1 / 2.0 data and charging."
          },
          {
            "name": "Length",
            "value": "Approximately 3 feet; distributor lists 914.4 mm."
          },
          {
            "name": "Kit role",
            "value": "Optional substitute, two needed for the audio power/programming arrangement; standard kit uses Same Sky 1 m leads."
          }
        ],
        "sources": [
          {
            "label": "Adafruit cable specifications",
            "url": "https://www.adafruit.com/product/592"
          }
        ],
        "supplier_offers": [
          {
            "supplier": "DigiKey",
            "sku": "1528-592-ND",
            "url": "https://www.digikey.com/en/products/detail/adafruit-industries-llc/592/10669955",
            "currency": "usd",
            "unit_price_cents": 295,
            "availability": "unknown",
            "stock_quantity": null,
            "checked_at": "2026-12-01",
            "evidence": "search_index",
            "notes": "DigiKey US direct page returned HTTP 403 during research. Official indexed listings observed 2026-12-01 disagree: an older US English result showed three units, while a newer US Spanish result says available to order and not kept in stock. Current availability and quantity are unverified. USD 2.95 quantity-one reference excludes delivery, tax and any tariff. This lower-cost alternate is not selected for the standard kit."
          },
          {
            "supplier": "Adafruit",
            "sku": "592",
            "url": "https://www.adafruit.com/product/592",
            "currency": "usd",
            "unit_price_cents": 295,
            "availability": "out_of_stock",
            "stock_quantity": 0,
            "checked_at": "2026-12-01",
            "evidence": "page",
            "notes": "Manufacturer page retrieved 2026-12-01 showed out of stock."
          }
        ],
        "notes": ""
      }
    }
  ],
  "kits": [
    {
      "seed_key": "audio-starter-v1",
      "id": "aa40aa2a-d645-4d9b-8752-d02e5283e918",
      "kit_id": "audio-starter-v1",
      "sku": "VP3-KIT-AUDIO-V1",
      "title": "VP3 Audio starter kit",
      "description": "Itemized audio prototyping kit: LyraT-Mini board, protected battery, enclosed speaker, two 1 m USB data cables and a 5 V wall supply. The kit and each component have their own catalog identity. Firmware release, battery polarity and final assembly validation remain separate.",
      "hardware_revision": "Audio sourcing proposal 2026-12-01",
      "image_url": "",
      "details": {
        "manufacturer": "VP3",
        "mpn": "VP3-KIT-AUDIO-V1",
        "hardware_catalog_ref": "audio-starter-v1",
        "specs": [
          {
            "name": "Contents",
            "value": "Five distinct purchased products, six physical units including two USB leads."
          },
          {
            "name": "Board target",
            "value": "ESP32-LyraT-Mini V1.2; supplier lot confirmation required."
          },
          {
            "name": "Inventory",
            "value": "Complete prepacked kits; loose component inventory is separately counted."
          },
          {
            "name": "Installation",
            "value": "Self-assembly prototype. A released VP3 SDK installer is not included."
          },
          {
            "name": "Not supplied",
            "value": "Computer, microSD card and finished enclosure."
          }
        ],
        "sources": [
          {
            "label": "Espressif audio-kit setup guide",
            "url": "https://docs.espressif.com/projects/esp-adf/en/latest/multimedia-boards/dev-boards/get-started-esp32-lyrat-mini.html"
          }
        ],
        "supplier_offers": [],
        "notes": "The bill of materials references canonical component products. VP3 sale price and actual complete-kit stock must be set by an administrator. Supplier observations do not establish VP3 inventory."
      },
      "kit_items": [
        {
          "product_id": "5bd1742b-860e-4136-8a85-e0bc4044bd12",
          "quantity": 1,
          "included_with_product_id": null
        },
        {
          "product_id": "4ddf4a4f-1b2b-49a5-8557-70e1fc2b8dec",
          "quantity": 1,
          "included_with_product_id": null
        },
        {
          "product_id": "d739cf08-d76b-48be-80c0-1974f76e4672",
          "quantity": 1,
          "included_with_product_id": null
        },
        {
          "product_id": "296add93-dab6-4db4-8a95-0b1fff808b39",
          "quantity": 2,
          "included_with_product_id": null
        },
        {
          "product_id": "7563731d-da61-4515-80b6-79242550d4f9",
          "quantity": 1,
          "included_with_product_id": null
        }
      ]
    },
    {
      "seed_key": "screen-camera-starter-v1",
      "id": "505b135c-bb07-414c-8612-bf00afff5c7d",
      "kit_id": "screen-camera-starter-v1",
      "sku": "VP3-KIT-SCREEN-CAMERA-V1",
      "title": "VP3 Screen + camera starter kit",
      "description": "Itemized S31 multimedia prototype kit with the supplied touch LCD and fitted camera, one enclosed speaker, V25 battery and its included charging cable, two USB data cables and a 3 A USB-C wall supply. Exact board availability and the portable-power revision require confirmation.",
      "hardware_revision": "S31 sourcing proposal 2026-12-01",
      "image_url": "",
      "details": {
        "manufacturer": "VP3",
        "mpn": "VP3-KIT-SCREEN-CAMERA-V1",
        "hardware_catalog_ref": "screen-camera-starter-v1",
        "specs": [
          {
            "name": "Board target",
            "value": "ESP32-S31-Korvo-1 V1.1; exact distributor board currently on backorder."
          },
          {
            "name": "Included assembly parts",
            "value": "Touch LCD and fitted camera are included in the S31 package price."
          },
          {
            "name": "Included battery accessory",
            "value": "V25 charging cable is included in the battery price; data capability is unverified."
          },
          {
            "name": "Bench power",
            "value": "SC0445 supplies 5.1 V / 3 A through its captive USB-C lead."
          },
          {
            "name": "Portable power",
            "value": "V25 plus USB-A-to-C cable is documented to about 2 A per port; validate a reduced-load configuration."
          },
          {
            "name": "Inventory",
            "value": "Complete prepacked kits; no automatic deduction from loose component stock."
          },
          {
            "name": "Installation",
            "value": "VP3 SDK release and real hardware compatibility remain unverified."
          }
        ],
        "sources": [
          {
            "label": "Espressif S31 package and power requirements",
            "url": "https://docs.espressif.com/projects/esp-dev-kits/en/latest/esp32s31/esp32-s31-korvo-1/user_guide.html"
          }
        ],
        "supplier_offers": [],
        "notes": "An ESP32-S3 board is not an automatic replacement for this S31 kit. Do not publish a confirmed shipping date from supplier estimated inbound dates. Approve the actual supplier lot, camera variant and battery revision before sale."
      },
      "kit_items": [
        {
          "product_id": "1fe1a037-0354-49e2-8f38-2406a34f019f",
          "quantity": 1,
          "included_with_product_id": null
        },
        {
          "product_id": "4e2997ff-b7fe-46f4-816b-a0c2de3c49a0",
          "quantity": 1,
          "included_with_product_id": "1fe1a037-0354-49e2-8f38-2406a34f019f"
        },
        {
          "product_id": "d7289479-d1c9-46f9-8ef0-daca4f24ba0b",
          "quantity": 1,
          "included_with_product_id": "1fe1a037-0354-49e2-8f38-2406a34f019f"
        },
        {
          "product_id": "c8c40809-4df5-463c-8db0-686a3c8ba624",
          "quantity": 1,
          "included_with_product_id": null
        },
        {
          "product_id": "a3bc1955-638c-4a4d-808d-9950eef138a6",
          "quantity": 1,
          "included_with_product_id": "c8c40809-4df5-463c-8db0-686a3c8ba624"
        },
        {
          "product_id": "d739cf08-d76b-48be-80c0-1974f76e4672",
          "quantity": 1,
          "included_with_product_id": null
        },
        {
          "product_id": "2a817071-3fac-4119-8b9b-5d5b6187f248",
          "quantity": 2,
          "included_with_product_id": null
        },
        {
          "product_id": "0926a38f-e0bf-4ba3-8a21-e48d873a0c76",
          "quantity": 1,
          "included_with_product_id": null
        }
      ]
    }
  ]
}
VP3_HARDWARE_STORE_CATALOG_JSON_V1,
    true, 32, JSON_THROW_ON_ERROR
);
