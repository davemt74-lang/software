# Connected Phone and Canvas, Phase 3

## On the phone

Choose **Home → Studio → Open photo** or **Files → open an image → Edit in Studio**.
The existing Editor remains dedicated to assignments. Studio requires an approved pairing.
Opening a temporary Files image does not save it. Saving a design explicitly stores an independent local copy.

1. Pick a template or photo. Tap a photo slot to fill it. Choose Canvas for output dimensions and a background.
2. Use Photo for crop, zoom, quarter turns, color and filters. Drag a photo to pan within its frame. Tap text or artwork to select it.
3. Use Layers to move a frame, change stacking order, hide a layer, duplicate it or remove it. Sliders also work without dragging.
4. Save to My designs before closing the app. Saving again advances the current revision. Save a copy to retain an earlier version. Undo and redo are session controls.
5. Choose Home style to set an icon or folder cover, preview a wallpaper, or add flattened copies to My wallpapers. Select two to six for rotation on return to Home. Reset to theme stops rotation. Removing a gallery copy does not remove an applied copy.
6. Export a flattened PNG, JPEG or single-page PDF to share the visible result. Only share an editable .vp3art project with someone who may see all layers, including hidden and cropped material.

## Storage and limits

- Studio makes no requests and cannot spend account AI. Existing phone state checks continue independently. The optional site storage total can include local projects. The Files total excludes Studio.
- Local storage is specific to the site, browser and phone pairing. A browser can evict it. Export important projects before changing a pairing, removing the web app or clearing site data. A destination such as iCloud Drive may sync exported copies.
- A design supports 32 layers, including up to six photos. The source limit is 40 MiB per photo. Supported still images depend on the browser decoder. Studio normalizes orientation and re-encodes local copies, dropping source metadata. It scales edges above 4096 px, limits the sum of working photo areas to 16 megapixels (16,777,216 pixels), and uses previews no larger than 1024 px. Original files stay unchanged.
- Projects contain a versioned recipe followed by normalized raster images. Import checks the header, dimensions, enums, count, byte ranges and image data before replacing the current document. Fonts use system families and can vary across devices. Revisions protect against stale updates to a saved project.
- Home and Files receive independent copies. Clearing Files thumbnails also clears folder covers. The Home settings wallpaper editor can replace a rotation. No new server tables or background jobs are required.

## Verification

Run `node tests/phone-studio-browser-v1.mjs` with the same PHP, Playwright and Chromium setup as the Files suite. Set `VP3_PHONE_WEBKIT=1` for WebKit and optionally `VP3_PHONE_SCREENSHOTS` to a temporary output directory for snapshots and the 60 criteria. Tests run a temporary PHP and SQLite site with two paired phones, synthetic images and account AI off.

On an iPhone 11, check Safari and the installed web app separately. Open a large camera photo, edit and reopen the design, test Home style, save a copy to On My iPhone and inspect the Share sheet. Check a canceled export and low-memory recovery. Automated WebKit results cover the browser engine only.
