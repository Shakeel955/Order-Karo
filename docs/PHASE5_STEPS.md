# Phase 5: installable app (part 1)

## What is live
- **Service worker** at `/sw.js` (pages always load from the network; styles, scripts and images load instantly from cache; no connection shows a friendly offline page).
- **Install**: Chrome shows an Install button in the Get-the-app card; iPhone shows "Share, then Add to Home Screen".
- **Get the app prompt**: signed-in customers on Android or iPhone browsers see a dismissible banner (it returns after 7 days); the Profile page always has the card. It never shows inside the installed app.
- **Android APK download** appears in that card once you fill the settings below.
- Sign-in: shorter label, Show/Hide password.

## Building the Android APK (free, no credit card)
1. Open https://www.pwabuilder.com and enter `https://order-karo-woad.vercel.app`. Choose Package for stores, then Android, then Other Android (APK). Package ID example: `pk.orderkaro.app`. Let it generate a new signing key.
2. Download the zip. **Keep the signing key file and its passwords in a private place and back them up** (you need the same key for every update).
3. In the zip, install `app-release-signed.apk` on your phone to test.
4. Upload the APK to your Supabase **public** bucket (Storage > bucket > Upload) and copy its public link.
5. Admin > Settings, fill: Android app (APK) download link (must start with https), version, size, changelog, package name, and the **SHA-256 fingerprint** of your signing key (PWABuilder shows it in `signing-key-info.txt`). Optionally paste the APK checksum.
6. Open `https://order-karo-woad.vercel.app/.well-known/assetlinks.json`: it should now show your package name. That makes the app open full screen without a browser bar.
7. New release: rebuild, upload, change the version and link in Settings.

## Guest ordering
Scanning a table QR code when signed out now offers Order as guest (name optional, no password). Guests cannot pay from a wallet, are hidden from Admin > Users, and are deleted after a day if they never order. Turn it off with the setting Let guests order from a table QR code.

## Landing page
How it works, a menu preview and opening hours now show for signed-out visitors.

## Phone alerts (Web Push) - owner steps
1. Supabase SQL editor: run the whole of `docs/supabase-phase5.sql` once.
2. On your computer run: `php scripts/vapid.php`. It prints VAPID_PUBLIC_KEY and VAPID_PRIVATE_KEY. Add both in Vercel > Settings > Environment Variables (Production), then redeploy. Do not share the private one.
3. A customer opens Profile > Order ready alerts > Turn on. When the kitchen marks their order ready they get a notification even with the app closed. Until the keys exist the card stays hidden and nothing changes.

## Update notice inside the app
When you build the APK in PWABuilder set the start URL to `/?source=app&av=1.0.0` (the version of that build). After you publish 1.1.0 and change the version in Admin > Settings, phones with the older app see "A new version of the app is available" with a download link.

## Still to do
Real-phone test of the APK, push and install on Android and iPhone (owner, at the end).
