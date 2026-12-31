# VP3 Reader 10 for Windows x64

This test reader plays personal VP3M 1.0 and 1.1 files locally. Its test signing identities are disposable. A supplied certificate establishes internal consistency only. Use a separately authenticated digest to identify the intended package. Never add a test certificate to Windows trust or disable operating system security.

## What a listener needs

- A Windows 11 x64 PC with a standard user profile on local NTFS and Microsoft Edge installed in its usual program directory. The browser needs Web Audio, WebAssembly, Ed25519 and X25519. Internet access, app stores, Go, PHP, codec packs and administrator privileges are unnecessary for playback.
- An independently retained reader that includes the correct publisher root and signed history. Keep the original signed snapshot with each delivery. Keep newer approved readers, records and any applicable proof of a pre-incident copy.
- The personal .vp3, the matching .vp3b backup and the separate recovery secret. A factory copy must first be claimed. There is no timed renewal or active-device limit for this restore.

Run the installer once as a standard user. After confirming, it installs a copy in your own Start menu under VP3 Music. The signed page is checked and stored in the matching version directory under %LOCALAPPDATA%\VP3\Readers. The launcher verifies installed bytes before opening Edge. The page prohibits network connections. Browser or OS services outside the reader are governed by local settings. If Windows refuses the development executable, keep protections enabled and open the verified Reader.html directly on a supported computer. Record that the native installation test was blocked.

Open a personal file, choose the backup and enter the separate secret. Use **Verify all**, play, seek and check extras. **Test a recovery kit** checks selected personal files without relying on stored device access. Rows identify the last eight characters of a unit and the credential version locally. Duplicate files count once toward distinct unit coverage. A successful check covers only the files tested. For a signer incident, check each file separately with its matching evidence. The offline test player keeps no library. Close and reopen to retest. Choose **Hide details** for a shared screen. Close the album before handing over the computer. The operating system may remember file names.

## Preservation and upgrades

1. Keep two independent copies of every personal file, signed history, any evidence, backup and reader, in separate places. Store a spare of the secret away from these items. Anyone holding a complete kit can play the corresponding albums. No service can recall old kits.
2. Keep each original file byte for byte. For a copy stored in Music, use **My music → Back up purchase** to export the protected file, root and snapshot. Preserve any separately purchased renditions and extras with their original readers. Use the Edition tab to review the included inventory, issue and recording history. Reader 8 also supports encrypted booklet text, translations and restricted H.264 MP4 with optional AAC-LC audio and text captions. Video needs a compatible browser decoder. Keep the original audio, separate lossless products and any PDF materials. A linked site may change or disappear.
3. Verify the newer release independently. Install it beside the previous reader. Open the original files with the new reader, compare the track order, extras and duration, seek and reboot. Confirm each old kit still opens. Never replace a sole copy. Windows and browser compatibility can change.
4. Changing a backup secret keeps the same credential version. Save the new backup and its secret separately. Test it on every covered file. Keep earlier backups through any incomplete migration. Replacement of the underlying key needs separate assistance for each affected unit. It creates a new credential generation. Replacing one unit cannot recover the others.
5. A reader cannot learn about a compromise while isolated. Import newer signed public history in **Updated verification records**. Retain the update outside browser storage, which can be cleared or scoped to the file location. An affected new restore needs independent evidence for those exact prior bytes. Keep old grants and originals if no evidence exists.
6. Removing only one installed version means deleting its Start menu executable and the corresponding reader folder under LocalAppData. Never delete personal files, protected backups or the last working version.

## Signed recording updates

Keep every protected .vp3u file alongside its original personal copy. Select updates on opening the album or use **Edition → Import signed corrections**. A library stores them only after validation. A one-time session discards them on close. In a recovery test, select a single album when checking its updates. Save the original, current root, snapshots, updates, backup and separate secret. The restore checks supplied history and cannot tell whether newer records exist elsewhere.

A new edition or credential can have different encrypted updates. A corrected statement never changes the tracks. A withdrawal hides the earlier claim on readers with that history. No update erases older offline files. The optional redacted image is a display aid and has no ownership or performer claim.

## Rebuilding the development kit

Use a private local checkout. Build prerequisites are Python 3.12, PHP 8.4 CLI, Node 24, Go 1.24, OpenSSL 3 and osslsigncode 2.9. The Go build uses only the standard library. The checked-in decoder and its rebuild procedure are under [decoder](decoder/README.md). Additional JavaScript dependencies and notices are in the retained source under assets/vp3m/vendor and in fast-hash.mjs. Retain all notices. No production keys, sales permission or production license grant accompany this demonstration.

From a checkout root or the kit's Source directory, provide an approved test directory with root, snapshot.vp3t, current.vp3t and optionally incident. Use only public records. For the retained kit use ../Public as the first argument. A rebuild creates a different disposable identity and requires independent verification.

```sh
python3 tools/vp3-reader/build.py ../Public ../fresh-reader
python3 tools/vp3-reader/check.py ../fresh-reader
```

The checker exercises Authenticode against the development certificate and the independent Ed25519 page signature. It checks the PE architecture and rejects edited copies. Windows system trust, publisher approval and a trusted timestamp remain separate release requirements. The executable supports --install and --verify for isolated testing, with no automatic playback, and returns a nonzero code on failure. Run go test -v . in the tool directory on a Windows test machine to exercise installation in a temporary user profile. No scheduled task, service, telemetry or pairing changes are installed.
