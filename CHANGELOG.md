# PrintPilot 0.12.81

- Enable editable PrintPilot metadata for existing and new LYL files.
- Show embedded Layerling project properties, saved mesh triangle counts and bounded geometry dimensions when available.
- Add LYL metadata regression coverage.

# PrintPilot 0.12.80

- Render solid model thumbnails with per-pixel depth testing, no facet outlines and a higher triangle budget.
- Add Settings thumbnail rebuild controls for all, missing and failed previews with resumable scanner progress.
- Version thumbnail URLs and correct standalone rename slug generation.

# PrintPilot 0.12.79

- Fix file renaming in standalone, root and nested model folders.
- Preserve indexed standalone identity and display rename errors inline.
- Add filesystem rename regression checks.

# PrintPilot 0.12.78

- Fix Models search so filenames such as resistor storage files are searchable.
- Include standalone indexed files in search results without cluttering the normal unfiltered Models view.
- Search model descriptions, creators, category paths, tags, filenames, file paths, and PrintPilot file metadata.
- Open standalone search results directly on the matching file properties page.
- Add regression coverage for Models search scope and standalone-file routing.

# PrintPilot 0.12.77

- Add GitHub update checks and verified installer downloads in Package Manager.
- Encrypt private-repository tokens, restrict download destinations, and verify checksums before validation.
- Keep existing installation backup, health checks, and rollback workflow.
- Add tagged GitHub release publishing and clean cumulative package builds.

# PrintPilot 0.12.76

- Fix New Folder requests being sent to a hidden form field instead of the page URL.
- Return JSON errors for expired forms and signed-out sessions.
- Preserve entered names and show clear recovery instructions for unexpected HTML responses.
- Refresh folder navigation links after renaming a folder or model folder.
- Add create/rename dialog regression tests.

# PrintPilot 0.12.75

- Color-coded system storage breakdown: individual libraries, PrintPilot data, backups, other system/unmeasured usage, and free space.
- Measure allocated disk space with overlapping-path and hard-link deduplication; bounded scans disclose partial results.
- Segment totals reconcile to drive capacity.

# PrintPilot 0.12.74

- Library root Used now shows the recursive library file size, not usage by the entire drive.
- Compare library size with available drive space in the chart; retain drive capacity and clarify the chart scope.
- Preserve whole-system drive and memory readings in Settings.

# PrintPilot 0.12.73

- Folder properties charts compare files directly in the selected folder with all nested files, with recursive counts and sizes.
- Show drive capacity, used and free space only at the library root.
- Preserve system monitoring drive charts and earlier File Manager fixes.

# PrintPilot 0.12.72

- Right-click the column header to show or hide columns using the same saved preferences as View → Columns.
- Move column controls out of the hidden recovery banner and into View → Columns.
- Position all File Manager menus beneath their buttons and keep them within the viewport.
- Initialize menu behavior separately, retain checkbox interaction, close on outside clicks/Escape, and keep one menu open at a time.
- Preserve all prior settings, system overview and File Manager fixes.

# PrintPilot 0.12.71

- Expand Settings → Monitoring & Health into a refreshable system overview.
- Show grouped storage capacity/used/free charts, memory usage, uptime, host/OS/CPU information, load averages, database version/size/response, library counts and timer states.
- Use adaptive capacity units and distinguish unavailable readings from zero usage.
- Keep detailed system information behind Settings permissions and avoid duplicate filesystem totals on Linux.
- Retain all previous fixes.

# PrintPilot 0.12.70

- Redesign Folder Properties with folder-size cards, file/subfolder counts, and a drive-usage donut and bar.
- Automatically format storage in B, KB, MB, GB, TB or PB using decimal units; retain exact bytes in hover details.
- Clearly separate folder totals from whole-drive capacity, used space and free space.
- Keep partial/unavailable results explicit and provide a responsive layout for smaller screens.
- Preserve all previous fixes and column preferences.

# PrintPilot 0.12.69

- Add View → Columns checkboxes for Type, Size, Filament, Owner, Mode, and Modified; keep Name and selection visible.
- Remember column choices in this browser per user across folders and reloads.
- Add Reset columns and use configured Owner/Mode defaults until overridden.
- Keep headers and rows aligned when columns are hidden; retain existing column resizing and all prior fixes.

# PrintPilot 0.12.68

- Add a Filament column beside Size in File Manager details view, with source/assumption tooltips and primary-file values for model folders.
- Fall back to an approximate geometry-based weight at 15% infill, assumed PLA density 1.24 g/cm³, and an approximate 0.8 mm shell. Excludes supports, brim and purge waste.
- Preserve manual and slicer estimates as higher-priority values. Mark generated weights with ≈.
- Cache fallback estimates and load visible rows with bounded concurrency.
- Decline incomplete, open, inconsistently wound or oversized meshes instead of calculating from sampled geometry. Quick-estimate limits: 50,000 triangles and 32 MB.
- Retain all previous fixes and authentication behavior.

# PrintPilot 0.12.67

- Show estimated filament usage in File Manager's inspector and each file's Properties page.
- Read supported G-code usage comments and sliced Bambu/Orca-compatible 3MF slice metadata, including all plates and filament entries.
- Add optional manual grams for every file; clearing the override restores automatic detection. Keep manual estimates when copying individual files or model folders.
- Label manual versus slicer estimates and show unavailable values explicitly; do not guess filament usage for unsliced models or binary G-code.
- Preserve all previous authentication and File Manager fixes.

# PrintPilot 0.12.66

