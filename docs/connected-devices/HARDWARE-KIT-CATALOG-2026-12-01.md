# VP3 kit component catalog and sourcing review

Research date: **2026-12-01**. Scope: the existing Audio and Screen/Camera starter
kits, their canonical component products, and the shared VP3 Store. The full
machine-readable research source is [`tools/research/hardware-store/catalog-v1.json`](../../tools/research/hardware-store/catalog-v1.json).
Production loads a guarded PHP seed, not a public JSON asset; the editable research
directory is excluded from deployment archives. Core tests enforce an exact match
between the editable JSON and the embedded runtime data.
It contains **13 component products and two itemized kit products**. Twelve
components occur in the standard kits; the thirteenth is an explicitly identified
lower-cost Micro-B cable alternative. Stable product identities are shared where
both kits use the same component.

## Sourcing decision

Prefer **DigiKey** for eight of the nine distinct, chargeable standard-kit part
numbers; buy the **V25 directly from Voltaic**. This gives the audio kit one
preferred supplier and the screen kit two. Manufacturer-included displays,
cameras and charging leads remain individually identifiable products but add no
second charge to the parent assembly. Their standalone replacement prices are
unverified, not zero-dollar retail offers.

This is a researched procurement plan, not a supplier order or an assurance that
every part can ship today. The exact ESP32-S31-Korvo-1 package is backordered at
both checked distributors. The older ESP32-S3-Korvo-2 is a different hardware and
firmware target and is not substituted under the S31 product identity.

