# MakeLORA

An iPhone and iPad app for preparing image and video training datasets offline, with optional server-backed video datasets and generation. Requires iOS or iPadOS 17 or later. iPhones use portrait orientation; iPads support portrait and landscape. Portrait uses a full-width library and a separate pair editor, with stacked image cards on narrow displays. Landscape iPads use a two-pane workspace with side-by-side image comparisons.

Create a project and import photos from Photos or Files, including HEIC, JPEG and PNG. Choose a control (starting image) and a target (desired result), then describe the transformation. Photos can be reused in any number of pairs.

Crop each side independently or apply the same relative crop to both. Drag a crop rectangle or use percentage sliders; reset restores the full image. Crop settings belong to each pair and never modify the originals. Replace either photo, swap the two sides with their crops, or delete a pair without deleting library images. Swapping keeps the caption so you can rewrite it for the reversed transformation.

Changes save automatically on the device. Generated files update after editing pauses. Export waits for generation to finish and opens the system share sheet: choose **Save to Files**, AirDrop, or another sharing destination.

Every dataset ZIP contains only:

```
control/1.jpg
target/1.jpg
target/1.txt
control/2.jpg
target/2.jpg
target/2.txt
```

All generated images are JPG, regardless of input format. Captions are UTF-8. Pair numbers remain stable; deleted numbers are not reused. Output retains the cropped pixel resolution, applies source orientation, flattens transparency onto white, and omits source EXIF/GPS metadata. JPEG quality is 95%. Linked crops use the same percentages, so differently shaped originals may produce differently sized outputs.

Projects and originals are stored in the app's Application Support directory and are eligible for normal device backup. Deleting the app or a project removes its local files. Dataset ZIPs are training exports, not editable project backups. Exported datasets contain the image content and captions you selected; review those before sharing.

Imports are processed one at a time. Images above 100 megapixels or 30,000 pixels on either side are rejected to bound memory usage. ZIP exports are limited to less than 4 GB and 65,535 files; split larger datasets into projects.

## Model-specific datasets

New projects choose **Qwen Image Edit 2509** or **Wan 2.1 Image-to-Video 14B**.
Existing projects remain Qwen projects with the paired-image layout described above.
Project model types are fixed at creation.

Wan projects import videos from Photos or Files. The video Files picker opens
references in place and dismisses before MakeLORA copies them. Provider downloads
and coordinated copies run off the UI thread with visible progress and Cancel;
a provider that does not supply the file within two minutes reports an error.
Video details are read from the local copy, with a separate 30-second limit.
If a provider stalls, download the video to On My iPhone/iPad in Files and retry.
Select matching UTF-8 `.txt`
files alongside videos in Files to import captions by filename stem. Edit captions
in the clip editor. Multiple clips can reuse one original video. Use playback,
timeline trim handles or precise start/end times to trim; **Crop** adjusts the
same relative rectangle across every frame. Originals are preserved.

AVFoundation converts clips on the device to H.264 MP4, with orientation applied,
SDR color, no audio, and source frame timing retained. After cropping, the shorter
side becomes 480 pixels; the other dimension rounds to an even pixel count
(for example, 1920 × 1080 becomes 854 × 480). Very narrow crops that would exceed
8192 pixels on the longer side cannot be encoded; choose a wider crop. There is
no automatic duration limit. Conversion updates after editing pauses; export waits
for current files. Cancel stops conversion or import, preserving saved edits.

Wan ZIPs contain only `1.mp4`, `1.txt`, `2.mp4`, `2.txt`, etc., all at the ZIP root.
IDs remain stable after deletion. No control images are exported. The existing
4 GB ZIP limit applies to video projects too. Video projects use format version 2,
which older app versions refuse to open; Qwen projects retain format version 1.

Generation also offers base **Wan 2.1 Image-to-Video 14B** and compatible server
LoRAs through Replicate's `wavespeedai/wan-2.1-i2v-480p`. Choose an input image,
motion prompt and landscape/portrait ratio. Advanced controls include negative
prompt, acceleration, guidance, inference steps, flow shift and safety checking;
LoRA strength appears for custom weights. Seed and temporary-failure retry
controls work as before. MP4 outputs appear in the shared server gallery with
playback, sharing, removal, saved settings and **Run again**. Playback and sharing
use protected temporary files that are removed afterward; gallery images remain
in memory. See the server README for the required migration and `ffprobe` setup.