- Fix authentication settings silently ignoring submitted changes because PHP normalizes dotted field names to underscores.
- Save the login requirement, anonymous role, MFA policy, and other allowlisted settings using the correct submitted names.
- When authentication is disabled, grant full administrator access to everyone who can reach PrintPilot, including Settings, user management, and Package Manager.
- Attribute open-access actions to a dedicated non-login administrator record; re-enabling authentication restores normal account and MFA requirements without leaving an administrator login session.
- Retain all cumulative File Manager and cross-library copy fixes.

# PrintPilot 0.12.65

- Fix the recursive copy helper deleting source files; Copy now preserves originals, while explicit Move/Trash still remove the source.
- Add folder-tree New Folder, Cut, Copy, Paste, Delete to Trash, and Properties; Library Root is protected from Cut/Delete/Copy.
- Support copying files, model folders and category folders into another writable library.
- Show recursive file/folder counts, logical size, allocated size where supported, modified time and whole-drive capacity/used/free space. Mark incomplete scans and exclude symbolic links.
- Show ongoing Paste feedback and explicit server-response errors. Preserve all previous viewport and folder-name fixes.

# PrintPilot 0.12.64

- Add Paste here to file/folder and background right-click menus, including inside model folders.
- Confirm Copy and Cut visibly and close the action menu after use.
- Preserve multi-item selections when right-clicking a selected item.
- Fall back to session storage when local storage is unavailable; report storage failures clearly.
- Paste through the existing authenticated bulk endpoint with visible server errors; retain failed Cut items for retry and remove only successfully moved items.
- Preserve viewport sizing, folder-name validation, and navigation scroll restoration.

# PrintPilot 0.12.63

- Fit File Manager to the available viewport width and height, including when navigation is collapsed.
- Scroll long file lists inside the file pane while keeping the toolbars and bottom status/actions visible.
- Keep folder-tree and preview-pane scrolling independent, and retain navigation scroll restoration.
- Preserve the folder-name validation and exclamation-mark fixes from 0.12.62.

# PrintPilot 0.12.62

- Preserve valid folder names, including `!`, instead of silently replacing characters.
- Show clear errors for blank names, invalid characters, trailing periods/spaces, reserved Windows names, and duplicate names (including case-only duplicates).
- Keep the New Folder dialog and entered name available on errors, with the message beneath the name field.
- Preserve File Manager navigation and scroll-position behavior, including after folder creation.
- Retain all cumulative fixes from 0.12.61.

# PrintPilot 0.12.61

- Fixed Layerling `.lyl` previews for grouped projects such as `P5 SMD2121.lyl`.
- Added support for valid `LYLMSH1` assets that store vertex positions without a normals array; PrintPilot now calculates face normals for interactive rendering.
- The Layerling scene reader now excludes child construction nodes that are already represented by a parent group mesh, preventing duplicate geometry and false triangle-limit failures.
- Standalone Layerling hole/cutter nodes are excluded from the solid 3D preview so subtractive construction geometry is not displayed as physical material.
- Added grouped-scene regression coverage to keep top-level group rendering separate from nested construction nodes.
- Bumped the Layerling geometry cache revision so affected previews are regenerated.

# PrintPilot 0.12.60

- Fixed streamed 3MF triangle parsing when a triangle references vertex index `0`. PHP previously treated the string `"0"` as false, skipped those triangles, and still counted them in the PPG2 header.
- Instanced geometry headers now count only triangles actually emitted into the binary geometry buffer, preventing byte-count mismatches.
- Keeps the PPG2 cache integrity checks and forces a new geometry pipeline cache so previously incomplete caches are regenerated.

# PrintPilot 0.12.59

- Fixed incomplete PPG2 instanced geometry caches that could produce “The instanced geometry response was truncated.” in the browser.
- Geometry cache writes now use checked chunked writes instead of assuming a single `fwrite()` persists the entire multi-megabyte mesh buffer.
- Validates the exact PPG1/PPG2 cache byte size before publishing a newly generated cache.
- Automatically rejects and rebuilds stale or incomplete geometry cache files instead of serving them to the viewer.
- Bumped the geometry pipeline cache version so previously generated incomplete caches are not reused.

# PrintPilot 0.12.58

- Fixed upgrades preserving the legacy `VIEWER_MAX_TRIANGLES=120000` value, which caused newer 3MF viewer code to continue rejecting detailed models at the old limit.
- Automatically migrates the legacy 120,000-triangle setting to the current 500,000-triangle interactive viewer limit.
- Added `VIEWER_MAX_INSTANCED_TRIANGLES=2000000` to installer-managed settings for repeated 3MF plate instances.
- Added a runtime compatibility guard so an unchanged legacy 120,000 setting is treated as 500,000 even before the environment file is migrated.

# PrintPilot 0.12.57

- Fixed 3D viewers getting stuck forever on “Loading 3D model...” when a geometry request fails. Async viewer errors now appear directly in the preview panel.
- Added a streaming 3MF instancing detector for Bambu/Prusa-style plates that does not require loading the root model into a DOM tree.
- The streaming detector recognizes repeated wrapper objects that all reference the same external mesh, including the uploaded AIDEX six-copy build plate.
- Keeps one base mesh plus build transforms, avoiding the memory-heavy expanded PHP representation for repeated 3MF instances.
- Falls back to the existing 3MF parser for packages that do not match the safe instancing pattern.

# PrintPilot 0.12.56

