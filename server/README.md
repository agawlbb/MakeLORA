# MakeLORA server

The management website is **https://joe.coffeybean.com/MakeLORA/**; the device
API base is **https://coffeybean.com/MakeLORA**. The deployment lives in
`/opt/services/shared-frontend`, using the existing frontend container. Deploy to
the VPS only when explicitly requested. The VM remains the development workspace.

Management requires the existing Firebase sign-in and current `vps_access` claim.
The shared gateway enforces sign-in even for CSS. Device requests use only the
pairing bearer credential; they do not follow browser sign-in redirects. The edge
forwards `/MakeLORA/api.php` to device authentication. The retired `/MakeLORA/events`
route returns 403 so build 19 stops reconnecting.
Management routes continue to require the shared sign-in.

## Deployment

Install PHP dependencies in the VM development container, commit source, then
publish through the existing SSH connection:

```sh
dev bash -lc 'cd /home/dev/projects/MakeLORA/server && composer install --no-dev --prefer-dist'
bash server/deploy-vps.sh
```

The deployment script runs on the VM host, uses `dev ssh vps-admin`, and copies
only server source and dependencies. It does not build or release the iOS app,
change databases, or overwrite private settings/data. VPS routing, authentication,
main-page link and backup policy are tracked in `vps_admin`; keep that runbook
current when changing infrastructure. Deployments use the canonical source and
preserve live private state.

### Boot ordering correction — deployed December 9, 2026

Deployment of `42f6f5e` finished and verified. The installed
`/etc/systemd/system/makelora-pending-work.path` and the matching application
source under `private/makelora/app/deploy` both have SHA256
`a2b136388552114338b11996f9848ba52fc62bc111a143ef7463324ac70a579b`.
The watcher no longer waits for Docker; the worker retains its Docker requirement
and ordering. After daemon reload and watcher restart, the live multi-user boot
transaction passed `systemd-analyze verify` with no dependency diagnostics.