Generation also offers **Wan 2.2 Animate Replace** (`wan-video/wan-2.2-animate-replace`).
Choose a video already on FileBeans and use the shared **Trim / Crop** editor to
select one clip between 0.1 and 60 seconds. Choose the character image from Photos
or Files, 480p/720p output, audio retention and faster generation. No prompt or
custom LoRA is required. MakeLORA saves the source path/revision and edit command;
it does not retain a source video or edited-video copy. At generation time it
prepares a bounded temporary MP4, uploads the completed file to Replicate Files,
then deletes the temporary MP4. Replicate receives its own hosted file URL.
Automatic retries regenerate that clip from the same source revision; changed,
missing or locked originals are reported. **Run again** restores the character
image, source reference, trim, crop and settings. Older results without a saved
video reference require selecting a FileBeans video. The updated server and iOS
app are required.

## FileBeans datasets

Existing FileBeans sources are registered by their original path and revision.
Registration creates no media copies, preparation jobs, or automatic clips.
Files, Photos, and camera imports first ask for a FileBeans storage folder, then
upload the original there. MakeLORA retains source references and edit commands.

The dataset screen has separate Sources, Clips/Pairs, and Export areas. Sources
adds, views, relinks, and removes original references. Clips/Pairs contains trims,
crops, pairing, captions, and ordering. Viewing and editing stream original bytes
from FileBeans; metadata inspection is read-only and timeline frames are decoded
in device memory. Original formats must be supported by the device.

Only Export dataset encodes, trims, or crops media. Outputs are published in a
new folder in the selected FileBeans destination; originals stay unchanged.
Unlock protected content through a FileBeans mobile app, then retry in MakeLORA.
Dataset operations and active playback/rendering reset the one-hour inactivity
timer. Passive change notifications do not keep protected content unlocked.