- Added memory-efficient instanced 3MF viewer geometry for build plates that reuse the same mesh many times.
- Added PPG2 geometry responses that send one base mesh plus the build transforms instead of expanding every repeated object into PHP arrays.
- Large multi-copy Bambu/3MF plates now avoid the PHP memory spike that could leave File Manager stuck at “Loading 3D model…”.
- Added browser-side instanced drawing while preserving rotate, zoom, pan, fit, reset, two-sided, auto-rotate, and fullscreen controls.
- Keeps the normal 500,000-triangle single-mesh safety limit while allowing repeated instanced plates up to 2,000,000 expanded triangles by default.

# PrintPilot 0.12.55

- Raised the default interactive 3D viewer limit from 120,000 to 500,000 triangles so moderately detailed STL/OBJ/3MF/PLY files render with their complete surfaces.
- Added a strict interactive-viewer mesh path that refuses geometry above the configured cap instead of showing a damaged every-Nth-triangle surface.
- Bumped the geometry cache pipeline version so older hole-filled viewer caches are automatically discarded.
- Changed 3MF library thumbnails to prefer the model's embedded plate/thumbnail image when available, avoiding destructive low-triangle thumbnail sampling.
- Added regression coverage using the AIDEX X Cover 3MF characteristics that exposed the 120k triangle sampling issue.

# PrintPilot 0.12.54

- Fixed File Manager folder navigation jumping back to the top of the page.
- Carries the current window, file-pane, and folder-tree scroll positions across folder transitions.
- Keeps per-folder navigation state so Back/Forward can still restore the prior folder's exact position and selection.

# PrintPilot 0.12.53

- Added an interactive 3D Layerling viewer for `.lyl` files using the same rotate, zoom, pan, reset, and fullscreen controls as mesh previews.
- Added a dedicated Layerling geometry endpoint that reads modern `.lyl` container meshes and serves cached viewer geometry for the browser.
- Updated File Manager inspector previews so Layerling files now show the real preview/3D viewer instead of the generic file placeholder.
- Updated File Manager grid and details rows to show Layerling preview thumbnails instead of only the `LYL` file-type icon where space allows.
- Kept the generated/sidecar Layerling thumbnail as a switchable fallback beside the interactive viewer.

# PrintPilot 0.12.52

- Added real mesh rendering for Layerling `.lyl` ZIP containers. PrintPilot now reads `project.json`, resolves the active `sceneStateId`, and renders the referenced `LYLMSH1` triangle assets instead of falling back to a generic cube.
- Applies each Layerling object's saved position, size scaling, rotation, elevation, and color when building the preview.
- Added active-scene metadata extraction for Layerling project name, format version, Layerling version, object count, and calculated design dimensions.
- Keeps sidecar and embedded Layerling thumbnails as the preferred preview source when available.
- Retains the older JSON bounds renderer only as a final fallback for legacy/non-container `.lyl` variants.

# PrintPilot 0.12.51

- Added generated previews for standalone Layerling `.lyl` files when no Layerling sidecar or embedded thumbnail exists.
- Reads saved object positions, dimensions, radii, and explicit bounding boxes from Layerling project JSON and draws an isometric design preview.
- Highlights detected hole objects separately and shows approximate overall dimensions plus detected object count.
- Keeps real Layerling thumbnails as the preferred preview whenever one is available.

# PrintPilot 0.12.50

- Improved Layerling `.lyl` previews by discovering thumbnails in Layerling shared-store `.thumbnails` folders and documented `.codex/project-thumbnails` locations.
- Added tolerant thumbnail matching for spaces, punctuation, URL-encoded names, and preview files that retain the `.lyl` suffix.
- Searches nearby parent-mounted Layerling stores and supports an optional `PRINTPILOT_LAYERLING_THUMBNAILS_DIR` override.
- Keeps the existing embedded-preview path and safe fallback when no actual Layerling thumbnail exists.

# PrintPilot 0.12.49

- Package Manager now displays only the 10 most recent package-history entries.
- Installed release history is also limited to the 10 newest releases for a cleaner view.
- Added a Download package action for saved historical package archives.
- Package downloads require Package Manager permission and are restricted to archives stored inside PrintPilot package storage.

# PrintPilot 0.12.48

- Added native `.lyl` Layerling design recognition throughout uploads, scanning, indexing, and File Manager.
- Added a dedicated Layerling preview endpoint. It prefers Layerling `.thumbnails` sidecars, supports preview-like images embedded in ZIP/JSON LYL variants, and falls back to a safe branded preview card.
- Added Layerling-specific preview-pane UI while preserving the original design file for download/opening in Layerling.
- Added the `application/x-layerling-design` MIME mapping.

# PrintPilot 0.12.47

- Fixed cloned spools ignoring unsaved edits to the spool name, colour, and other details.
- Clone now validates and copies the current detail-form values while still issuing a fresh QR/NFC identity.
- Opening QR label options now saves any pending spool edits first, so the preview and printed label always use the latest database record.

# PrintPilot 0.12.46

- Added Convert to 3MF actions for STL, STEP, and STP model files.
- Preserved every valid source STL triangle instead of using the reduced browser-preview geometry.
- Added server-side STEP triangulation through Gmsh and its OpenCASCADE importer.
- Added Standard, Fine, and Extra fine STEP surface-detail choices, with Fine selected by default.
- Created standards-compliant OPC 3MF packages with millimetre units, model metadata, relationships, and indexed geometry.
- Kept source files unchanged and saved the generated 3MF beside the original.
- Added Keep both, Replace, and Cancel conflict handling with recovery of an existing 3MF if conversion or indexing fails.
- Automatically indexed generated files, recorded their source and conversion provenance, and exposed Open in Bambu Studio on the result.

