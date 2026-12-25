# Phone app

The interface of `../ui` in a shell made with Capacitor 9. The shell adds only what a page cannot do: an encrypted SQLite file, printing, opening files, sharing and the back button.

| What | Where |
|---|---|
| The interface for the app | `npm run web` builds `../ui` into `www` (not committed) |
| Copy it into both projects | `npm run sync` (Node 24) |
| Android | `npm run android`, or open `android` in Android Studio. Needs Java 21 and Android SDK 37 |
| iPhone | `npm run sync`, then open `ios/App/App.xcodeproj` in Xcode on a Mac |
| Without any of that | GitHub, Actions, "Phone app": the APK is under Artifacts |
| Icon and name | The build on GitHub takes them from the brand of the super admin. By hand: `BRAND_FROM=https://…/pharmacy node art/make.mjs`. Without that: `art/mark.svg` |
| Test of the interface as the app has it | `node --test ../e2e/app.test.mjs` |

## A new brand

Inside the app the name, logo, colours and fonts change by themselves. The icon and name on the home screen are part of the APK: run the workflow "Phone app" again and install the new one. Somebody who added the web page to the home screen needs nothing.

## Pairing

Owner, Settings, Devices gives a code. On the phone: the address of the app (`https://…/pharmacy`), the code, then the PIN. The phone keeps a token, never a cookie. The owner can drop a lost phone in the same place; it is out at once.

## What is kept on the phone

One SQLite file for each shop and branch, encrypted with SQLCipher. The key is made on the phone and lies in its key store. Backups of the phone leave the app out. PDFs and pictures taken are removed when the app starts again.

## Signing

An update installs only over an app with the same signature. Make one key, keep it and its password outside the repository, and lose neither:

    keytool -genkeypair -keystore app.keystore -alias app -keyalg RSA -keysize 4096 -validity 20000

For GitHub: the secrets `APP_KEYSTORE_B64` (`base64 -w0 app.keystore`) and `APP_KEYSTORE_PASSWORD`. Without them each build is signed with a key that is thrown away: good for a trial, and the older app must be removed first.

## Before a store

- `appId` (`app.pharmacycounter`) can never change after the first release. Decide it first: `capacitor.config.json`, `android/app/build.gradle`, the package of the two Java files, and the Xcode project.
- The app has no price, no way to buy and no advertising code. Keep it so: a store would ask for its own payment.
- The Play Store wants a privacy policy, the data safety form and an answer to its questions on health apps.
