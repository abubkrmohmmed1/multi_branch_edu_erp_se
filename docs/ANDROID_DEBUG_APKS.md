# Installing the Android debug apps

The CI workflow builds the two Android debug APKs on pushes to `main`. A repository maintainer can also run it manually from the Actions tab after this workflow is on `main`.

1. Sign in to GitHub and open the repository's Actions tab. Select a successful CI run for `main`.
2. In **Artifacts**, choose `madar-admin-debug` for administration/staff or `madar-family-portal-debug` for families/students.
3. Download the ZIP, extract it, and open the `.apk` on Android. Android may prompt you to allow installations from the app you opened the file with. Install only from this repository's trusted run. The APKs require Android 7.0 (API 24) or newer.

The APKs expire after seven days. They are debug builds for testing, not production releases or iPhone apps. GitHub's fresh runners generate debug signing keys. Android may refuse to install an APK as an update over one signed by a different runner or key. If you uninstall the old test app first, that clears its app data.

Both APKs target the project's current public Fly.io HTTPS API by default. If hosting moves, update the repository Actions variable `MOBILE_API_BASE_URL` to the new public HTTPS API root ending in `/api/v1`, then run CI again. This URL is visible in the app; never put a credential in it. Building an APK does not deploy a backend. Sign-in still requires a running backend and an existing test account.
