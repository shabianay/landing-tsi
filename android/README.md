# TSI Admin (Android)

The website's `/admin` panel as an Android app (Android 8.0+). It is a native shell around the live
panel, so changes deployed to the website appear in the app without a new APK.

- Panel pages and login stay inside the app; WhatsApp, email and public pages open in their own apps.
- Invoice and receipt PDFs open in the phone's PDF viewer; exports are saved to the Download folder.
- "Ingat saya" is ticked by default on the login form.
- Pull down to reload (ignored while a form has unsaved input).

## Build

Needs Android Studio (or JDK 17+ and SDK platform 37), with `local.properties` pointing at the SDK.

```bash
./gradlew assembleRelease   # app/build/outputs/apk/release/app-release.apk
./gradlew assembleDebug     # talks to http://10.0.2.2:8000 (php artisan serve, from the emulator)
```

For a new release, raise `versionCode` and `versionName` in `app/build.gradle.kts`.

## Signing key

`keystore.properties` (not in git) holds `storeFile`, `storePassword`, `keyAlias` and `keyPassword`.
Back up the key and this file: without them an installed app cannot be updated, only uninstalled and
installed again.