# PrintPilot 0.12.45

- Added Open in Bambu Studio actions for 3MF files on model and file-detail pages.
- Added short-lived signed 3MF download links so Bambu Studio can retrieve a project without receiving the user's browser session.
- Preserved the `.3mf` filename in the external URL so Bambu Studio accepts the remote project before downloading it.
- Kept normal authenticated downloads available beside the direct desktop-app action.
- Renamed non-3MF downloads to Download to open and added clear system-application guidance for STL and STEP files.
- Restricted external launch links to active indexed 3MF files and validated their expiry and HMAC signature.

# PrintPilot 0.12.44

- Moved the active spool count from the center of the Filament header to the right.
- Positioned the spool count beside the Total remaining summary on desktop.
- Kept the spool count right-aligned beside the Filament heading on mobile.
- Preserved the full-width remaining summary row on narrow screens.

# PrintPilot 0.12.43

- Fixed label presets being submitted as an empty list because PHP normalizes periods in field names.
- Changed the preset transport field to a PHP-safe name.
- Made Default selection serialize and save the complete visible preset list immediately.
- Made Remove delete and save the preset immediately.
- Automatically assigned Default to the first remaining preset when the current default is removed.
- Kept users on the Label Printers tab if server validation reports an error.
- Synchronized the hidden server transport before any user action.

# PrintPilot 0.12.42

- Saved the selected M220 using Chrome's stable permitted Bluetooth device ID.
- Automatically restored saved printers even when their advertised name is missing or serial-style.
- Enabled Print label without requiring Connect M220 on every label page.
- Reconnected to the saved printer automatically when Print label is pressed.
- Opened the Bluetooth chooser only when no saved authorized printer can be found.
- Changed the connection control to Change printer after a device is saved.
- Added clear status messages when browser support or Bluetooth permission prevents automatic restoration.

# PrintPilot 0.12.41

- Added remaining-weight progress bars to every sub-spool in Grouped by type.
- Added a combined progress bar to each filament-type group summary.
- Added an overall inventory progress bar below Total remaining.
- Displayed the percentage and starting filament capacity under every bar.
- Kept the existing All spools progress bars and matched their appearance.
- Added accessible progress values and labels for assistive technology.

# PrintPilot 0.12.40

- Made expanded spools in Grouped by type use the same table layout as All spools.
- Added matching Spool, Manufacturer, Material, Colour, Remaining, Empty spool, Location, Tags, and Actions columns.
- Added a physical-spool sequence and database ID so identical spools remain distinguishable.
- Added the total remaining filament across every active spool to the inventory header.
- Kept each filament group's combined remaining total in its collapsed summary.
- Added responsive handling for the new total on mobile screens.

# PrintPilot 0.12.39

- Added All spools and Grouped by type inventory views.
- Grouped matching name, manufacturer, material, colour, and diameter values together.
- Added spool counts and combined remaining weight to every filament group.
- Added expandable individual-spool lists with remaining weight, location, tag status, Open, and Clone access.
- Preserved search, material filters, and sorting in both inventory views.
- Remembered the selected inventory view on the current device.
- Added a responsive grouped layout for phones, tablets, and desktops.

# PrintPilot 0.12.38

- Added Clone buttons to spool details and every filament inventory row.
- Copied filament type, manufacturer, material, colour, diameter, tare, full-spool weight, supplier, cost, currency, purchase date, location, and notes.
- Reset the cloned spool to its full starting filament weight.
- Generated fresh spool UUID and QR/NFC token identities for every clone.
- Prevented NFC assignments, tag status, scan counts, and scan history from being copied.
- Opened the cloned spool immediately so its details can be reviewed or adjusted.

# PrintPilot 0.12.37

- Enlarged QR codes on Bluetooth M220 spool labels.
- Increased the QR allocation from 38 percent to 58 percent of usable label width.
- Reduced internal raster padding so the QR can use more of the physical label height.
- Enlarged QR codes in the matching system-print preview for 50 × 30, 60 × 40, and 70 × 50 mm labels.
- Preserved a fitted text column beside the larger QR code.

# PrintPilot 0.12.36

- Replaced the Android camera-settings deep link that Chrome silently blocks.
- Added an expandable guide for enabling Camera specifically for the PrintPilot site.
- Clarified the difference between Chrome's global camera setting and PrintPilot's site permission.
- Kept Try camera again in the scanner for immediate recovery.

# PrintPilot 0.12.35

- Made spool pictures clickable in Empty Spool Preset settings and spool selection previews.
- Added a responsive full-size picture viewer for desktop and mobile.
- Added close-button, backdrop-tap, Escape-key, Enter-key, and Space-key controls.
- Added keyboard focus indicators and accessible picture labels.

# PrintPilot 0.12.34

- Added an Open camera settings button when Android denies QR scanner camera access.
- Added browser-aware Android settings links for Chrome, Edge, and Samsung Internet.
- Added a Try camera again button directly inside the QR scanner dialog.
- Kept the manual permission path visible if Android blocks the settings shortcut.

# PrintPilot 0.12.33

- Added an optional picture to every Empty Spool Preset.
- Added JPEG, PNG, and WebP upload validation with a 5 MB limit.
- Added picture previews, replacement, and removal in Filament settings.
- Added an automatic spool-model picture preview when selecting an Empty Spool Preset.
- Stored preset pictures in PrintPilot's managed application-data directory instead of PostgreSQL.

# PrintPilot 0.12.32