The shared FileBeans connection is configured through the protected server
management page. See [server setup](server/README.md#filebeans-dataset-storage).

MakeLORA uses the existing shared PHP frontend. Live updates are ordinary open
HTTP requests only while a foreground screen displays pending work. A pending
export opens a FileBeans WebSocket within that request; it closes when watching
ends. Dataset updates wait until local editing or uploads finish.

Generation callbacks save completion even while the app is closed. One-time
scheduled PHP tasks handle actual retry/recovery deadlines, with no resident
MakeLORA service or empty-queue polling. Automatic recovery ends twelve hours
after the original submission; manual checks and later callbacks remain valid.
Dismissed history and completed jobs do not keep connections or tasks alive.

## Video clip editor

Local and server video editors open full-screen. In landscape on an iPad, the
preview/timeline and editing controls sit side by side. In portrait, the preview
and timeline stay above a separate scrolling control panel, including while the
caption keyboard is open. Playback, the playhead and both trim handles remain
visible. **Trim**, **Crop**, **Caption** and **Clips** switch the control panel.

The yellow Start and orange End handles share a fixed full-source timeline.
Moving one never changes the other endpoint. Tap/drag the pictures or use the
source scrubber to move the white playhead without changing the trim. Exact time
fields, ±0.1-second adjustments, and **Set start here / Set end here** provide fine
control. Playback stops at the selected clip's end; seeking can inspect the entire
source. Very short selections use vertically separated Start/End hit targets.

In **Crop**, drag a yellow corner to resize the rectangle, then drag inside to
move it. The shaded area is excluded. Free, Original, Square, 16:9 and 9:16 shapes
use source-image coordinates rather than letterboxed player bounds. **Preview
crop** shows the retained area at the proper aspect ratio; **Reset crop** restores
the full frame. The output size is shown at 480p. Each clip's crop applies to all
of its frames independently from other clips.

**Add clip** makes a short selection at the playhead. **Save and add another clip**
saves all current drafts, then starts the next selection at the selected clip's
end (up to five seconds initially). At the source end, move the playhead back to
add an overlapping clip. The **Clips** tab lists all clips for that source, lets
you switch without losing drafts, duplicate settings/captions, or remove a clip.
A source remains available even after its last clip is removed. Local datasets
now also list source videos as direct editor entry points.

Edits are drafts until **Save all** or **Save and add another clip**. **Done** offers
to save or discard unsaved changes. Saved clips retain separate trim/crop/caption
settings. Save preserves unrelated concurrent server changes and rejects a
conflicting edit or deletion instead of overwriting it. Temporary local clip IDs
map to stable numbered export IDs only when saved; source ordering and existing
export numbers are preserved. Export includes every saved clip as matching
MP4/TXT files. This editor update uses the existing server API; a new app release
is required, with no server deployment or schema migration for the redesign.

## Development

On a Mac with Xcode and XcodeGen:

```sh
swift test
xcodegen generate
open MakeLORA.xcodeproj
```

The Xcode project is generated from `project.yml`. The app has no third-party runtime dependencies. The Swift package contains project models, validation and streaming ZIP creation. UIKit/ImageIO handle HEIC decoding, orientation, previews and JPG generation.

GitHub Actions validates the Swift package and runs application tests on an iPad simulator. Before release, check an iPhone in portrait and an iPad in portrait and landscape: import photos, create/select a pair, replace and crop each image, edit a caption with the keyboard open, and export. Rotate the iPad while editing and verify the selected pair and edits survive. Check the smallest supported screen and larger accessibility text sizes.

Signing and TestFlight use a separate manual workflow. See [release setup](RELEASE.md).

Licensed under the repository's GPL license. Release scripts and workflow structure are adapted from the same owner's GPL-licensed FanControlWatch project.

## Optional server pairing

Projects → **Server** can scan or paste a pairing invitation from a configured
HTTPS pairing service. Confirm the matching code on its management page, then
check status in the app. Connections are saved in device-only Keychain storage.
The management website at https://joe.coffeybean.com/MakeLORA/ uses the existing
VPS sign-in. It lists privately stored model files and inspection metadata and
stores a persistent Replicate token for server-side paired-device operations.
The **Datasets** and **Generation** tabs switch between dataset preparation and
image generation. Generation lists server weights by display name and base model.
Tap a weight for metadata, then **Use model to generate**. Qwen Image Edit 2509
weights are supported through Replicate’s `qwen/qwen-image-edit-plus-lora` endpoint.
Choose a photo or file and enter an editing prompt. Inputs are oriented, flattened
to JPG and resized to at most 2048 pixels on the longest side before upload.
Aspect ratio defaults to `match_input_image`, LoRA scale to 1, seed to random
(blank), output to JPG, and `disable_safety_checker` to true. The server uses its
saved Replicate token; the app never receives that token.

Each submission immediately adds an upcoming-image tile to the gallery. Its
spinner animates while processing, and a single status line updates to the latest
provider message. All paired devices see pending server jobs; completed images
replace their pending tiles. Failed or canceled tiles stop animating and have a
**Remove tile** action. A stalled status check appears on its tile instead of
repeated alerts; **Check status** retries it. Failed, unconfirmed and active jobs
never block another submission. Removing a tile hides it for all paired devices
without canceling a submitted request; completed images still appear.
**Retry temporary failures** keeps a submission queued on the server every
30 minutes for up to 12 hours, even with the app closed. **Stop retries** ends
future attempts. Accepted runs are monitored without resubmitting them. This
requires the server retry worker; inputs are retained privately until acceptance,
cancellation or expiry.
Completed images are
archived privately on the server through a completion callback, even if the app
is closed. All approved paired devices view the same server-wide output gallery.
A valid active device credential is required to list weights, generate, view
images, or remove them. Provider output URLs are never handed to the app.

Gallery photos fill the available iPhone or iPad window, including iPad Split View. Pinch to zoom and pan;
double-tap toggles 2×/fit. Swipe between photos when fitted. **View settings**
shows the submission settings; **Run again** opens an editable composer using
the server’s original photo and settings. Originals remain private on the server
while their generated outputs remain. Older outputs restore known information
and require selecting the original photo again.

The gallery displays images in memory without saving local image files or using
a disk URL cache. Tap an image for a larger view or to remove it from the server
gallery for all devices. **Share** fetches a temporary JPG for the iOS share sheet;
choose Save to Files, Save Image or another destination to keep your own copy.
The temporary share file is removed when sharing ends. Generation tracking is
restored from the server gallery after interruption; gallery images remain on
the server. Dataset preparation remains offline. Future server deployments target the VPS unless explicitly requested
otherwise. See [server operations](server/README.md).