The watcher is enabled and active, the worker remains enabled, the host reports
`running`, and no units are failed. All fifteen production containers retained
their identities, start times, restart counts and health states; private settings
and the worker unit are unchanged. Public management returned 302, unauthenticated
device status 401, and protected video media 403. GitHub validation
[48288755580](https://github.com/agawlbb/MakeLORA/actions/runs/48288755580) passed.
Both atomic-install temporary files were removed; no task artifacts remain.
No reboot was performed during this deployment. No deployment or app build is
pending for this correction.

### Request-driven correction — December 8, 2026

Backend deployment finished and verified from `47c7467` (app client `1b62b3c`).
The dedicated event container introduced earlier on December 8 is removed.
The existing shared frontend remains the PHP backend, with the same container
identity, image, mounts and limits. FileBeans' passive `datasetEventsV1` endpoint
remains available; MakeLORA subscribes only during a foreground export request.
Migration 011 normalized three abandoned starting records into the existing nine
dismissed unconfirmed records, and cleared 45 successful-job check timestamps.
There are zero actionable jobs, retry/status deadlines, SQL connections, live
request sockets, pending markers or timers. Four retained originals support saved
outputs; no media was deleted. All 795 prepared runtime/source files match their
deployed SHA256 values. The shared frontend retains ID `34040c87b41f` and its
December 4 start time; settings fingerprint is unchanged. The old container/image,
outbox/socket, daemon packages and deployment candidates are absent.

TestFlight build 20 is in workflow
[48072324669](https://github.com/agawlbb/MakeLORA/actions/runs/48072324669), with
client source `1b62b3c`, on the standard `xcode-27` runner. Tests, signing and
upload passed; Apple independently reports VALID and IN_BETA_TESTING in the
existing one-tester internal group, with no audience changes. Release finished
and verified. Build 19 completed earlier with the retired app-wide connection.
No FileBeans mobile/Pi changes are needed.

### Media cancellation and TCP retention

The November 20, 2026 investigation reproduced an upstream socket leak when a
client disconnected during `filebeansProxy()`'s cURL write callback on PHP 8.4.27.
PHP's default abort handling terminated execution inside the callback before its
`connection_aborted()` check could return an error to cURL. Reused, idle Apache
workers retained the unread HTTPS sockets after requests ended. Caddy and Docker's
published-port proxy then retained additional queued response data.

The proxy now enables `ignore_user_abort(true)` during `curl_exec()` so the
callback can detect cancellation and return zero, allowing cURL to unwind. A
`finally` block releases the handle and restores the prior abort setting. This
does not continue downloading after a detected cancellation. The regression test
`test_cancelled_media_releases_upstream_socket_in_reused_worker` verifies both
upstream cancellation and stable worker socket counts across repeated requests;
it fails on the original implementation.

At the live inspection, five idle Apache workers retained 79 HTTPS sockets and
about 56 MiB of socket memory. Caddy retained about 92 MiB, including 61 MiB of
queued responses on 19 connections; Docker's host port proxy held about 170 MiB
more. Several transfers had made no progress for over nine hours. These are
incident measurements, not capacity targets.

After an explicitly requested deployment, gracefully recycle the shared
frontend's Apache workers to release previously leaked sockets; replacing source
alone cannot close them. Check Apache, Caddy and host port-proxy queues and socket
memory afterward, then verify representative media delivery and cancellation.
Do not raise host TCP limits as a substitute for releasing these sockets.

Public hosting contains only the gateway and rewrite rules under
`public/MakeLORA`. Server source/vendor live at
`private/makelora/app`, outside the document root. The existing private read-only
mount exposes settings at `/run/site-private/makelora/settings.php`. Configure
`environment=production`, `open_management=false`, and
`base_url=https://coffeybean.com/MakeLORA`. Shared sign-in is checked before
management database access. Errors and request logs must never contain token
values, Authorization headers or POST bodies.

## Persistent data

The dedicated production MariaDB schema/user are both `makelora`; its runtime
account has only SELECT, INSERT, UPDATE and DELETE privileges for that schema.
Private settings contain the generated production password; VM test credentials
are never deployed. Import `schema.sql` explicitly when provisioning an empty
database. Existing migrations are idempotent schema setup for older catalogs;
web requests never create tables.

- Model files: `/opt/services/shared-frontend/data/makelora/files/`.
- Provider token and private sessions:
  `/opt/services/shared-frontend/data/makelora/private/`.
- Database settings: `/opt/services/shared-frontend/private/makelora/settings.php`.

Private data directories are owned by UID/GID 33, mode 0700. Files use mode 0600;
settings use mode 0400. None are in Git or publicly served. The persistent
`replicate-token` file remains until explicitly removed, independently of PHP
session expiry. The frontend accepts it once through a password field and then
shows only the remove control. Save/remove require a session CSRF token. Paired
device provider operations must read the credential server-side after verifying
an active device credential; never send the provider token to a device. No
provider jobs are started without an authenticated generation request.

The production backup policy captures the dedicated database and grants, private
configuration, model files and persistent token. Transient `sess_*` files are
excluded. Restore data to the same paths with the recorded private permissions.
See `vps_admin`'s existing runbook and restore inventory for the full procedure.

## Pairing and compatibility

Invitations use version 1, a fixed HTTPS server URL and a random 256-bit secret.
They expire after five minutes and redeem once under a database row lock. Match
the six-digit code in the app before approval. Device bearer credentials are
stored hashed in MariaDB and in device-only Keychain storage on the app. Revoked
devices lose access on the next request. Pending requests expire after five
minutes. No API can list/manage other devices or create invitations.

The migration preserves existing device records and token hashes. The old
`https://vm.coffeybean.com/makelora/api.php` URL is served directly by the VPS edge,
rewritten to the new device API without redirects or VM dependency. Existing
paired devices keep working. Old browser management URLs redirect to the new
VPS website; new invitations contain the new URL. Do not remove the compatibility
route while existing paired devices still use it.

All API responses are JSON with no-store caching:

- `POST api.php?action=redeem`: JSON `invitation`, `name` (1–100 characters).
  Returns 201 with `deviceID`, `token`, `confirmation`, `status: pending`.
- `GET api.php?action=status`: bearer token; returns device ID/name, confirmation
  and pending/active status. Updates last contact.
- `POST api.php?action=disconnect`: bearer token; revokes that device.
- Invalid/unknown/revoked credentials return 401, expired invitations/pending
  requests 410, invalid input 400, unsupported operations 405, failures 503.

## Private file catalog

The page lists one collapsed row per safetensors file: display name, upload time
and target model. Expanding shows the original filename, hash and inspection
metadata. Device generation uses scoped, signed provider downloads; model binaries are
never committed to Git.

The CLI importer supports `file_storage_directory` from private settings and
requires Python 3 plus PHP CLI. It snapshots source bytes, validates bounded
headers, tensor lengths and offsets, calculates SHA-256, then stores a private
content-addressed file. Identical imports update inspection only, preserving
display name, target model, original filename and upload date. Different bytes
with the same source filename receive distinct storage names. No model is
executed. The scanner rejects unsupported dtypes rather than guessing; inspection
validates the container, not model quality. Run imports only when requested,
with the correct private configuration and write access to private storage.

## Verification

Run isolated checks inside VM development:

```sh
dev bash -lc 'cd /home/dev/projects/MakeLORA && php server/tests/private_session.php'
dev bash -lc 'cd /home/dev/projects/MakeLORA && python3 -m unittest discover -s server/tests -p "test_*.py"'
```

`production_http.py` tests production routing with fixture sign-in, private test
storage and VM `.test-config/makelora.php` database access. The older integration,
catalog and importer scripts also target a disposable VM prototype, not the VPS.
Provision a disposable schema/settings before running those database tests;
never use production credentials for them. Shared Firebase session/claim/revocation
regressions live in `vps_admin`'s `shared-frontend/test-auth.py`.

Live deployment verification must check anonymous management redirects, invalid
Firebase cookies, sign-in return paths, authorized management, CSRF rejection,
private path denial, model checksum, token preservation, and device pairing/status
through both the current and compatibility API URLs. Remove temporary test rows
and credentials afterwards. No iOS build/release is part of a server deployment.


## Mobile generation and shared output gallery

For an existing installation, apply `migrations/004_generations.sql` if generation
has never been installed, then `migrations/005_server_gallery.sql` and
`migrations/006_generation_recovery.sql` and
`migrations/007_generation_retries.sql` and
`migrations/008_generation_recipes.sql` and
`migrations/009_video_generation.sql` before deploying.
New installations use the updated `schema.sql` instead of replaying migrations.
Migration 005 preserves older prediction IDs. PHP requires cURL and outbound
HTTPS access to `api.replicate.com` and `*.replicate.delivery`. The existing saved
Replicate token is reused; no provider credential is returned to a device.

Active paired devices can:
- GET `api.php?action=models` for the weight catalog.
- POST `action=generate` with `model` (catalog SHA-256), `image` (JPEG data URI),
  `prompt`, `aspect_ratio`, `lora_scale`, optional integer `seed`, and optional
  boolean `retry_offline` (omitted means one-shot). Instead of `image`, send
  `source_output_id` to reuse that output’s retained original; supplying both
  is rejected. All model/settings validation still applies.
- GET `action=prediction&id=...` to poll a server job, including a job started by
  another approved device.
- GET `action=gallery` to list the shared server gallery. Pages contain up to 100
  metadata entries and a `next` cursor; pass it as `before` for the next page.
  The first page also includes up to 100 newest unfinished/failed jobs in `jobs`,
  with a single `latestStatus` message and no log history. Prediction polling
  updates that message; successful archival replaces the job tile with images.
- GET `action=generation_details&id=...` for an output’s immutable submitted
  settings, available original flag, and resolved seed when provided. Legacy
  outputs explicitly report missing data.
- GET `action=generation_input&id=...` for its original input JPG in memory.
- GET `action=output&id=...` to view a private archived JPG.
- POST `action=remove_output&id=...` to remove an image for every device.
- POST `action=cancel_retries&id=...` to stop future submission attempts. An
  already accepted provider run can still finish and archive its outputs.
- POST `action=dismiss_generation&id=...` to hide a failed, unconfirmed or active
  generation tile for every device and stop its automatic retries. This does not cancel a paid run or delete its
  outputs. The job/callback record remains so later completion still archives
  images. Dismissal works even when Replicate is unavailable.

Every operation above requires `Authorization: Bearer <active device token>`.
Missing, malformed, unknown and revoked tokens fail authentication; pending
devices cannot access these operations. There are no public output URLs. Images
are served with `Cache-Control: no-store`. The mobile gallery keeps display data
in memory; only an explicit Share request writes a temporary original for the
iOS share sheet, cleaned up on dismissal or the next launch after termination.

Current supported bases are `Qwen/Qwen-Image-Edit-2509` and
`Qwen-Image-Edit-2509`. Other weights remain visible with generation disabled.
The fixed provider endpoint is `qwen/qwen-image-edit-plus-lora`, with JPG output
and safety checking disabled.

The server supplies a one-hour signed `action=weights` URL to Replicate for the
selected private weight. Both GET and HEAD require the same valid signature;
HEAD returns size/type without model bytes. This authorizes only that file and exposes no
device/provider token. It expires independently of device revocation and becomes
invalid if the provider token changes.

### Submission errors and status recovery

Provider failures retain their HTTP category and return an actionable message
with a random diagnostic reference. The server logs only that reference, HTTP
status and transport error code; raw provider bodies, input data, signed URLs
and credentials are excluded. Billing (402), token/access (401/403), validation
(400/422), missing model/prediction (404), throttling (429), and network/provider
outages are distinguished. Create rejections are stored as failed jobs even
without a provider ID. Timeouts/5xx are `unconfirmed`, because the provider may
have accepted the request before the response was lost. Errors include `jobID`,
`jobStatus` and `retryAfter` when applicable.

The app can always submit another generation once the current submission
request ends; it no longer waits on a single locally persisted pending marker.
Old pending markers are retired on upgrade, and jobs are restored from the
server. Status-check failures are inline tile messages with a retry action,
rather than repeated modal alerts. Polling does not create new predictions.

A database claim caches each job's status check for at least ten seconds across
all paired devices. Throttled/failed checks honor the provider's bounded
`Retry-After` delay (default 30 seconds), avoiding a request loop.
Completion callbacks bypass the short cache so archival happens promptly.
A provider prediction returning 404 becomes a failed, dismissible tile.
Dismissal and callback retries never resurrect the tile or delete archived
originals. Migration 006 adds the dismissal and next-check timestamps.

### Offline submission retries

The updated composer enables **Retry temporary failures** by default. With
`retry_offline: true`, one durable gallery tile tracks the initial submission
and up to 24 retries, spaced 30 minutes apart within a 12-hour window. Network
errors, HTTP 408/429 and provider 5xx qualify; authentication, billing and input
errors stop immediately. Accepted predictions use completion callbacks and archival;
a failed inference is not automatically submitted again. The app can close
without stopping the queue. **Stop retries** or **Remove tile** stops future
attempts. Revoking the submitting device also prevents further submissions.

The server privately retains validated input image/prompt/settings under
`private_session_directory/retry-inputs` (directory 0700, files 0600). It removes
retry-payload copies after confirmed acceptance, cancellation or expiry. The worker
cleans expired crash leftovers; existing backups follow their normal retention.
Each attempt creates fresh signed weight/callback URLs and uses the saved
server token. An uncertain submission is reconciled against provider history
before another POST. Missing or ambiguous history pauses retries rather than
risking a blind duplicate; this is not an exactly-once provider guarantee.
Older failed jobs have no retained image and must be submitted again.

After deploying the event service and migration 010, explicitly retire the old timer:

```sh
bash server/deploy/install-retry-worker.sh
```

The installer prepares a systemd path watch and a bounded oneshot PHP task in
`shared-frontend-web-1`; it does not start another container or a recurring timer.
The CLI's `--check` validates prerequisites without processing provider jobs.

### Request streams and single-deadline scheduling

Approved bearer-authenticated GET requests use `action=generation_watch&ids=...`
or `action=dataset_watch&id=...` on `api.php`. Responses are `text/event-stream`
with JSON `snapshot`/`changed` events and a `pending` boolean. `denied` ends revoked
access; `reconnect` renews a bounded request. Snapshot and changes refresh normal
APIs; comment heartbeats do not query SQL or provider status.

Only the visible foreground screen with actionable pending work connects. Each
request occupies one Apache worker, releases PDO and project locks while waiting,
and exits when work completes, the app leaves, or access is revoked. Disconnects
are detected on output; the cancellation regression releases within two 15-second
heartbeats. A broken network is bounded by the five-minute request deadline. Limit: one request per device, four overall.
Reconnection is limited to a still-visible pending screen and backs off to 30s.

Generation mutations wake active requests via four fixed private Unix datagram
sockets. There is no durable UI notification outbox, hub, child-task pool, or
always-on PHP process. Dismissed history and old labels do not establish pending
work: a real accepted provider job or an eligible retained retry request is needed.

A pending export request opens FileBeans' authenticated `/v1/datasets/events`
WebSocket. Its initial notification reconciles the selected export after
subscription, closing the snapshot/handshake race. Further relevant events fetch
status; no periodic FileBeans job fetch occurs. Ordinary dataset GETs read saved
state. Closing the request or finishing the export closes upstream too. Passive
notifications and keepalives do not extend FileBeans vault unlock activity.

Composer retains stable `amphp/websocket-client` 2.0.2 and protocol 2.0.5; the
server package and dedicated HTTP server are removed. FileBeans stays on its
existing deployed image; no FileBeans app release is necessary for this correction.

A job mutation publishes a small private `work/requested` marker. The host's
`makelora-pending-work.path` uses kernel file notifications, not a polling process.
Its oneshot executes `bin/retry-generations.php` as UID/GID 33:33 inside the
existing PHP container, under an inner 780-second execution bound. PHP returns
only the next deadline as JSON. The lightweight host helper validates it and arms
one absolute calendar timer, or removes the timer when no work remains. The same
service reconciles once at boot; concurrent request markers remain for another
pass. No Docker socket or systemd privileges enter the application container.

The path watcher starts before `paths.target` and `basic.target`, without waiting
for Docker. Only `makelora-pending-work.service` requires and starts after Docker.
Ordering the watcher after Docker creates a boot cycle through `paths.target`
and `basic.target`, which can cause systemd to drop Docker's start job.

Submission retries keep their existing 30-minute/12-hour limits. Accepted jobs
use callbacks first, then recovery after 5, 10, 20, and 30-minute intervals,
respecting longer provider backoff. Recovery stops twelve hours after the original
submission: state becomes unconfirmed, all automatic deadlines clear, and watching
ends. Explicit checks and later valid callbacks still work; no new prediction is
submitted for uncertain acceptance. Terminal updates clear scheduling timestamps.

Only actual expiring private inputs arm cleanup. Originals supporting saved
outputs never create idle cleanup wakes. Migration 011 clears obsolete timestamps
on completed jobs and normalizes dismissed, old, non-retry submissions without
asserting provider failure or deleting their history. It never contacts Replicate.

Requested rollout: validate and install prepared source, apply migration 011,
install the path/oneshot supervisor, retire only the event container/upstream,
and gracefully reload PHP/Caddy. Remove obsolete source and its unused image after
live checks. Preserve the shared frontend container and every unrelated project.
TestFlight uses the next unused build number and standard `xcode-27` runners.

Tests: `test_job_watch.py` exercises real PHP streams with disposable SQLite and
HTTPS/WebSocket FileBeans fixtures; `test_scheduler.py` checks timer/marker races
without touching systemd. `test_boot_order.py` verifies an isolated boot transaction
with `systemd-analyze`, including a reproduction of the former Docker ordering
cycle; it does not start services. PHP mocks and VM temporary SQL tables cover
lifecycle, expiry, late callbacks, advisory locks and metadata cleanup.

### Gallery viewing and rerunning

The app opens gallery photos full screen, fitting the available iPad/iPhone
viewport. Pinch/pan supports up to 6× fitted size; double-tap toggles 2×/fit.
Swipe between gallery images while fitted. Below the photo, **View settings**
shows the immutable submission snapshot and **Run again** opens an editable
composer with its original photo and settings. Blank submitted seeds remain
blank (random); a provider-resolved seed is shown separately.

Migration 008 adds `makelora_generation_recipes`. Every new submission saves
its validated original under `private_session_directory/generation-inputs`
(directory 0700, JPG files 0600), independently from temporary retry payloads.
Settings preserve catalog SHA, display name/base, prompt, aspect ratio, scale,
submitted seed, output format, safety and retry settings. No tokens or signed
URLs are stored in recipes or returned in details.

All approved devices share these originals under the same pairing authentication
and no-store policy as outputs. The app retains preview bytes in memory only;
replay sends a source reference unless the user chooses a replacement image.
Deleting the last output removes the original after active work has finished.
Failed requests without outputs and crash leftovers are cleaned after 12 hours
by the existing retry worker. Include originals and recipes in the existing
private-data/SQL backup inventory; historical backups follow normal retention.
Older outputs cannot recover unsaved photos/settings: the composer restores the
known prompt, matches a model only by unique saved name, and explicitly requires
a photo with defaults for unavailable fields. New recipes always use exact SHA.
Missing/unsupported models require choosing an available supported weight.

Deploy migration 008 and server code before releasing the new app. Existing
clients remain compatible. The worker `--check` verifies the new table/storage;
no worker schedule change is necessary.

### Server archival

Generated originals are stored under `private_session_directory/outputs`,
outside the public document root (directory mode 0700, file mode 0600).
The PHP user needs write access and sufficient storage. Include this directory
and the database in the existing server backup process; no new backup jobs are
installed by this change.

Each new prediction registers an HTTPS completion callback at
`api.php?action=generation_webhook&id=...&secret=...`. The callback's random
secret is scoped to that job and stored only as a hash; it grants no gallery,
weight catalog or device access. Keep callback query strings out of access logs.
The server re-fetches the provider prediction before trusting its result.
Downloads accept only HTTPS Replicate delivery hosts, reject redirects, cap
each original at 50 MB and validate JPG content. Originals are committed with
gallery metadata before success is reported. Duplicate callbacks and concurrent
polling serialize on the job row; deletion tombstones prevent image resurrection.

Completion callbacks archive outputs while the app is closed; polling also
retries archival if a callback fails. A callback can recover a provider ID when
the create response was lost or has not yet been recorded, after verifying that
the provider prediction contains the matching callback. Background submission retries require the separately installed timer above. Keep `base_url` publicly reachable over HTTPS without redirects,
allow the callback through the frontend, and permit image submissions up to
16 MB. Provider output retention and callback retry windows still limit recovery
during an extended server outage. If submission loses its response before a job
ID reaches the device, inspect the shared gallery and Replicate before retrying
to avoid a duplicate paid prediction.

### Tests

Inside development, run:

```sh
php -n server/tests/generation.php
php -n server/tests/weight_download.php
php -n server/tests/retry_queue.php
php server/tests/gallery_schema.php
php server/tests/retry_schema.php
php server/tests/recipes_schema.php
```

The fake-provider suites use no network or paid requests and cover retry timing,
expiry, cancellation, response loss, duplicate prevention and archival recovery.
The first uses a fake provider/database to test pairing-token rejection, shared
access from two devices, callback archival without a client, invalid output
rollback, missing-create-response recovery, pagination, deletion and retry
idempotency. It starts no paid jobs. The SQL check requires the VM's existing
`/home/dev/projects/.test-config/makelora.php` credentials and uses temporary
tables only; it never applies production migrations. Set `MAKELORA_TEST_CONFIG`
to another existing VM `.test-config` PHP file when needed (for example the
shared `lensswap.php` test configuration); the schema checks reject database
names that do not contain `test`.


## Wan 2.1 image-to-video

Deploy migration **009_video_generation.sql** before this server version, and
release the app only after the server is updated. New installations use
`schema.sql`. Migration 009 is idempotent and defaults old jobs/outputs to
Qwen/JPEG. No production deployment is performed by development or tests.

The adapter uses the documented official-model endpoint
`models/wavespeedai/wan-2.1-i2v-480p/predictions`. Replicate hides/aliases the
execution version for this official model, so inference cannot be pinned using
historical community-version URLs. `src/contracts/wan-2.1-i2v-480p.json` records
verified input constraints, URI output shape and observed public schema ID
`e2870aa4965fd9ddfd87c16a3c8ab952c18e745e63f3f3b123c2dc8b538ad2b5`.
Recipes and jobs retain that schema ID as provenance, rather than claiming an
immutable execution build. Retry reconciliation verifies the attempt-scoped
callback secret, including predictions with internal model aliases or hidden
versions; ambiguous history pauses resubmission. This version has
no frame-count, FPS or duration inputs. Its ratios are `16:9`/`9:16` and its
acceleration modes are `Off`/`Balanced`/`Fast`.

The model catalog includes a base Wan entry without uploaded weights. Custom
Wan LoRAs must declare target model `Wan-AI/Wan2.1-I2V-14B-480P` when imported
with the existing importer. 720p, T2V and Wan 2.2 weights are not accepted for
this endpoint. Signed weight delivery and device access requirements are
unchanged. Base generation omits LoRA weights/strength entirely.

**Runtime prerequisite:** install FFmpeg's `ffprobe` executable on the PHP server
(default `/usr/bin/ffprobe`) and permit PHP `proc_open`. A nonstandard executable
can be configured with `ffprobe_binary` in private settings. This is checked
before accepting a paid Wan submission. The request archives at most 250 MB per
video, validates the MP4 container/video stream using a bounded local ffprobe
process, and streams authenticated downloads with single-byte-range and HEAD
support. Qwen retains its 50 MB JPEG limit. Review the HTTP/PHP request timeout
budget to permit video archival (the provider download timeout is 180 seconds).

Gallery responses add `mediaType` and `mimeType`. Catalog responses add `family`,
`mediaType` and `isBase`. These fields are additive; update clients alongside the
server because older galleries cannot display video. Video outputs remain
private in the existing output directory. Original images, saved Wan parameters,
provider identity/version, retry scheduling and callback deletion tombstones
use the same retention rules as Qwen. No training videos are uploaded from
local dataset projects by this feature.

Additional development checks (no paid requests):

```sh
php -n server/tests/wan_generation.php
php -n server/tests/wan_retries.php
python3 -m unittest discover -s server/tests -p 'test_*.py'
```

Set `MAKELORA_TEST_FFPROBE` to a development-only ffprobe path if it is not
installed at `/usr/bin/ffprobe`. `tests/fixtures/wan-output.mp4` is a synthetic
32 × 32 blue clip created solely for archival validation. Existing schema tests
cover the migration and Wan replay using connection-local temporary tables and
VM `.test-config` credentials only. Swift core tests cover old project loading,
video references/trims and flat filenames; iOS tests cover conversion, source
orientation, variable timestamps, cancellation and generation requests. Run iOS
tests on macOS with the existing validation workflow; Linux has no Apple SDK.

## FileBeans dataset storage

The feature trial uses FileBeans filesystem sources for all dataset media. The
MakeLORA server stores only project JSON, source revisions, edit instructions,
captions, signing material, and job/output references under its existing private
directory. FileBeans stores originals and completed training outputs. Temporary
render scratch exists only during explicit export. Source registration and editing
create no media derivatives. AI generation storage is unchanged.

Deploy the matching FileBeans feature first. Its capabilities must include
`datasetOriginalsV1`; its API service runs an export-only durable dataset worker.
The existing operation table and protected-record encryption are reused; no SQL
migration is needed. Deploy the matching broker for authenticated activity updates.
The matching normalizer excludes completed `MakeLORA-<32 hex ID>` dataset folders.

Open the authenticated **FileBeans connection** management page. Enter the HTTPS
API base URL (including `/companion` where applicable), its private token, and
comma-separated allowed filesystem source names. Credentials are stored in
mode-0600 `filebeans.json` and never sent to devices. Existing private configuration
may instead provide `filebeans_url`, `filebeans_token`, and `filebeans_sources`.
Preserve this file under the installation's existing private-data backup policy.

The device API authenticates approved paired devices and proxies FileBeans requests.
Media URLs remain short-lived signed URLs checked against current device access.
All media responses are private/no-store; sources and protection state are checked
on each request for original bytes. API tokens are never placed in URLs.
FileBeans uploads include a SHA-256 checksum and idempotency key; interrupted
uploads are unpublished, and a lost successful response can be retried safely.
The upload limit remains 2 GiB per source. Reverse proxies must allow that body
size and long-running streaming requests without spooling onto MakeLORA storage.

Imports from Photos, Files, and camera choose a destination folder first. Matching
UTF-8 TXT captions upload before media preparation. Browsed sources retain their
path and revision; external changes require explicit relinking. Relinked source
edits must be reviewed and saved before rendering. Saves use project revisions to
prevent overwriting edits from another device.

Protected content returns a distinct locked status and directs the user to unlock
in a FileBeans mobile app. MakeLORA cannot unlock or retain protection keys. Active
dataset gestures/playback send activity at most once per 30 seconds. FileBeans
processing uses broker leases and refreshes activity while working. Polling,
queued work, and idle editors do not refresh the one-hour global idle timer.

Outputs preserve the Qwen control/target JPEG/TXT and Wan numbered 480p MP4/TXT
layouts. Publication is staged and no-overwrite. Each job captures fixed edits;
results from older project revisions are identified as stale. Cancellation and
restart recovery use the operation journal. Deleting MakeLORA metadata never
removes FileBeans originals or published outputs.

The former Google OAuth routes, local dataset worker and mounted FileBrowser
publication are retired. `process-datasets.php` remains a no-op for old timers;
disable the old `makelora-datasets.timer` during deployment. Existing private
Google tokens or retained media are not deleted by deployment. This trial assumes
the user removed existing projects and does not migrate legacy projects.

Validate in the development container with PHP lint and
`python3 -m unittest discover -s server/tests -p 'test_*.py'`. The dataset suite
uses a synthetic HTTPS FileBeans server, authenticated requests, uploads, source
revision conflicts, and lock/unlock failures; no production media is used.

### Large-video editing

Remote clip timelines show time markers, or supplied thumbnail images, without
starting frame extractors across the original video. Local files retain timeline
frame extraction. Editor seeks start immediately and run one at a time, keeping only the latest
waiting position while dragging and requesting an exact frame on release. Preview
players prefer a one-second forward buffer, and closing a source viewer/editor
releases its player item and cancels asset loading. Crop preview seeks retain the
trim endpoint. These buffering preferences reduce read-ahead; AVFoundation still
needs container metadata and the keyframes needed to decode the selected frames.

The authenticated media proxy forwards byte ranges and flushes each received
chunk instead of accumulating PHP output, disables proxy buffering where
supported, and stops its upstream transfer when it detects a disconnected player.
The dataset API suite verifies an initial partial-range chunk is delivered while
the upstream response is still waiting, even with PHP output buffering enabled.

### Animate Replace video editing

The iOS generation composer reuses the FileBeans browser and shared video editor
in a single-clip Trim/Crop mode. `generation_video_source` reads metadata and
returns a device-bound, signed, expiring preview link to the revision-pinned
FileBeans original. Selecting/editing creates no media or FileBeans render job.
`video_edit` carries `source`, `path`, `revision`, optional `vault`, `start`, `end`
and normalized `crop`; recipes/retry payloads save that command, never source
video bytes or expiring preview/provider URLs. Legacy encoded video requests
remain supported for old clients.

Generation validates the source revision and duration, then uses FFmpeg to create
a complete MP4 in `<private_session_directory>/generation-video-scratch/.clip-*`.
One preparation/upload runs at a time under a lock. Clips are 0.1–60 seconds;
FFmpeg is capped at two threads, 2 GiB address space, 300 CPU/wall seconds and
100 MB file size, with an earlier encoding size cutoff. The completed MP4 is
validated and uploaded as multipart `content` to Replicate `POST /v1/files`; its
returned `urls.get` is the prediction `video` input. The temporary clip is removed
in `finally` and on PHP shutdown, including upload/render failures. An interrupted
worker’s orphan is removed under the exclusive lock before the next preparation.
[Replicate Files uploads expire after 24 hours](https://github.com/replicate/replicate-javascript#files).

Deployment requires `ffmpeg` (optional private setting `ffmpeg_binary`), `ffprobe`,
`/usr/bin/timeout`, `/usr/bin/prlimit`, PHP `proc_open`, and a disk-backed private
session volume with at least 250 MB free for bounded scratch/MP4 finalization.
The HTTP/PHP worker pool must allow concurrent requests: FFmpeg reads a signed
original-media URL served by another worker. The API request can take up to
600 seconds while preparing/uploading; configure proxy/PHP request limits
accordingly. FileBeans receives no rendered copy and its source remains unchanged.
Source changes fail the job for review; locked/unavailable sources and transient
upload/preparation failures can follow the existing retry schedule. No paid
prediction is issued until preparation and upload succeed.

Validation without provider traffic:

```sh
php -n server/tests/generation_video.php
python3 -B -m unittest discover -s server/tests -p test_datasets.py
```

### Database connection containment (November 26, 2026)

Web requests, the retry worker and the CLI importer now share eight filesystem
connection permits in `private_session_directory/database-connections`. All
processes using this account must share that directory on the same host/filesystem.
The gate opens PDO only after acquiring a permit, waits at most three seconds
when busy, and returns the existing safe 503 rather than exceeding the account
cap. Permits follow the actual PDO lifetime, including retained statements, and
are released automatically when a process exits. Keep the small lock files in
place: unlinking live lock files would break coordination. Invalid authentication
and released media transfers still use no slot. No database migration is needed.
`database_connection_limit` may be set to an integer from 1 to 8; the default
remains 8 because a smaller limit has not been shown to preserve peak throughput.
The MariaDB account cap remains the final backstop for external clients or hosts.

Deployed `5f93847` on November 26, 2026: both runtime hashes matched; live
PDO acquisition/SQL/release, API 401, signed-media 403, compatibility API 401,
management sign-in redirect and active retry timer were verified. Capacity,
lifecycle, media, dataset and fake-provider/retry checks passed. No staging,
image, database migration or app build was needed.

Verify with `php server/tests/database_connection.php` and
`python3 -B -m unittest discover -s server/tests -p 'test_database_*.py'`.
The capacity regression uses eight separate SQLite processes and checks overload
and recovery after a worker is killed, without production SQL or provider traffic.

The shared MariaDB server has `max_connections=25`; its maximum-connection
rejection counter was 61 during investigation. MakeLORA media requests previously
kept the bootstrap PDO connection open while transferring output videos/images,
LoRA weights and FileBeans originals/uploads. Source fix `76bac71` releases the
connection after authentication/metadata lookup and before transfer or FileBeans
operations; active SQL transactions cannot be released. No app build is needed.

The production `makelora`@`%` account is now capped at **8** connections via
`ALTER USER ... WITH MAX_USER_CONNECTIONS 8`, limiting its share of the shared
connection pool without raising global limits or terminating other applications.
The tested fixes `76bac71` and `a8d2b9f` were deployed on November 26 after
explicit incident-rollout approval. All nine deployed PHP file hashes match
`a8d2b9f`. Live checks confirmed that bootstrap opens no connection and a real
SQL connection opens on demand and is destroyed on release. The post-deployment
sample showed 10 total connections, no lingering MakeLORA sessions and no
increase in the maximum-connection rejection counter (61).

Focused checks passed: actual in-memory SQLite PDO destruction/idempotence and
transaction preservation (`php server/tests/database_connection.php`), three
media HTTP tests (connection absent before response bytes), 16 FileBeans dataset
tests, and headless generation retry regressions. The lifecycle test requires
PDO SQLite and never uses production database credentials. No deployment bundle
or media artifacts were created.

The follow-up optimization makes PDO creation lazy: bootstrap opens no SQL
connection, `query()` creates/reuses a nonpersistent connection on first use, and
transaction entry points explicitly obtain one when needed. Invalid credentials
and invalid signed media links therefore consume no SQL slot. Connection attempts
are bounded by a three-second connect timeout; database errors return a safe 503.
After a media/dataset handler releases its connection, a later SQL operation can
reconnect without retaining an idle session. The active-transaction guard remains.

Regression checks also exercise the actual API/bootstrap against an intentionally
unavailable local database: invalid authentication returns 401, invalid signed
media returns 403, and only requests that need SQL return 503. Run
`python3 -B -m unittest discover -s server/tests -p test_database_lifecycle.py` and
`php server/tests/database_connection.php`. Media, dataset and generation/retry
regressions pass. Live HTTPS authentication/media guards returned the expected
401/403 responses, and the generation retry timer remained active. The production
account cap remains 8. No database restart, schema migration, global limit change
or app build was needed. No deployment bundle, staging copy, media artifact or
container image was created or retained. The separate dialog investigation was
explicitly dropped by the owner.