- Fixed the Scan QR button appearing to do nothing on Android browsers without BarcodeDetector.
- The scanner dialog now opens before camera and browser capability checks.
- Added a bundled jsQR compatibility decoder for live rear-camera scanning.
- Added visible messages for insecure access, denied camera permission, missing camera APIs, and decoder failures.
- Kept native BarcodeDetector as the preferred fast path when available.

# PrintPilot 0.12.31

- Removed the box drawn around Bluetooth labels.
- Removed the border from the on-screen and system-print label preview.
- Preserved the existing internal padding so QR and text remain clear of physical label edges.

# PrintPilot 0.12.30

- Limited the label preset editor to a compact 920 px working width.
- Reduced Width, Height, and Density fields to appropriately sized numeric inputs.
- Reduced preset input height and padding.
- Clicking a Default radio button now serializes and saves the preset list immediately.
- Kept normal preset edits under the explicit Save button.

# PrintPilot 0.12.29

- Fixed 50 × 30 dimensions being reused when a 60 × 40 preset was selected.
- Removed stale width, height, and density query-string overrides from printing.
- Normalized legacy URLs such as `size=60x40` to the matching saved preset.
- Guaranteed a default preset for older saved preset lists that did not contain one.
- Resolved Bluetooth width, height, and density exclusively from the active preset.

# PrintPilot 0.12.28

- Moved Tag Information below the Filament Spool summary.
- Changed the desktop spool page to a compact two-column layout.
- Narrowed Spool Details and reduced form label, input, select, and textarea sizes.
- Reduced QR width allocation to provide more room for label text.
- Replaced ellipsis truncation with automatic font-size fitting.

# PrintPilot 0.12.27

- Expanded label content to use the full height of taller physical labels.
- Increased the QR allocation from 42% to 48% of label width when height permits.
- Allowed text line spacing to scale up to 150% while limiting font growth to preserve horizontal fit.
- Applied the selected or default preset immediately before Bluetooth printing.

# PrintPilot 0.12.26

- Simplified the spool print page to show only the Label Size preset selector.
- Hid Width, Height, Print density, and Copies because they are supplied by the preset.
- Removed duplicate dimensions from preset names in the dropdown.
- Applying a preset immediately updates the Bluetooth width, height, and density internally.

# PrintPilot 0.12.25

- Added a Default selector to every label preset.
- The selected default automatically supplies width, height, and density when opening a print page.
- Centered label content within the M220's 72 mm printhead to match centered physical media.
- For a 50 mm label, the corrected print origin is 11 mm from the printhead edge.

# PrintPilot 0.12.24

- Moved printer details and label presets into one full-width **Label Printers** panel.
- Removed the duplicate visible Label-size presets textarea.
- Removed the redundant global M220 density field because density is stored per preset.
- Kept the hidden serialized preset value only for secure form submission.

# PrintPilot 0.12.23

- Added Print density from 1 through 8 to every saved label preset.
- Applying a preset now applies its name, width, height, and density together.
- Added a one-time density override on the spool label page.
- Migrated existing three-field presets to density 6 automatically.

# PrintPilot 0.12.22

- Replaced the pipe-delimited label preset textarea with a visual preset editor.
- Added separate Label name, Width (mm), and Height (mm) fields.
- Added an Add preset button and editable preset rows with Remove controls.
- Added a responsive single-column layout for phones.

# PrintPilot 0.12.21

- Added a dedicated **Settings → Label Printers** tab.
- Added a saved, editable label-size preset list using name, width, and height in millimetres.
- Added configurable M220 print density from 1 through 8.
- Loaded saved presets directly into the spool label dropdown.
- Preserved custom width and height fields for one-off label sizes.

# PrintPilot 0.12.20

- Added editable label width and height fields in millimetres.
- Kept common label sizes as presets that populate the dimension fields.
- Applied custom dimensions to Bluetooth rendering and the on-screen/system-print preview.
- Constrained M220 width to 10–72 mm and label height to 10–150 mm.

# PrintPilot 0.12.19

- Corrected M220 firmware right-alignment of narrow Bluetooth rasters.
- Restored the full 576-dot transmission width while anchoring label content at dot zero.
- Added white trailing padding instead of leading padding, preventing the 22 mm left offset on 50 mm labels.

# PrintPilot 0.12.18

- Fixed the `WIDTH_DOTS is not defined` error when rendering a Bluetooth label.
- Added validation preventing removed fixed-width constants from returning.

# PrintPilot 0.12.17

- Removed the fixed 72 mm raster and 22 mm left offset from 50 mm M220 labels.
- The Bluetooth raster command now uses the selected label's actual byte width.
- Kept QR, border, and text inside the selected physical label bounds.

# PrintPilot 0.12.16

- Fixed the Web Bluetooth chooser hiding M220-family printers that advertise serial-style names such as Q218E3CS1350005.
- Retained supported Phomemo service validation after device selection.
- Scaled label text to prevent the final lines from being clipped on 30 mm labels.

# PrintPilot 0.12.15

- Made both initial weight fields calculate each other immediately.
- Made both remaining weight fields calculate each other immediately.
- Changing the empty spool weight now recalculates both net filament values.
- Kept server-side validation and saved gross/net values synchronized.

# PrintPilot 0.12.14

- Fixed HTTP login failures caused by secure-only session cookies.
- Added forwarded HTTPS detection for Tailscale and TLS proxy access.
- Redirected expired CSRF submissions to a fresh form instead of a generic error page.
- Added safe size and linked-resource limits for 3MF preview parsing so one model cannot exhaust scanner memory.
- Reduced Mobile HTTPS reconciliation from every 10 seconds to every 5 minutes; request-path activation remains immediate.

