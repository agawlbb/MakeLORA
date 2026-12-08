## December 8, 2026 — request-driven PHP correction released

Backend deployment and TestFlight build **20** finished and verified. App source
`1b62b3c`; backend `47c7467`; infrastructure `aba2491`. Release workflow
[48072324669](https://github.com/agawlbb/MakeLORA/actions/runs/48072324669) uses
the existing standard `xcode-27` runner. Apple reports VALID, not expired,
IN_BETA_TESTING, and automatic notification enabled. The build belongs to the
existing internal group with its single intended tester; no individual testers,
new groups, public links or audience expansion were introduced.

The app opens an authenticated PHP status stream only while its visible
foreground screen displays pending work. The separate event container and
permanent FileBeans connection are removed. One-time PHP tasks handle real
pending deadlines, with recovery capped at twelve hours. Historical job metadata
is corrected, all completed-job deadlines are cleared, and saved media remains.
Public TLS/authentication checks, real PHP streams, FileBeans connection lifecycle,
disconnect cleanup, VM SQL migration/race checks, provider/media mocks, server CI,
and the full iPad test/build/sign/upload path pass. The original shared frontend
and fourteen unrelated container IDs are preserved. Temporary verification state,
retired image/source/coordination files and disposable test caches are removed;
no local IPA, image archive or deployment bundle was retained. Disposable
processing artifacts from builds 19 and 20 are removed after recording these
verification conclusions.

Build 19 completed earlier with the superseded app-wide connection; its old event
route now returns 403 so it stops reconnecting. Use build 20 for scoped live status.

## One-time setup

Register this bundle identifier in Apple Developer → Certificates, Identifiers & Profiles → Identifiers. At [App Store Connect → Apps](https://appstoreconnect.apple.com/apps), choose **+ → New App** and use platform **iOS**, name **MakeLORA**, primary language **English (U.S.)**, bundle ID **dev.makelora.app**, and SKU **MakeLORA**. Apple requires its website for creating app records; API keys cannot perform this initial step. Give the intended tester access to this app. The release script creates a private internal group if needed and verifies that no other testers or public links can receive the build. Add the configured sole tester to that group through App Store Connect → TestFlight → Internal Testing. The API cannot perform this internal tester assignment. Builds may be uploaded while the group is empty; distribution verification waits for its intended tester. The tester must be an existing App Store Connect user with access to this app. Complete any outstanding Apple agreements.

Add these Actions secrets to MakeLORA, reusing the original private credentials used by FanControlWatch:

- `TESTFLIGHT_TESTER_EMAIL` — the sole intended tester; kept out of public source and logs
- `ASC_KEY_ID`
- `ASC_ISSUER_ID`
- `ASC_PRIVATE_KEY` — original `.p8` contents
- `IOS_DEVELOPMENT_CERT_P12` — base64-encoded existing certificate export with private key
- `IOS_DEVELOPMENT_CERT_PASSWORD`

Never commit these values or paste them into chat. GitHub secret values cannot be read back or copied directly between repositories. If the original files are unavailable, grant access to existing organization secrets where applicable, or have the credential owner supply the originals through GitHub's secret fields. Do not extract secrets through workflow logs or artifacts and do not revoke FanControl's working credentials.

The API key needs access to the new app, upload/TestFlight permissions, and the certificate/identifier/profile operations used by Xcode automatic signing. Existing signing material stays valid for FanControl. Provisioning for MakeLORA must use its own bundle identifier.

## Validation

`Validate iPad app` runs on pushes to main and feature/fix branches, pull requests, or manual dispatch. It uses the GitHub `xcode-27` runner with Xcode 27.2 explicitly selected and both iPhoneOS and iPhoneSimulator SDKs verified as 27.2, runs `swift test`, generates the Xcode project, and runs application tests on an available iPad simulator. Validation has no Apple credentials and performs no upload.

## Signed build and upload

Run **TestFlight** manually with a positive, unused build number. Leave **Upload signed build to TestFlight** off to verify signing and retain an IPA for seven days. The workflow checks credential availability before starting a Mac and checks uploaded build numbers before archiving.

Enable upload only for an intended release. The workflow runs tests, archives, exports and verifies the distribution signature, uploads to Apple, waits for processing, and assigns/verifies the build in the existing internal group. Processing evidence is retained for seven days. It does not add testers or submit to the public App Store.

Temporary signing files and the runner keychain are removed at cleanup. If upload succeeds but processing verification fails, inspect App Store Connect before rerunning; the build number may already be used.

## Certificate package compatibility

A correct PKCS12 password can still produce macOS's “MAC verification failed” error when the package was exported with OpenSSL 3's default encryption. Re-export the existing certificate and private key using `PBE-SHA1-3DES` for both key and certificate encryption and `sha1` for the package MAC, then update `IOS_DEVELOPMENT_CERT_P12` with the new base64 package. Keep private files outside Git. This changes the package format only; do not create or revoke a certificate to solve this import error.

## Verify an existing upload

If upload succeeds but processing or group verification fails, rerun **TestFlight** with the same build number and **Verify an existing upload without building or uploading** enabled. This skips compilation, signing, the unused-build-number check and upload, and reports internal group membership counts without publishing tester emails. A populated private internal group for the sole intended tester takes precedence over an empty default group.

## FileBeans dataset trial — TestFlight 13 (November 19, 2026)

Published **0.1.0 (13)** from `f62babc` on `feature/filebeans-datasets`.
[Publication workflow](https://github.com/agawlbb/MakeLORA/actions/runs/44597039231)
passed simulator tests, distribution signing, upload and existing internal tester
verification. Apple build `32dff6d2-23a1-439d-bd08-1703af037feb` is **VALID /
IN_BETA_TESTING**, with automatic internal notification enabled.

The matching MakeLORA and FileBeans servers are deployed and their live
connection/authentication checks pass. See
[trial deployment and rollback](server/deploy/FILEBEANS-TRIAL.md).
The feature branches remain unmerged pending the owner's decision.

## FileBeans original-source correction — TestFlight 14 (November 19, 2026)

Published **0.1.0 (14)** from `3fdbcf6` on `feature/filebeans-datasets`.
[Publication workflow](https://github.com/agawlbb/MakeLORA/actions/runs/44613430749)
passed simulator tests, signing, upload, Apple processing, and sole internal tester
verification. Apple build `fe3024c0-5b7c-4caf-baa8-c2e15b8ce3ad` is **VALID /
IN_BETA_TESTING**, with automatic internal notification enabled. No testers were
added. Processing evidence is retained in the workflow artifact.

Existing FileBeans sources register as original references without preparation,
copies, or automatic clips. Viewing/editing streams originals; only explicit
export encodes, trims, or crops. The workspace separates Sources, Clips/Pairs,
and Export. Uploads and camera capture use a selected FileBeans destination.
Protected access uses the existing mobile unlock flow and inactivity timer.

Matching MakeLORA server `3fdbcf6` and FileBeans API `b5c4c7f` are deployed and
verified. See [deployment evidence](server/deploy/FILEBEANS-TRIAL.md). Feature
branches remain unmerged until the owner decides to retain the change. Physical
device capture and editing acceptance remains a user check.

## Wan fixed-duration clips — TestFlight 15 (November 20, 2026)

Published **0.1.0 (15)** from `b2754d1` on `main`. Wan datasets have a
shared clip duration defaulting to five seconds, a movable fixed-length trim
window, and crop preview restricted to the trim. Saving or exporting applies
the shared length to all clips; sources shorter than that length are rejected.

[Upload workflow](https://github.com/agawlbb/MakeLORA/actions/runs/44701281265)
passed iPad tests, signing, and upload. Its initial group-assignment check
received HTTP 422 after Apple processing became VALID. The documented
[verification-only retry](https://github.com/agawlbb/MakeLORA/actions/runs/44703794638)
passed without rebuilding or uploading again: Apple build
`0d877453-b022-4704-a9b9-42a05d91f761` is **VALID / IN_BETA_TESTING**, with
sole internal tester verification and automatic notification enabled.
[Independent app validation](https://github.com/agawlbb/MakeLORA/actions/runs/44700810943)
also passed, including Swift core tests and iPad simulator tests.

Deployed the matching MakeLORA server using the existing VM-to-VPS deployment
script, preserving private settings and datasets. The deployed dataset API
SHA-256 matched the prepared source. Live checks passed: both current and
compatibility device APIs returned unauthenticated HTTP 401; management and
private-path requests with an invalid session redirected to sign-in. All 12
synthetic dataset API tests passed before deployment. No schema migration or
FileBeans service change was required. Physical-device editing remains a user
acceptance check. Runner signing material was cleaned automatically; no local
release artifacts were downloaded.

## Large-video editing and FileBeans picker — TestFlight 16 (November 20, 2026)

Published **0.1.0 (16)** from `3d52391` on `main`.
[Release workflow](https://github.com/agawlbb/MakeLORA/actions/runs/44712362991)
passed 28 iPad app tests, 25 Swift core tests, distribution signing, upload,
Apple processing, and existing sole internal tester verification. Apple build
`6bd9137f-5d5e-485a-8f72-2d0a0d210c71` is **VALID / IN_BETA_TESTING**, with
automatic internal notification enabled. No verification retry was needed.

Remote video timelines avoid full-video thumbnail scans, drag seeks are
coalesced, and preview players prefer a small forward buffer. The media proxy
flushes range responses promptly. The FileBeans picker lists folders first,
then files, alphabetically within each group, and requests FileBeans thumbnails
through the authenticated MakeLORA endpoint.

The matching server was deployed with the existing VM-to-VPS deployment script.
Deployed `datasets.php` and `filebeans.php` SHA-256 hashes matched the prepared
source. Live checks verified HTTP 401 on both device API origins and the
thumbnail endpoint, and HTTP 302 to sign-in for invalid-session management and
private-path requests. An existing source returned an authenticated FileBeans
thumbnail; its signed original URL returned HTTP 206 with exactly the requested
1 KiB range. No dataset or production device records were changed by these
checks. No schema migration or FileBeans deployment was needed.

All 14 dataset API tests and source-only CI verification passed before release.
Physical-device acceptance remains a user check: large-video editing, picker
ordering, and thumbnail display. Runner signing files were removed by workflow
cleanup; no local app archives, release artifacts, or temporary scripts were
retained.

## Continuous scrub previews — TestFlight 17 (November 20, 2026)

Published **0.1.0 (17)** from `2d76281` on `main`.
[Release workflow](https://github.com/agawlbb/MakeLORA/actions/runs/44719514544)
passed 28 iPad app tests, 28 Swift core tests, signing, upload, Apple processing,
and existing sole internal tester verification. Apple build
`48ef60bb-73f5-4cf9-8255-faaffa605269` is **VALID / IN_BETA_TESTING**, with
automatic internal notification enabled. No verification retry was needed.

The scrub-preview fix replaces the trailing 120 ms delay with immediate,
serialized seeks: an active frame read completes while only the latest waiting
position is retained. Releasing the timeline or slider requests the exact final
frame. Regression tests cover continuous dragging, latest-position selection,
precise release, and queue reset. Remote timeline thumbnail scans remain disabled.

No server code changed and no server deployment was performed. Physical-device
acceptance remains a user check for preview updates while dragging through a
large video. Workflow cleanup removed temporary signing material; no local
release artifacts or temporary scripts were retained.

## Animate Replace and FileBeans video editing — TestFlight 18 (November 26, 2026)

Published **0.1.0 (18)** from `5f8db52` on `main`.
[Release workflow](https://github.com/agawlbb/MakeLORA/actions/runs/45812486035)
passed iPad simulator tests, core tests, distribution signing, upload, Apple
processing and existing sole internal tester verification. Apple build
`b12590a1-7dd3-488e-95b6-f94294c30212` is **VALID / IN_BETA_TESTING**, with
automatic internal notifications enabled. No testers were added.

Generation includes Wan 2.2 Animate Replace with a character image and a
FileBeans video. The shared editor offers single-clip trimming and cropping.
Recipes and retries save a revision-pinned FileBeans reference and edit command;
the original stays on FileBeans. Generation prepares a bounded temporary MP4,
uploads the completed file to Replicate Files, passes its hosted URL to the
prediction, and removes the temporary MP4. Run again restores the saved edits.

Deployed the matching server source with the existing VM-to-VPS transfer
procedure. Six generation/API source hashes match `5f8db52`; private settings,
user data and the existing frontend image were preserved. Required schema
columns were already present, so no migration was needed. Live checks verified
the replacement model in the catalog, FFmpeg/ffprobe/timeout/prlimit availability,
FileBeans original-source API connectivity and the active retry timer. Anonymous
model/source APIs return 401, invalid signed-media access returns 403, and
management on `joe.coffeybean.com/MakeLORA/` redirects to sign-in (302).

No registered Wan dataset source was available for a live playback/range check;
physical-device editing and end-to-end generation remain acceptance checks. No
paid prediction was made for verification. Source-only validation and real
FFmpeg trim/crop plus mocked upload/cleanup regressions passed before release.
Runner signing files were removed; no local IPA, deployment bundle, temporary VPS
source copy or image was created or retained.