[Espressif's own devkit table](https://www.espressif.com/en/products/devkits) also
links an [AliExpress sample channel](https://fr.aliexpress.com/item/1005013174194846.html?gatewayAdapt=glo2fra)
for the exact S31 board and shows a $59 sample reference price. The merchant page
returned HTTP 403. Its current price, stock, quantity and delivery remain
unknown, so this route is retained as a lead and is not used in the kit estimate.
A bounded check of other suppliers did not establish another verified in-stock
source for this exact package.

DigiKey's US product pages rejected direct retrieval with HTTP 403. The offers
therefore explicitly retain `evidence: search_index`, a research date, and notes
about the indexed observation age. Manufacturer pages and Mouser backup board
pages were directly retrieved. Indexed counts are not live inventory, and none
of these supplier counts is VP3-owned stock. All unit prices are quantity-one USD
references excluding delivery, tax and possible tariffs; no volume discount is
assumed. Supplier offers are administrative procurement data and are excluded
from buyer-facing API responses and order snapshots.

## Kit cost and composition

| Kit | Canonical component lines | Charged part types | Preferred procurement estimate | Preferred suppliers |
| --- | ---: | ---: | ---: | --- |
| Audio starter | 5 | 5 | **$53.41** | DigiKey |
| Screen/camera starter | 8 | 5 | **$129.92** | DigiKey + Voltaic |

The estimates sum the selected supplier's first offer and the explicit per-kit
quantity, skipping `included_with_product_id` children. They do not set VP3's
retail kit price or imply shared loose-component inventory. Production seeds are
drafts with retail prices and owned stock unset and readiness unapproved. An
administrator can publish individual components as quote listings while defining
a separately approved packed-kit price and packed-kit stock.


### VP3 Audio starter kit

SKU: `VP3-KIT-AUDIO-V1`. Product ID: `aa40aa2a-d645-4d9b-8752-d02e5283e918`.

| Included product | Manufacturer part | Qty | Unit sourcing reference | Extended source cost |
| --- | --- | ---: | ---: | ---: |
| ESP32-LyraT-Mini audio development board | ESP32-LYRAT-MINI | 1 | $22.00 | $22.00 |
| Adafruit 2011 protected 2000 mAh LiPo battery | 2011 | 1 | $12.50 | $12.50 |
| Adafruit 3351 enclosed 4 ohm 3 W speaker | 3351 | 1 | $3.95 | $3.95 |
| Same Sky 1 m USB-A to Micro-B data cable | CBL-UA-MUB-10BP | 2 | $5.40 | $10.80 |
| Phihong 5 V 1 A USB-A wall supply | PSAA05A-050QL6-R | 1 | $4.16 | $4.16 |
| **Total** | | | | **$53.41** |

Itemized audio prototyping kit: LyraT-Mini board, protected battery, enclosed speaker, two 1 m USB data cables and a 5 V wall supply. The kit and each component have their own catalog identity. Firmware release, battery polarity and final assembly validation remain separate.

The bill of materials references canonical component products. VP3 sale price and actual complete-kit stock must be set by an administrator. Supplier observations do not establish VP3 inventory.

### VP3 Screen + camera starter kit

SKU: `VP3-KIT-SCREEN-CAMERA-V1`. Product ID: `505b135c-bb07-414c-8612-bf00afff5c7d`.

| Included product | Manufacturer part | Qty | Unit sourcing reference | Extended source cost |
| --- | --- | ---: | ---: | ---: |
| ESP32-S31-Korvo-1 multimedia board package | ESP32-S31-KORVO-1 | 1 | $63.07 | $63.07 |
| ESP32-S3-LCD-EV-Board-SUB3 touch display | ESP32-S3-LCD-EV-Board-SUB3 | 1 | Included with ESP32-S31-Korvo-1 multimedia board package | $0 incremental |
| S31-Korvo-1 factory-fitted DVP camera | Exact standalone code unverified | 1 | Included with ESP32-S31-Korvo-1 multimedia board package | $0 incremental |
| Voltaic V25 always-on USB battery pack | V25 | 1 | $45.00 | $45.00 |
| USB-to-USB-C charging cable supplied with V25 | Exact standalone code unverified | 1 | Included with Voltaic V25 always-on USB battery pack | $0 incremental |
| Adafruit 3351 enclosed 4 ohm 3 W speaker | 3351 | 1 | $3.95 | $3.95 |
| Adafruit 4474 USB-A to USB-C data cable | 4474 | 2 | $4.95 | $9.90 |
| Raspberry Pi SC0445 15 W USB-C supply, white US | SC0445 | 1 | $8.00 | $8.00 |
| **Total** | | | | **$129.92** |

Itemized S31 multimedia prototype kit with the supplied touch LCD and fitted camera, one enclosed speaker, V25 battery and its included charging cable, two USB data cables and a 3 A USB-C wall supply. Exact board availability and the portable-power revision require confirmation.

An ESP32-S3 board is not an automatic replacement for this S31 kit. Do not publish a confirmed shipping date from supplier estimated inbound dates. Approve the actual supplier lot, camera variant and battery revision before sale.

## Readiness score after the build

This is an engineering assessment of this catalog and sourcing phase, not a
claim of production certification. **Score: 8.0 / 10.**

| Area | Earned / possible | Evidence and remaining condition |
| --- | ---: | --- |
| Canonical itemization | 2 / 2 | Stable IDs/SKUs, shared component, quantities and manufacturer-included relationships; invalid graphs rejected. |
| Technical listing quality | 2 / 2 | Manufacturer/MPN, specifications, revision caveats, HTTPS technical references and included/excluded contents; unknown sensor/lot details stated explicitly. |
| Sourcing and price evidence | 1.5 / 2 | Eight of nine charged standard part numbers consolidated at DigiKey; dated USD offers and backups. Direct DigiKey verification is blocked; some observations are indexed. |
| Store and order behavior | 2 / 2 | Editable structured catalog, component links, public/private metadata separation, fresh review on component changes and immutable order contents verified locally. |
| Ready to publish and fulfill | 0.5 / 2 | Draft gating and source estimates are in place. Exact S31 supply, V25 revision/portable-power validation, approved VP3 retail prices/owned stock and deployed payment acceptance remain open. |

### Conditions that matter before fulfillment

- **S31 supply:** both checked distributor offers are backorders. An expected date
  is a supplier estimate and is not a promised VP3 ship date.
- **Screen-kit power:** Espressif calls for 3 A capability when driving high-power
  speakers and powered USB peripherals together. The V25's documented Always On
  USB-A output and Adafruit 4474 lead are about 2 A. The selected SC0445 wall
  supply includes its own 3 A USB-C lead; the portable arrangement remains a
  reduced-load prototype pending measured validation.
- **V25 revision:** Voltaic's drawings index marks the original V25 EOL and lists
  V25-AL while linking to the same product URL. Current product body specifications
  and the 2025 instructions are not fully aligned. Do not assume the builder's
  earlier plastic-case geometry fits the supplied replacement.
- **LyraT lot:** the V1.2 guide names WROVER-E, while distributor text may still
  name WROVER-B. Manufacturer flash descriptions differ. Verify module markings,
  supplied PCB revision and the battery connector polarity before approval.
- **Included assemblies:** the S31 package includes its LCD and fitted camera;
  the V25 includes a charging lead. Actual camera variant and standalone
  replacement SKUs/prices are unresolved. Their records remain useful for
  identification and quotes without inventing a purchasable replacement.
- **Commercial release:** set VP3 retail prices, received stock, permitted
  delivery regions, shipping/tax terms and payment settings, then complete the
  deployed test-mode order. Quantity-one source costs alone do not cover
  packaging, handling, returns or margin.

The firmware/SDK adapters remain unreleased. Hardware ownership registration,
installation, device pairing and authenticated live logs are later lifecycle
work, not evidence implied by an ecommerce purchase.

## Complete component product records

The following records mirror the seed data. Technical facts and caveats are
suitable for the listing; the supplier-offer sections are for VP3 administration.


### ESP32-LyraT-Mini audio development board

- **VP3 SKU:** `VP3-PART-LYRAT-MINI`
- **Canonical ID:** `5bd1742b-860e-4136-8a85-e0bc4044bd12`
- **Hardware catalog identity:** `espressif.lyrat-mini.1_2`
- **Manufacturer / MPN:** Espressif Systems / ESP32-LYRAT-MINI
- **Hardware revision:** V1.2 requested; confirm supplier lot
- **Quantity:** audio 1, screen 0

Mono ESP32 audio development board with microphone, audio electronics, external speaker output, headphone output, microSD and USB programming. V1.2 is the requested VP3 builder revision; confirm the supplied board and module before fulfillment.

| Specification | Value |
| --- | --- |
| Board revision | V1.2 target; the distributor order code does not guarantee the revision. |
| Module | V1.2 guide: ESP32-WROVER-E. Some supplier text still lists WROVER-B. |
| Memory | 8 MB PSRAM. Flash size must be confirmed from the supplied module; manufacturer pages differ. |
| Wireless | 2.4 GHz 802.11 b/g/n Wi-Fi and Bluetooth Classic/BLE. |
| Audio | ES8311 mono codec, ES7243 microphone ADC, onboard microphone and 3.5 mm headphones. |
| External speaker | One 4 ohm speaker, up to 3 W; 2-pin JST-PH / 2.0 mm connection. |
| Power | Dedicated 5 V Micro-B input. Separate Micro-B USB-UART connection. |
| Battery | Single-cell 3.7 V protected battery; onboard AP5056 charging. Check actual connector polarity. |
| PCB outline | 72.0 x 77.0 mm; populated height and enclosure fit are not established. |
| Software | Espressif ESP-IDF / ESP-ADF development support; VP3 SDK adapter is not released. |

Board only. The speaker, battery, USB leads and wall supply are separate kit products. Existing computer, microSD, enclosure and a released VP3 SDK installer are not included.

Technical references:

- [Espressif LyraT-Mini V1.2 guide](https://docs.espressif.com/projects/esp-adf/en/latest/multimedia-boards/dev-boards/get-started-esp32-lyrat-mini.html)
- [Manufacturer mechanical drawing](https://dl.espressif.com/dl/schematics/Layout_ESP32-LyraT-Mini_V1.2_20220317.pdf)

Supplier observations (administration):

- **[DigiKey](https://www.digikey.com/en/products/detail/espressif-systems/ESP32-LYRAT-MINI/11310550)** — $22.00; in stock; observed count 36. Supplier code: `1965-ESP32-LYRAT-MINI-ND`. Checked 2026-12-01; evidence `search_index`.
  DigiKey US direct page returned HTTP 403 during research. Official indexed listing observed 2026-12-01; stock and price require a fresh procurement check. USD quantity-one reference, excluding delivery, tax and any tariff. US category index crawled about two weeks earlier; 36 units shown.
- **[Mouser](https://www.mouser.com/en/ProductDetail/Espressif-Systems/ESP32-LyraT-Mini?qs=Cb2nCFKsA8pQPMrYjINZiw%3D%3D)** — $22.44; in stock; observed count 74. Supplier code: `356-ESP32-LYRAT-MINI`. Checked 2026-12-01; evidence `page`.
  Retrieved product page: 74 available. Confirm exact V1.2/WROVER-E board lot; purchase-page description includes older WROVER-B wording.

### ESP32-S31-Korvo-1 multimedia board package

- **VP3 SKU:** `VP3-PART-S31-KORVO-1`
- **Canonical ID:** `1fe1a037-0354-49e2-8f38-2406a34f019f`
- **Hardware catalog identity:** `espressif.s31-korvo-1.1_1`
- **Manufacturer / MPN:** Espressif Systems / ESP32-S31-KORVO-1
- **Hardware revision:** V1.1 target; confirm supplied package
- **Quantity:** audio 0, screen 1

ESP32-S31 multimedia development package with dual microphones, speaker outputs, a factory-fitted DVP camera and the supplied 4.3-inch touch LCD subboard. The camera and display are itemized as included components, without a second charge.

| Specification | Value |
| --- | --- |
| Module | ESP32-S31-WROOM-3; 16 MB flash and 16 MB PSRAM. |
| Wireless | 2.4 GHz Wi-Fi 6, Bluetooth 5.4 including Classic, and IEEE 802.15.4. |
| Audio | Dual microphone array, ES8389 audio processing and two external speaker outputs. |
| Power | Separate USB-C power input; provide 3 A capability for high-power speakers plus powered USB peripherals. |
| Programming | Separate USB-C UART/data port. Board also provides a USB 2.0 Type-A host port. |
| Display in package | ESP32-S3-LCD-EV-Board-SUB3: 4.3-inch, 800 x 480 capacitive-touch RGB display. |
| Camera in package | DVP camera is fitted. Exact sensor depends on the shipped board variant. |
| Storage | microSD/TF card slot; a card is not included in this VP3 kit. |
| PCB outline | 106.50 x 89.20 mm overall; 83.20 mm is the main rectangular body only. |
| Software | Espressif development framework support; a released VP3 board adapter is not available. |

The exact S31 package is backordered at the checked distributors. ESP32-S3-Korvo-2 is a different board, display, pinout and firmware target and must not be substituted automatically. The V25 battery path is approximately 2 A per USB-A port; use the listed 3 A wall supply for a full-load bench configuration and validate portable operating loads.

Technical references:

- [Espressif S31-Korvo-1 V1.1 guide](https://docs.espressif.com/projects/esp-dev-kits/en/latest/esp32s31/esp32-s31-korvo-1/user_guide.html)
- [Manufacturer mechanical drawing](https://dl.espressif.com/schematics/esp32-s31-korvo-1-dimensions.pdf)

Supplier observations (administration):

- **[DigiKey](https://www.digikey.com/en/products/detail/espressif-systems/ESP32-S31-KORVO-1/29821764)** — $63.07; backorder; observed count 0. Supplier code: `1965-ESP32-S31-KORVO-1-ND`. Checked 2026-12-01; evidence `search_index`.
  DigiKey US direct page returned HTTP 403 during research. Official indexed listing observed 2026-12-01; stock and price require a fresh procurement check. USD quantity-one reference, excluding delivery, tax and any tariff. Index: zero stock and 21-week standard lead time. Regional USD page estimates one unit on 2027-04-13; this is not a VP3 delivery commitment.
- **[Mouser](https://www.mouser.com/en/ProductDetail/Espressif-Systems/ESP32-S31-Korvo-1?qs=bDnubaabCY%2FyC%2FSm%252BuAIkg%3D%3D)** — $62.34; backorder; observed count 0. Supplier code: `356-ESP32S31KORVO1`. Checked 2026-12-01; evidence `page`.
  Retrieved page: zero stock; estimated incoming 45 on 2027-01-05 and 198 on 2027-02-01; 20-week factory lead. Dates are supplier estimates, not guaranteed availability.

- **[Espressif sample channel (AliExpress)](https://fr.aliexpress.com/item/1005013174194846.html?gatewayAdapt=glo2fra)** — current price and stock unknown; checked 2026-12-01; evidence `unknown`.
  The official Espressif devkit table gives a $59 sample reference and links this exact item. The merchant page was inaccessible, so the reference is not treated as an obtainable checkout price and is excluded from kit estimates.

### Adafruit 2011 protected 2000 mAh LiPo battery

- **VP3 SKU:** `VP3-PART-LIPO-2000`
- **Canonical ID:** `4ddf4a4f-1b2b-49a5-8557-70e1fc2b8dec`
- **Hardware catalog identity:** `adafruit.2011`
- **Manufacturer / MPN:** Adafruit Industries / 2011
- **Hardware revision:** Adafruit product 2011
- **Quantity:** audio 1, screen 0

Protected 3.7 V single-cell lithium-ion polymer battery for the audio kit, with a two-pin JST-PH lead. Match the received battery polarity to the LyraT socket before connecting it.

| Specification | Value |
| --- | --- |
| Capacity | 2000 mAh; 3.7 V nominal, single cell. |
| Charging | 4.2 V charge cutoff. Manufacturer describes 500 mA as a recommended charge rate. |
| Protection | Overcharge, overdischarge and short-circuit protection; 3.0 V discharge cutoff. |
| Connector | 2-pin JST-PH lead; Adafruit polarity is not a guarantee of compatibility with other boards. |
| Dimensions | 60 x 36 x 7 mm. |
| Weight | 34 g. |
| Builder compatibility | Audio LyraT kit after polarity verification. S31 has no verified direct raw-LiPo charging connection. |

Technical references:

- [Adafruit product and technical details](https://www.adafruit.com/product/2011)

Supplier observations (administration):

- **[DigiKey](https://www.digikey.com/en/products/detail/adafruit-industries-llc/2011/6612469)** — $12.50; in stock; observed count 4069. Supplier code: `1528-1857-ND`. Checked 2026-12-01; evidence `search_index`.
  DigiKey US direct page returned HTTP 403 during research. Official indexed listing observed 2026-12-01; stock and price require a fresh procurement check. USD quantity-one reference, excluding delivery, tax and any tariff. Index crawled about two weeks earlier, 4069 units shown. Supplier lists ground-only shipping for this battery.
- **[Adafruit](https://www.adafruit.com/product/2011)** — $12.50; in stock; count not asserted. Supplier code: `2011`. Checked 2026-12-01; evidence `page`.
  Manufacturer product page lists in stock without a quantity; supplier shipping eligibility must be checked for the actual order.

### Voltaic V25 always-on USB battery pack

- **VP3 SKU:** `VP3-PART-V25`
- **Canonical ID:** `c8c40809-4df5-463c-8db0-686a3c8ba624`
- **Hardware catalog identity:** `voltaic.v25`
- **Manufacturer / MPN:** Voltaic Systems / V25
- **Hardware revision:** V25 listing; supplied enclosure revision unconfirmed
- **Quantity:** audio 0, screen 1

USB battery pack with always-on USB-A outputs for portable prototypes. The current manufacturer listing is SKU V25; confirm the actual supplied enclosure revision and output limits before approving an installation.

| Specification | Value |
| --- | --- |
| Listed capacity | 6700 mAh / 24 Wh in the current product body. |
| Always-on output | Product page: 5 V / 2 A per USB-A output, 3 A combined across two outputs. |
| Input | Dedicated solar USB-C input and 3.5 x 1.1 mm input: 5-6 V / 2 A. |
| PD port | Top USB-C PD input/output must not be used while relying on the documented Always On mode. |
| Listed dimensions | 80 x 82 x 24 mm, 230 g; manufacturer documentation also lists a newer aluminum-body revision. |
| Included cable | One USB-to-USB-C charging cable. Data-transfer capability is not documented. |
| Revision status | Documentation index marks original V25 EOL and lists V25-AL; both link to the same current V25 product page. |
| Screen-kit limit | The documented V25 plus USB-A-to-C cable path is about 2 A; full S31 speaker/peripheral loading calls for 3 A. |

Existing builder geometry describes the earlier plastic V25. It must not be treated as verified geometry for an aluminum replacement. The 2025 instructions and product page do not fully reconcile their output-current statements; use the conservative documented 2 A per-port limit pending confirmation.

Technical references:

- [Current Voltaic V25 product listing](https://voltaicsystems.com/v25/)
- [Manufacturer revision / drawings index](https://voltaicsystems.com/drawings-models/)
- [2025 aluminum-family instructions](https://voltaicsystems.com/content/batteries/V25_50_75_Instructions_2025.pdf)

Supplier observations (administration):

- **[Voltaic Systems](https://voltaicsystems.com/v25/)** — $45.00; in stock; observed count 1735. Supplier code: `V25`. Checked 2026-12-01; evidence `page`.
  Manufacturer page retrieved 2026-12-01: $45.00, Current Stock 1735. Documentation index marks the original V25 EOL and lists V25-AL; confirm supplied body revision and per-port current before purchase. No distinct V25-AL quote is assumed.

### Adafruit 3351 enclosed 4 ohm 3 W speaker

- **VP3 SKU:** `VP3-PART-SPEAKER-4R-3W`
- **Canonical ID:** `d739cf08-d76b-48be-80c0-1974f76e4672`
- **Hardware catalog identity:** `adafruit.3351`
- **Manufacturer / MPN:** Adafruit Industries / 3351
- **Hardware revision:** Adafruit product 3351
- **Quantity:** audio 1, screen 1

Compact enclosed mono speaker with an attached JST-PH lead. One is included in each starter kit; an additional speaker can be sourced separately for a validated stereo configuration.

| Specification | Value |
| --- | --- |
| Impedance and power | 4 ohms, up to 3 W. |
| Dimensions | 70 x 30 x 17 mm. |
| Weight | 26.4 g. |
| Attached lead | 22.5 inches / 571.5 mm; two-pin JST-PH connector, approximately 2 mm pitch. |
| Mounting | Nominal 63 x 24 mm mounting rectangle and 3.4 mm holes; manufacturer notes variation. |
| Compatibility | LyraT recommends a 4 ohm speaker up to 3 W. Verify S31 housing/keying and physical mounting before fulfillment. |

Technical references:

- [Adafruit speaker technical details](https://www.adafruit.com/product/3351)

Supplier observations (administration):

- **[DigiKey](https://www.digikey.com/en/products/detail/adafruit-industries-llc/3351/6612456)** — $3.95; in stock; count not asserted. Supplier code: `3351-ND`. Checked 2026-12-01; evidence `search_index`.
  DigiKey US direct page returned HTTP 403 during research. Official indexed listing observed 2026-12-01; stock and price require a fresh procurement check. USD quantity-one reference, excluding delivery, tax and any tariff. Indexed pages disagree on stock quantity and crawl age; recorded only as observed in stock, without claiming a current count.
- **[Adafruit](https://www.adafruit.com/product/3351)** — $3.95; in stock; observed count 59. Supplier code: `3351`. Checked 2026-12-01; evidence `page`.
  Manufacturer page retrieved 2026-12-01 showed 59 available.

### ESP32-S3-LCD-EV-Board-SUB3 touch display

- **VP3 SKU:** `VP3-PART-SUB3-LCD`
- **Canonical ID:** `4e2997ff-b7fe-46f4-816b-a0c2de3c49a0`
- **Hardware catalog identity:** `espressif.lcd-sub3`
- **Manufacturer / MPN:** Espressif Systems / ESP32-S3-LCD-EV-Board-SUB3
- **Hardware revision:** SUB3 V1.3 reference; confirm supplied revision
- **Quantity:** audio 0, screen 1

The 4.3-inch touch LCD subboard supplied with the S31-Korvo-1 package. It is an individual component identity in the kit; the supplier board-package price already includes it.

| Specification | Value |
| --- | --- |
| Display | 4.3-inch, 800 x 480 pixels. |
| Interface | RGB565 parallel display interface. |
| Controller | ST7262E43 LCD controller; GT1151 capacitive-touch controller. |
| PCB outline | 106.50 x 83.20 mm. |
| Package relationship | Included with ESP32-S31-Korvo-1; no extra display charge in the kit. |
| Replacement availability | No exact standalone SUB3 replacement offer was verified. Request a supplier quote for a separate replacement. |

Do not substitute the similarly named ESP32-S3-LCD-EV-BOARD 3.95-inch package or an S3-Korvo-2 2.4-inch SPI display.

Technical references:

- [Espressif LCD subboard guide](https://docs.espressif.com/projects/esp-dev-kits/en/latest/esp32s3/esp32-s3-lcd-ev-board/user_guide.html)
- [S31 package contents](https://docs.espressif.com/projects/esp-dev-kits/en/latest/esp32s31/esp32-s31-korvo-1/user_guide.html)

Supplier observations (administration):

- **[Espressif package contents](https://docs.espressif.com/projects/esp-dev-kits/en/latest/esp32s31/esp32-s31-korvo-1/user_guide.html)** — Included with parent; standalone price unverified; included; count not asserted. Supplier code: `Included with ESP32-S31-KORVO-1`. Checked 2026-12-01; evidence `manufacturer_included`.
  Zero incremental cost within the purchased S31 package. This is not a separately free or stocked product.

### S31-Korvo-1 factory-fitted DVP camera

- **VP3 SKU:** `VP3-PART-S31-CAMERA`
- **Canonical ID:** `d7289479-d1c9-46f9-8ef0-daca4f24ba0b`
- **Hardware catalog identity:** `espressif.s31-korvo-1.1_1.camera`
- **Manufacturer / MPN:** Espressif Systems / not established
- **Hardware revision:** Factory-fitted variant; sensor confirmation required
- **Quantity:** audio 0, screen 1

Camera component already installed on the S31-Korvo-1 mainboard. The actual sensor and replacement ordering code must be confirmed from the supplied board.

| Specification | Value |
| --- | --- |
| Interface | DVP camera connection on the S31-Korvo-1. |
| Supported sensor variants | Espressif Board Manager supports OV3660 or SC101IOT; it can detect the populated sensor at runtime. |
| Guaranteed sensor | Not established from the distributor order code; confirm the actual lot. |
| Package relationship | Already fitted to the S31 mainboard; no second camera charge. |
| Replacement availability | Exact replacement SKU, price, dimensions and stock are not verified. |

An installed camera does not enable capture permission. No fixed resolution or exact sensor is promised without a supplied-unit identification.

Technical references:

- [Espressif Board Manager sensor variants](https://docs.espressif.com/projects/esp-board-manager/en/latest/references/boards/esp32_s31_korvo_1.html)
- [S31 package contents](https://docs.espressif.com/projects/esp-dev-kits/en/latest/esp32s31/esp32-s31-korvo-1/user_guide.html)

Supplier observations (administration):

- **[Espressif package contents](https://docs.espressif.com/projects/esp-dev-kits/en/latest/esp32s31/esp32-s31-korvo-1/user_guide.html)** — Included with parent; standalone price unverified; included; count not asserted. Supplier code: `Factory-fitted camera`. Checked 2026-12-01; evidence `manufacturer_included`.
  Included in the S31 board-package price; standalone replacement needs a verified sensor and supplier quote.

### Same Sky 1 m USB-A to Micro-B data cable

- **VP3 SKU:** `VP3-PART-USB-A-MICRO-B-1M`
- **Canonical ID:** `296add93-dab6-4db4-8a95-0b1fff808b39`
- **Hardware catalog identity:** `same-sky.cbl-ua-mub-10bp`
- **Manufacturer / MPN:** Same Sky / CBL-UA-MUB-10BP
- **Hardware revision:** CBL-UA-MUB-10BP
- **Quantity:** audio 2, screen 0

Shielded USB 2.0 data and charging cable with USB-A and Micro-B male connectors. The audio kit uses two: one for power and one for the UART programming connection.

| Specification | Value |
| --- | --- |
| Connectors | USB-A male to Micro-B male. |
| Data | USB 2.0, up to 480 Mbps; data and charging. |
| Length | 1000 mm / 1 m. |
| Current rating | Manufacturer rating: 1 A. |
| Construction | Black PVC, shielded, nominal diameter 4.7 mm. |
| Operating temperature | -20 to 80 C. |
| Kit quantity | Two per audio starter kit. |

Manufacturer and distributor conductor-gauge descriptions differ. The listing intentionally does not promise a specific wire gauge.

Technical references:

- [Same Sky manufacturer specifications](https://www.sameskydevices.com/product/interconnect/cable-assemblies/usb-cables/cbl-ua-mub-10bp)

Supplier observations (administration):

- **[DigiKey](https://www.digikey.com/en/products/detail/same-sky-formerly-cui-devices/CBL-UA-MUB-10BP/13680702)** — $5.40; in stock; observed count 2752. Supplier code: `2223-CBL-UA-MUB-10BP-ND`. Checked 2026-12-01; evidence `search_index`.
  DigiKey US direct page returned HTTP 403 during research. Official indexed listing observed 2026-12-01; stock and price require a fresh procurement check. USD quantity-one reference, excluding delivery, tax and any tariff. US category index crawled about two weeks earlier; 2752 units shown. Chosen over the lower-stock Adafruit 592 cable.

### Adafruit 4474 USB-A to USB-C data cable

- **VP3 SKU:** `VP3-PART-USB-A-C-DATA`
- **Canonical ID:** `2a817071-3fac-4119-8b9b-5d5b6187f248`
- **Hardware catalog identity:** `adafruit.4474`
- **Manufacturer / MPN:** Adafruit Industries / 4474
- **Hardware revision:** Adafruit product 4474
- **Quantity:** audio 0, screen 2

USB-A to USB-C cable for UART/data and a validated USB-A battery-power path. Two are listed in the screen kit; the wall power supply has its own captive USB-C lead.

| Specification | Value |
| --- | --- |
| Connectors | USB-A male to USB-C male. |
| Data and power | USB data and 5 V power; manufacturer states approximately 2 A maximum. |
| Length | Approximately 3 feet / 1 m. |
| Construction | Nominal 4.5 mm diameter; 28 AWG data and 24 AWG power conductors. |
| USB-C negotiation | Not a USB-C PD negotiating cable; do not advertise it as the 3 A screen wall-power lead. |
| Kit quantity | Two per screen kit for UART/data and the optional USB-A battery path. |

Technical references:

- [Adafruit cable specifications](https://www.adafruit.com/product/4474)

Supplier observations (administration):

- **[DigiKey](https://www.digikey.com/en/products/detail/adafruit-industries-llc/4474/11587355)** — $4.95; in stock; observed count 927. Supplier code: `1528-4474-ND`. Checked 2026-12-01; evidence `search_index`.
  DigiKey US direct page returned HTTP 403 during research. Official indexed listing observed 2026-12-01; stock and price require a fresh procurement check. USD quantity-one reference, excluding delivery, tax and any tariff. Index crawled about two weeks earlier; 927 units shown.
- **[Adafruit](https://www.adafruit.com/product/4474)** — $4.95; out of stock; observed count 0. Supplier code: `4474`. Checked 2026-12-01; evidence `page`.
  Manufacturer listing retrieved 2026-12-01 was out of stock.

### Phihong 5 V 1 A USB-A wall supply

- **VP3 SKU:** `VP3-PART-USB-A-5V-1A`
- **Canonical ID:** `7563731d-da61-4515-80b6-79242550d4f9`
- **Hardware catalog identity:** `phihong.psaa05a-050ql6-r`
- **Manufacturer / MPN:** Phihong USA / PSAA05A-050QL6-R
- **Hardware revision:** PSAA05A-050QL6-R
- **Quantity:** audio 1, screen 0

Compact US-plug USB-A power supply for the audio bench kit. Its USB cable is a separate listed kit item.

| Specification | Value |
| --- | --- |
| Output | 5.0 V DC, 1.0 A, 5 W; USB-A receptacle. |
| Input | 90-264 VAC, 47-63 Hz; fixed US blades. |
| Body | 55.5 x 33.5 x 20.8 mm; 25 g. |
| USB charging | BC1.2 charging identification; D+ and D- shorted in the supply. |
| Cable | Sold separately; the kit includes the selected Micro-B cable. |
| Manufacturer ratings | Datasheet lists Level VI efficiency and cULus 62368-1 / PSE approvals. |

Technical references:

- [Phihong product](https://www.phihong.com/products/adapters/psaa05a-050ql6-r/)
- [Phihong datasheet](https://www.phihong.com/wp-content/uploads/PSAA05A-050QL6.pdf)

Supplier observations (administration):

- **[DigiKey](https://www.digikey.com/en/products/detail/phihong-usa/PSAA05A-050QL6-R/6560437)** — $4.16; in stock; observed count 9264. Supplier code: `993-1394-ND`. Checked 2026-12-01; evidence `search_index`.
  DigiKey US direct page returned HTTP 403 during research. Official indexed listing observed 2026-12-01; stock and price require a fresh procurement check. USD quantity-one reference, excluding delivery, tax and any tariff. The newer product index was about two weeks old and showed 9264 available; an older category index showed 9500.

### Raspberry Pi SC0445 15 W USB-C supply, white US

- **VP3 SKU:** `VP3-PART-USB-C-5V-3A-US`
- **Canonical ID:** `0926a38f-e0bf-4ba3-8a21-e48d873a0c76`
- **Hardware catalog identity:** `raspberry-pi.sc0445`
- **Manufacturer / MPN:** Raspberry Pi / SC0445
- **Hardware revision:** SC0445 / KSA-15E-051300HU
- **Quantity:** audio 0, screen 1

Official white US-plug Raspberry Pi USB-C power supply with a captive cable. Selected for the S31 screen kit as a 3 A wall-power source; validate the completed kit under its intended load.

| Specification | Value |
| --- | --- |
| Output | 5.1 V DC / 3.0 A via USB-C. |
| Input | 100-240 VAC rated, 50/60 Hz; US Type A plug. |
| Hardware model | KSA-15E-051300HU; SC0445 is white US, SC0218 is black US. |
| Captive lead | 1.5 m, 18 AWG USB-C cable included; do not add a separate power-lead charge. |
| Body | Distributor dimensions: 45 x 45 x 27 mm. |
| Protection | Short-circuit, overcurrent and temperature protection described by the manufacturer. |
| Screen-kit use | 3 A wall-power candidate for high-load S31 operation; USB UART uses a separate cable. |

Technical references:

- [Official Raspberry Pi supply product brief](https://pip-assets.raspberrypi.com/categories/501-raspberry-pi-15w-usb-c-power-supply/documents/RP-008244-DS-1-15w-usb-c-power-supply-product-brief)

Supplier observations (administration):

- **[DigiKey](https://www.digikey.com/en/products/detail/raspberry-pi/SC0445/10258760)** — $8.00; in stock; count not asserted. Supplier code: `2648-SC0445-ND`. Checked 2026-12-01; evidence `search_index`.
  DigiKey US direct page returned HTTP 403 during research. Official indexed listing observed 2026-12-01; stock and price require a fresh procurement check. USD quantity-one reference, excluding delivery, tax and any tariff. Newer product/category index observations were about two weeks old and disagreed (7396 vs 7391); older entries showed 2850 or 6076. Current count is deliberately not asserted. White US chosen to consolidate sourcing; confirm stock before procurement.

### USB-to-USB-C charging cable supplied with V25

- **VP3 SKU:** `VP3-PART-V25-CHARGE-CABLE`
- **Canonical ID:** `a3bc1955-638c-4a4d-808d-9950eef138a6`
- **Hardware catalog identity:** `voltaic.v25.included-charge-cable`
- **Manufacturer / MPN:** Voltaic Systems / not established
- **Hardware revision:** Included cable; exact part code unconfirmed
- **Quantity:** audio 0, screen 1

The loose charging cable supplied in the Voltaic V25 package, retained as an itemized component identity. The manufacturer listing does not establish it as a data/programming cable.

| Specification | Value |
| --- | --- |
| Package relationship | One USB-to-USB-C charging cable is included with the V25. |
| Data capability | Not documented; retain the specified UART/data cables in the kit. |
| Standalone SKU | No separate ordering code or price was verified. |
| Dimensions / current | Not specified by the V25 product listing; confirm supplied cable. |

Technical references:

- [V25 package contents](https://voltaicsystems.com/v25/)

Supplier observations (administration):

- **[Voltaic package contents](https://voltaicsystems.com/v25/)** — Included with parent; standalone price unverified; included; count not asserted. Supplier code: `Included V25 charging cable`. Checked 2026-12-01; evidence `manufacturer_included`.
  Included with V25 purchase; no extra charge or independent stock claim.

### Adafruit 592 USB-A to Micro-B data cable

- **VP3 SKU:** `VP3-PART-USB-A-MICRO-B-592`
- **Canonical ID:** `dc97f069-b7c1-49d8-8172-f2754d6873ee`
- **Hardware catalog identity:** `adafruit.592`
- **Manufacturer / MPN:** Adafruit Industries / 592
- **Hardware revision:** Adafruit product 592
- **Quantity:** audio 0, screen 0

Lower-cost alternative audio USB cable. It is a separate product, and is not silently substituted for the selected Same Sky cable in the standard kit.

| Specification | Value |
| --- | --- |
| Connectors | USB-A male to Micro-B male. |
| Data | USB 1.1 / 2.0 data and charging. |
| Length | Approximately 3 feet; distributor lists 914.4 mm. |
| Kit role | Optional substitute, two needed for the audio power/programming arrangement; standard kit uses Same Sky 1 m leads. |

Technical references:

- [Adafruit cable specifications](https://www.adafruit.com/product/592)

Supplier observations (administration):

- **[DigiKey](https://www.digikey.com/en/products/detail/adafruit-industries-llc/592/10669955)** — $2.95; availability unknown; count not asserted. Supplier code: `1528-592-ND`. Checked 2026-12-01; evidence `search_index`.
  DigiKey US direct page returned HTTP 403 during research. Official indexed listings observed 2026-12-01 disagree: an older US English result showed three units, while a newer US Spanish result says available to order and not kept in stock. Current availability and quantity are unverified. USD 2.95 quantity-one reference excludes delivery, tax and any tariff. This lower-cost alternate is not selected for the standard kit.
- **[Adafruit](https://www.adafruit.com/product/592)** — $2.95; out of stock; observed count 0. Supplier code: `592`. Checked 2026-12-01; evidence `page`.
  Manufacturer page retrieved 2026-12-01 showed out of stock.

## Implementation and inventory contract

- The source of truth for live commerce is the database product record. The guarded
  PHP seed is used only by setup/upgrade, not as an automatic overwrite of operator
  changes. Fresh rows are draft/quote/unpriced/unstocked; exact untouched original
  kit drafts can be enriched without changing their product IDs.
- `details_json` contains technical metadata and administrative supplier offers.
  Public projections omit `supplier_offers` altogether.
- `kit_items_json` stores component IDs, quantities and optional
  `included_with_product_id`. A kit cannot reference itself, another kit,
  duplicate members, an absent inclusion parent or a cyclic inclusion chain.
- Paid-ready kits need published component identities. Their loose sale prices
  and stock are independent from the approved packed-kit price and inventory.
- Checkout reviews include current component revisions. Changes require a new
  review. Order lines freeze component IDs, revisions, SKUs, specifications,
  sources, caveats and per-kit/total quantities, with an immutable order-line ID.
- Inventory policy is explicit: `prepacked_kit` or `individual_product`. Buying a
  packed kit consumes that kit SKU once; informational included parts do not
  deduct loose inventory. Assembly reservations and purchasing are future work.

See [VP3 Store implementation and acceptance evidence](HARDWARE-STORE-V1.md) for
current test counts, checkout behavior and deployment conditions.