# PrintPilot 0.12.13

- Stream the Tailscale registration URL into Settings as soon as the CLI emits it instead of waiting for browser approval or a command timeout.
- Display both an **Authorize this server** button and the complete registration URL.
- Record Tailscale's backend state and bounded CLI diagnostic when authorization cannot start.

# PrintPilot 0.12.12

- Refresh Mobile HTTPS status live while setup is active, including after returning from Tailscale approval.
- Detect Tailscale authorization from its JSON backend state before configuring Serve.
- Replace indefinite Pending states with an actionable failure after a bounded timeout.

# PrintPilot 0.12.11

- Added server-side Mobile HTTPS reconciliation every 10 seconds while setup needs completion.
- An already authorized Tailscale server now configures Serve and becomes Ready automatically.
- The Settings page refreshes throughout authorization instead of depending on a browser focus event.
- Replaced the misleading Queued badge with Running during a real setup operation.
- Corrected disable requests so they carry the unchecked enabled state to the privileged service.

# PrintPilot 0.12.10

- Moved the complete Mobile HTTPS install, authorization, configuration, repair, disable, and secure-launch workflow into PrintPilot Settings.

# PrintPilot 0.12.9

- Fixed **Check status and finish setup** reverting Mobile HTTPS to Disabled when an older environment value was still false.
- Recovery requests now carry and validate the enabled state and local HTTP port.
- The privileged recovery service explicitly applies enabled Mobile HTTPS before checking Tailscale and Serve.
- A stale Disabled runtime result is displayed as Pending when the saved PrintPilot setting is enabled.

# PrintPilot 0.12.8

- **Check status and finish setup** now triggers a dedicated privileged recovery service, even when the Package Manager worker is stopped or failed.
- Recovery resets and starts the Package Manager worker, resumes Tailscale setup, refreshes connection status, and verifies Tailscale Serve.
- Recovery results and failures are written back to **Settings → Mobile HTTPS** with no SSH commands required.

# PrintPilot 0.12.7

- Synchronized terminal-initiated Tailscale authorization links with **Settings → Mobile HTTPS**.
- Added in-app authorization completion and secure launch controls.

# PrintPilot 0.12.6

- Added **Settings → Mobile HTTPS** for enabling or disabling managed Tailscale HTTPS and choosing the local PrintPilot HTTP port.
- Added browser-visible connection, authorization, HTTPS URL, local target, and last-update status.
- Mobile HTTPS changes are queued through the existing root-owned worker with strict payload validation.
- `printpilotctl tailscale-setup` and upgrades now preserve the configured upstream port.

# PrintPilot 0.12.5

## Added

- Added Tailscale installation and HTTPS Serve configuration to the cumulative installer and Package Manager upgrade path.
- Existing authorized servers automatically restore the PrintPilot HTTPS proxy during upgrades.
- Fresh installations pause only the HTTPS activation step until the administrator completes one-time Tailscale authorization with `sudo printpilotctl tailscale-setup`.
- Added `printpilotctl tailscale-status` for connection and Serve diagnostics.
- Added `--without-tailscale` for installations that use another trusted HTTPS reverse proxy.

# PrintPilot 0.12.4

## Fixed

- Changed the initial weight workflow to accept the full spool scale reading and calculate net initial filament after subtracting the empty spool.
- Restored the gross remaining spool reading for older records from net remaining filament plus empty spool weight.
- The remaining percentage now compares net remaining filament with net initial filament.
- Added separate read-only calculated fields so the gross source readings and net filament values are visible together.

# PrintPilot 0.12.3

## Fixed

- Replaced the icon-only compressed mobile sidebar with an off-canvas navigation drawer that retains full labels.
- The mobile drawer no longer squeezes page content and closes after navigation, backdrop taps, or Escape.
- Improved small-screen headers, panel headings, M220 actions, and label preview containment.
- Split M220 diagnostics so an HTTP address reports the exact secure-context problem while an unsupported browser reports Web Bluetooth availability separately.

# PrintPilot 0.12.2

## Changed

- Renamed the live scale field to **Remaining spool weight (g)** so it clearly represents the current spool-plus-filament reading.
- Made **Calculated filament remaining (g)** read-only in the form.
- The server and browser calculate `remaining spool weight - empty spool weight`, so 250.0 g minus 193.2 g displays 56.8 g remaining.
- Updated validation and help text to use the same weight terminology throughout the spool workflow.

# PrintPilot 0.11.11

## Added

- Added **Measured total spool weight (g)** to New Spool and Edit Spool. This is the physical scale reading including both filament and the empty spool.
- Added live remaining-filament calculation using the selected/custom empty-spool tare weight.
- Added server-side tare subtraction so saved remaining filament is authoritative even when browser JavaScript is unavailable or modified.
- Added persistence of the last measured total spool weight and a summary on the spool details page.

## Changed

- When Measured total spool weight is present, **Remaining filament** is calculated as `measured total - empty spool weight` and becomes read-only in the browser.
- When no measured total is entered, Remaining filament remains available for manual entry.
- New-spool records still default Remaining filament to Initial filament weight when neither a measured total nor an explicit remaining value is provided.

## Validation

- Rejects negative/non-numeric weights, measured totals below the empty spool tare, and measured-total saves that do not include an empty-spool weight.
- Added package regression checks for the database migration, server calculation, and browser calculation.

# PrintPilot 0.11.10

## Added

- Added a validated **Source URL** property to STL and 3MF file details with a **Visit** button that opens the original model page in a new tab using safe `noopener noreferrer` behavior.
- Added **Settings > Filament > Empty Spool Presets** for named tare weights in grams, including lightweight spool values such as 20 g.
- Added create, edit, reorder, enable/disable, and delete controls for empty-spool presets. Existing spool records keep their stored tare weight when a preset changes or is deleted.
- Added empty-spool preset selection to both New Spool and Edit Spool forms, with a **Custom** fallback for manual gram entry.
- Added total and filtered spool counts at the top of Filament Management.

## Changed

- Replaced Filament Management spool cards with a compact sortable/filterable list/table.
- Moved **New Spool** out of the permanent right-side panel and into a responsive modal opened from a top-level **New Spool** button.
- Updated **Create spool + write NFC** and unknown-tag flows to use the same New Spool modal.
- Kept all filament data in PrintPilot. Empty-spool presets, purchase information, NFC, and QR identifiers do not change that storage model.

# PrintPilot 0.11.9

## Added

- Added mobile-friendly NFC and QR spool identification in the Filament tab. NFC and QR store only a PrintPilot spool identifier/URL while all filament information remains in the PrintPilot database.
- Added camera-based QR scanning through the browser Barcode Detector API and Web NFC scanning/writing where the device/browser supports it. QR remains the fallback when Web NFC is unavailable.
- Added NFC write/replace and erase/unassign actions from each spool page. Unknown PrintPilot tag tokens can be bound while creating a spool.
- Added spool tag information including tag type, token, assignment status, scan count, last scan time, and NFC serial number when exposed by the device/browser.
- Added Purchased From, Purchase Cost, Currency, Purchase Date, empty spool weight, filament diameter, storage location, and notes to spool records.
- Added printable informational QR labels with 2 x 1, 3 x 2, and 4 x 2 inch layouts, selectable displayed fields, preview, and multiple copies. Printed text is database-backed while the QR payload contains only the spool identifier.
- Added editable PrintPilot metadata to STL and 3MF file detail pages, including title, description, creator, source URL, license, tags, project/category, notes, favorite/status, material, nozzle size, layer height, infill, supports, orientation, preferred printer, and print profile notes. Original model files are not modified.

## Changed

- Removed Print Jobs from the normal main navigation and Settings tabs. Existing print-job tables and data remain intact for compatibility and possible future re-enabling.
- Printer definitions are now managed directly under Settings > Printers and remain available as preferred-printer metadata for STL and 3MF files.

# PrintPilot 0.11.8

## Fixed

- Fixed managed-library creation under hardened Apache services using `RestrictSUIDSGID=yes`. Runtime PHP directory creation now requests normal `0770` permissions instead of attempting to set the setgid bit.
- Kept setgid ownership and default ACL inheritance as a root-installer responsibility, so `/srv/printpilot` compatibility symlinks such as `/srv/printpilot -> /srv/printory` remain supported without weakening the Apache sandbox.
- Fixed Image-to-SVG save indexing so the generated SVG is indexed against the source file's real library rather than treating the source `model_files.id` as a library ID.
- Fixed the same generated-file indexing defect in SVG-to-STL saves.
- Added package validation that rejects setgid requests from managed-library runtime PHP and verifies both conversion save paths resolve their actual library before immediate indexing.

# PrintPilot 0.11.7

## Added

- Added **Convert to SVG** to supported raster image context menus and full file viewers.
- Added PNG, JPG/JPEG, BMP, GIF, and WebP tracing through ImageMagick and Potrace.
- Added black-and-white silhouette, grayscale-layer, and multi-color tracing modes.
- Added controls for threshold, smoothing, noise removal, corner sharpness, path simplification, background removal, transparency behavior, color count, grayscale levels, inversion, and maximum trace dimensions.
- Added a side-by-side original image and generated SVG preview before saving.
- Added same-folder SVG output with Replace, Keep both, or Cancel conflict handling.
- Added conversion provenance, source-file linkage, saved settings, and audit history for generated SVG files.
- Added BMP upload, preview, and conversion support.

## Security and reliability

- Runs ImageMagick and Potrace without a command shell and with bounded execution time and output size.
- Sanitizes the generated SVG before previewing or saving it.
- Preserves the original raster image and indexes the generated SVG transactionally before reporting success.
- Cleans expired image tracing workspaces during scheduled library scans.
- Installs ImageMagick and Potrace as cumulative package dependencies.

# PrintPilot 0.11.6

## Added

- Added safe SVG previews in the File Manager inspector and full-file viewer with zoom, fit, rotate, full-screen, download, and transparent-background support.
- Added SVG Properties for dimensions, `viewBox`, drawable-shape count, file metadata, path, MIME type, and checksum.
- Added **Convert to STL** to SVG context menus and Properties pages.
- Added SVG-to-STL settings for extrusion height, base thickness, scale, source units, curve resolution, centering, outline mode, and wall thickness.
- Added optional selection of named SVG paths and layer groups.
- Added an interactive 3D conversion preview before saving.
- Added same-folder STL output with Replace, Keep both, or Cancel conflict handling.
- Added conversion provenance linking generated STLs to the source SVG and recording settings in Properties and audit history.
- Added OpenSCAD as an installer-managed conversion dependency and automatic cleanup of expired conversion workspaces.

## Security and reliability

- Sanitizes SVG previews by removing scripts, event handlers, unsafe URLs, external resources, animation, embedded objects, and unsupported active content.
- Serves sanitized SVG previews through an authenticated sandboxed endpoint with a restrictive content-security policy.
- Converts a sanitized temporary SVG rather than the original file.
- Keeps the original SVG unchanged and indexes the generated STL transactionally before reporting success.
- Disables PHP PCRE JIT in the PrintPilot override to prevent repeated executable-memory warnings on restricted servers.

# PrintPilot 0.11.5

## Added

- Added immediate database indexing after every successful File Manager upload so newly stored files appear without waiting for a full library scan.
- Added durable upload receipts containing the original filename, stored path, size, checksum, index status, and error details.
- Added a **Pending indexing** File Manager panel for files safely stored on disk while indexing retries.
- Added **Rescan current folder** to the Tools menu and the blank-area context menu to reconcile disk-only files immediately.
- Added right-click actions on blank File Manager space, including **New Folder**, **Upload files or folder**, and **Rescan current folder**.
- Added multi-selection drag moves from the main pane onto destination folders in the main pane, with an item-count drag badge.

## Fixed

- Fixed intermittent uploads that completed successfully on disk but remained invisible because the background scanner had not indexed them.
- Fixed upload success being reported before the final destination and database index entry were verified.
- Fixed unclear 256 MB batch failures by separating the per-file limit from the combined `post_max_size` request limit.
- Fixed background scans leaving upload receipts in a pending state after the matching file was indexed.
- Preserved the current File Manager folder, view, sort, tree, scroll, and selection state during upload reconciliation and multi-item moves.

# PrintPilot 0.11.4

## Added

- Added direct drag-and-drop moves from the File Manager pane onto folders in the left navigation tree.
- Added drag-and-drop folder reorganization directly within the left navigation tree.
- Added valid-target highlighting, hover expansion, edge auto-scroll, conflict choices, audit logging, and a five-minute Undo action for moves.
- Added a clear **Back to File Manager** control on STL, 3MF, PDF, and other full Properties pages, including Escape-key and browser-history support.
- Added per-file upload results for multi-file and folder uploads.

## Fixed

- Fixed multi-file selection and drag-and-drop batches appearing to upload only the first file.
- Fixed external file drops opening unnecessary prompts. Valid files now upload immediately and prompt only for duplicates.
- Fixed uploads and moves redirecting away from the current File Manager folder.
- Preserved the current library, path, view mode, sort order, tree state, scroll position, and selection during upload and move refreshes.
- Added duplicate choices for Replace, Keep both, and Skip, while allowing non-conflicting files in the same batch to complete.
- Fixed standalone files moved through the sidebar being converted into model folders.

# PrintPilot 0.11.3

## Added

- Added Settings controls for all six PHP upload limits with configured and effective value reporting.
- Added a root-worker action that writes dedicated PHP override files, validates Apache, reloads it, and restores prior files after failure.
- Added authenticated PDF byte-range streaming and a full browser-native PDF reader.
- Added PDF page count to Properties when `pdfinfo` is available.
- Added standalone-file utility tests and pre-activation syntax validation for every PHP file.

## Fixed

- Fixed PDF and document uploads failing because `sanitize_upload_filename()` was missing.
- Fixed the strict-types outage by keeping `declare(strict_types=1);` as the first statement and loading the sanitizer through the shared bootstrap.
- Fixed the blank PDF inspector and full-file preview.
- Fixed generic size-limit failures by reporting the active upload constraint.

# PrintPilot 0.11.2

## Fixed

- Repaired managed-library creation by self-healing `/srv/printpilot/libraries`, applying inherited ACLs, and validating real directory and file creation as `www-data` during installation.
- Added exact managed-storage path and operating-system error details when library creation cannot proceed.

## Added

- Added a **Rename** button to every library. Renaming changes the friendly display name without moving the storage directory.
- Added a **Scan schedule** editor for every library with automatic scan enable/disable and intervals from five minutes through weekly.
- Added next-scan, queued, due-now, and manual-scan status to library cards.
- Removed redundant three-dot action buttons from File Manager rows while preserving right-click menus, keyboard shortcuts, toolbar actions, and the Properties pane.
# 0.12.1

- Prevented remaining filament from exceeding the spool's initial filament weight.
- Added immediate form feedback for inconsistent manual and scale-derived weights.
- Added remaining-weight percentage bars to the main Filament inventory.

# 0.12.0

- Added direct Phomemo M220 Bluetooth printing from the spool QR label page on Android Chrome and Edge.
- Added native 203 DPI raster rendering, M220 label presets, progress, copies, connection status, and retry-friendly errors.
- Kept the existing system print workflow as a fallback for desktop and unsupported browsers.
# 0.12.7

- Show the one-time Tailscale authorization URL under Settings → Mobile HTTPS even when setup was started with `printpilotctl`.
- Add a Check status and finish setup action after Tailscale approval.
- Show an Open PrintPilot securely button when the trusted `ts.net` address is ready.
- Keep command-line and browser-managed Mobile HTTPS status synchronized.
# PrintPilot 0.12.10

- Moved the complete Tailscale Mobile HTTPS lifecycle into **Settings → Mobile HTTPS**.
- **Set up or repair Mobile HTTPS** now installs Tailscale, enables its service, requests authorization, configures Serve, verifies the URL, and handles repairs.
- Returning from the one-time browser approval automatically resumes setup.
- Pending setup refreshes in the UI until the authorization link or secure URL is available.
- Enabling and disabling Mobile HTTPS now use the same dedicated privileged UI workflow instead of the Package Manager queue.
- Removed the Package Manager worker dependency from Mobile HTTPS recovery.
