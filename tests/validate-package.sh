#!/usr/bin/env bash
set -Eeuo pipefail
ROOT="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
VERSION="$(tr -d '[:space:]' < "$ROOT/VERSION")"

bash -n "$ROOT/install.sh"
bash -n "$ROOT/scripts/build-package.sh"
bash -n "$ROOT/app/bin/printpilotctl"
bash -n "$ROOT/app/bin/printpilot-package-helper"
bash -n "$ROOT/app/bin/printpilot-package-worker"
bash -n "$ROOT/app/bin/printpilot-mobile-https-recovery"

if command -v php >/dev/null 2>&1; then
  find "$ROOT" -type f -name '*.php' -print0 | xargs -0 -n1 php -l >/dev/null
fi
if command -v node >/dev/null 2>&1; then
  node --check "$ROOT/app/public/assets/app.js"
  node --check "$ROOT/app/public/assets/ui-recovery.js"
  node --check "$ROOT/app/public/assets/file-manager-menus.js"
  node "$ROOT/tests/test-clipboard.cjs"
  node "$ROOT/tests/test-folder-dialog.cjs"
  node "$ROOT/tests/test-folder-rename.cjs"
  node "$ROOT/tests/test-filament-form.cjs"
  node "$ROOT/tests/test-storage-capacity.cjs"
  node "$ROOT/tests/test-folder-chart.cjs"
fi

if command -v php >/dev/null 2>&1; then
  php "$ROOT/app/tests/test-github-updates.php"
  php -n "$ROOT/app/tests/test-github-transport.php"
  php "$ROOT/app/tests/test-multipart-3mf.php"
  php "$ROOT/app/tests/test-high-poly-stl.php"
  php "$ROOT/app/tests/test-preview-depth.php"
  php "$ROOT/app/tests/test-viewer-triangle-limit.php"
  php "$ROOT/app/tests/test-authentication.php"
  php "$ROOT/app/tests/test-authentication-settings.php"
  php "$ROOT/app/tests/test-file-utilities.php"
  php "$ROOT/app/tests/test-menu-markup.php"
  php "$ROOT/app/tests/test-model-search.php"
  php "$ROOT/app/tests/test-system-info.php"
  php "$ROOT/app/tests/test-storage-breakdown.php"
  php "$ROOT/app/tests/test-filament-usage.php"
  php "$ROOT/app/tests/test-filament-estimate.php"
  php "$ROOT/app/tests/test-folder-names.php"
  php "$ROOT/app/tests/test-folder-copy-properties.php"
  php "$ROOT/app/tests/test-file-rename.php"
  php "$ROOT/app/tests/test-layerling-workflow.php"
  php "$ROOT/app/tests/test-upload-reconciliation.php"
  php "$ROOT/app/tests/test-svg-workflow.php"
  php "$ROOT/app/tests/test-image-vector-workflow.php"
  php "$ROOT/app/tests/test-filament-tags-and-file-metadata.php"
  if php -r 'exit(function_exists("mb_strtolower") ? 0 : 1);'; then
    php "$ROOT/app/tests/test-model-launch.php"
  else
    echo "PHP mbstring extension unavailable in build container; model-launch runtime test skipped." >&2
  fi
  if php -r 'exit(class_exists("ZipArchive") ? 0 : 1);'; then
    php "$ROOT/app/tests/test-model-to-3mf.php"
  else
    echo "PHP ZIP extension unavailable in build container; model-to-3mf runtime test skipped." >&2
  fi
else
  echo "PHP is unavailable; skipping PHP lint and runtime tests." >&2
fi

if command -v php >/dev/null 2>&1; then
  PACKAGE_VALUES="$(php -r '
    $j=json_decode(file_get_contents($argv[1]), true, 32, JSON_THROW_ON_ERROR);
    echo ($j["app_id"] ?? ""), "\n", ($j["canonical_app_id"] ?? ""), "\n", ($j["name"] ?? ""), "\n", ($j["version"] ?? "");
  ' "$ROOT/PACKAGE.json")"
else
  PACKAGE_VALUES="$(python3 - "$ROOT/PACKAGE.json" <<'PY'
import json
import sys
with open(sys.argv[1], encoding="utf-8") as handle:
    package = json.load(handle)
print(package.get("app_id", ""))
print(package.get("canonical_app_id", ""))
print(package.get("name", ""))
print(package.get("version", ""))
PY
)"
fi
[[ "$(printf '%s\n' "$PACKAGE_VALUES" | sed -n '1p')" == printpilot ]] || { echo "Package app_id is invalid." >&2; exit 1; }
[[ "$(printf '%s\n' "$PACKAGE_VALUES" | sed -n '2p')" == printpilot ]] || { echo "Canonical app_id is invalid." >&2; exit 1; }
[[ "$(printf '%s\n' "$PACKAGE_VALUES" | sed -n '3p')" == PrintPilot ]] || { echo "Product name is invalid." >&2; exit 1; }
[[ "$(printf '%s\n' "$PACKAGE_VALUES" | sed -n '4p')" == "$VERSION" ]] || { echo "PACKAGE.json version does not match VERSION." >&2; exit 1; }

for required in \
  app/public/geometry.php \
  app/public/assets/ui-recovery.js \
  app/public/preview.php \
  app/public/layerling-preview.php \
  app/public/package-download.php \
  app/src/layerling.php \
  app/bin/generate-preview.php \
  app/bin/printpilot-package-helper \
  app/bin/printpilot-package-worker \
  app/bin/printpilotctl \
  app/bin/printpilot-mobile-https-recovery \
  app/systemd/printpilot-package-worker.service \
  app/systemd/printpilot-package-queue.path \
  app/systemd/printpilot-package-queue.timer \
  app/systemd/printpilot-mobile-https-recovery.service \
  app/systemd/printpilot-mobile-https-recovery.path \
  app/systemd/printpilot-mobile-https-recovery.timer \
  app/sudoers-printpilot-package-manager \
  app/database/migrations/003_previews_and_package_manager.sql \
  app/database/migrations/004_categories_and_library_browser.sql \
  app/database/migrations/005_printpilot_branding_and_default_library.sql \
  app/database/migrations/006_workflow_ui_trash_and_settings.sql \
  app/database/migrations/007_desktop_file_manager.sql \
  app/database/migrations/008_true_file_manager.sql \
  app/database/migrations/009_multipart_3mf_previews.sql \
  app/database/migrations/010_geometry_pipeline_and_package_manager.sql \
  app/database/migrations/011_users_mfa_and_standalone_files.sql \
  app/database/migrations/012_upload_limits_and_pdf_viewer.sql \
  app/database/migrations/013_upload_receipts_and_reconciliation.sql \
  app/database/migrations/014_svg_preview_and_conversion.sql \
  app/database/migrations/016_model_file_metadata.sql \
  app/database/migrations/017_filament_tags_and_labels.sql \
  app/database/migrations/018_empty_spool_presets.sql \
  app/database/migrations/019_filament_measured_total_weight.sql \
  app/database/migrations/020_filament_initial_total_weight.sql \
  app/database/migrations/021_mobile_https_settings.sql \
  app/public/spool-qr.php \
  app/public/empty-spool-preset-image.php \
  app/public/external-model.php \
  app/public/assets/phomemo-m220.js \
  app/public/assets/jsQR.js \
  app/public/assets/jsQR.LICENSE \
  app/tests/test-filament-tags-and-file-metadata.php \
  app/tests/test-model-search.php \
  app/tests/test-model-launch.php \
  app/tests/test-model-to-3mf.php \
  app/tests/test-multipart-3mf.php \
  app/tests/test-authentication.php \
  app/tests/test-high-poly-stl.php \
  app/tests/test-viewer-triangle-limit.php \
  app/tests/test-file-utilities.php \
  app/tests/test-layerling-workflow.php \
  app/tests/test-upload-reconciliation.php \
  app/tests/test-svg-workflow.php \
  app/src/categories.php \
  app/src/files.php \
  app/src/model_launch.php \
  app/src/model_conversion.php \
  app/src/svg.php \
  app/src/settings.php \
  app/src/trash.php \
  app/public/svg-preview.php \
  app/public/svg-conversion-geometry.php \
  app/apache/printpilot.conf.template; do
  [[ -f "$ROOT/$required" ]] || { echo "Required file is missing: $required" >&2; exit 1; }
done

grep -q 'data-m220-label' "$ROOT/app/public/index.php" && grep -q 'MAX_WIDTH_BYTES = 72' "$ROOT/app/public/assets/phomemo-m220.js" || {
  echo "Phomemo M220 direct-print integration is missing." >&2; exit 1;
}
grep -q 'bambustudio://open?file=' "$ROOT/app/src/model_launch.php" && \
grep -q 'model_launch_signature_is_valid' "$ROOT/app/public/external-model.php" && \
grep -q 'Open in Bambu Studio' "$ROOT/app/public/index.php" || {
  echo "Bambu Studio model launching support is missing." >&2; exit 1;
}
grep -q "action === 'convert_model_to_3mf'" "$ROOT/app/public/index.php" && \
grep -q 'function model_conversion_stl_to_3mf' "$ROOT/app/src/model_conversion.php" && \
grep -q 'function model_conversion_step_to_stl' "$ROOT/app/src/model_conversion.php" && \
grep -q 'data-model-conversion-form' "$ROOT/app/public/index.php" && \
grep -q 'command -v gmsh' "$ROOT/install.sh" && \
grep -q 'class_exists("ZipArchive")' "$ROOT/install.sh" || {
  echo "STL and STEP to 3MF conversion support is missing." >&2; exit 1;
}
grep -q '.spool-count-summary { min-width:130px; margin-left:auto;' "$ROOT/app/public/assets/app.css" || {
  echo "Right-aligned filament spool count is missing." >&2; exit 1;
}
grep -q "post_string('label_presets_text')" "$ROOT/app/public/index.php" && \
grep -q 'name="label_presets_text"' "$ROOT/app/public/index.php" && \
grep -q 'const savePresetsImmediately' "$ROOT/app/public/assets/app.js" && \
grep -q 'removedDefault' "$ROOT/app/public/assets/app.js" || {
  echo "Reliable label preset default and removal saving is missing." >&2; exit 1;
}
grep -q 'SAVED_PRINTER_KEY' "$ROOT/app/public/assets/phomemo-m220.js" && \
grep -q 'restoreGrantedDevice' "$ROOT/app/public/assets/phomemo-m220.js" && \
grep -q "connectButton.textContent = 'Change printer'" "$ROOT/app/public/assets/phomemo-m220.js" && \
grep -q 'prepareSavedPrinter();' "$ROOT/app/public/assets/phomemo-m220.js" || {
  echo "Remembered M220 automatic reconnect support is missing." >&2; exit 1;
}
grep -q 'data-total-initial' "$ROOT/app/public/index.php" && \
grep -q 'const appendProgress' "$ROOT/app/public/assets/app.js" && \
grep -q 'appendProgress(totals' "$ROOT/app/public/assets/app.js" && \
grep -q 'appendProgress(remaining' "$ROOT/app/public/assets/app.js" || {
  echo "Grouped and total filament progress bars are missing." >&2; exit 1;
}
grep -q 'AS remaining_total' "$ROOT/app/public/index.php" && \
grep -q 'data-total-remaining' "$ROOT/app/public/index.php" && \
grep -q "filament-group-table" "$ROOT/app/public/assets/app.js" && \
grep -q "total remaining" "$ROOT/app/public/assets/app.js" || {
  echo "Grouped spool table or total remaining summary is missing." >&2; exit 1;
}
grep -q 'data-filament-group-data' "$ROOT/app/public/index.php" && \
grep -q "Grouped by type" "$ROOT/app/public/assets/app.js" && \
grep -q "printpilot-filament-view" "$ROOT/app/public/assets/app.js" && \
grep -q '.filament-type-group' "$ROOT/app/public/assets/app.css" || {
  echo "Grouped filament inventory view is missing." >&2; exit 1;
}
grep -q "if (\$action === 'clone_spool')" "$ROOT/app/public/index.php" && \
grep -q "audit('spool.cloned'" "$ROOT/app/public/index.php" && \
grep -q "action: 'clone_spool'" "$ROOT/app/public/assets/app.js" && \
grep -q "textContent = 'Clone spool'" "$ROOT/app/public/assets/app.js" && \
grep -q "post_string('clone_with_edits') === '1'" "$ROOT/app/public/index.php" && \
grep -q "fields.clone_with_edits = '1'" "$ROOT/app/public/assets/app.js" && \
grep -q "post_string('post_update') === 'print_label'" "$ROOT/app/public/index.php" && \
grep -q "postUpdate.value = 'print_label'" "$ROOT/app/public/assets/app.js" || {
  echo "Filament spool cloning support is missing." >&2; exit 1;
}
grep -q 'contentWidth \* 0.58' "$ROOT/app/public/assets/phomemo-m220.js" && \
grep -q 'width: 36mm; height: 36mm' "$ROOT/app/public/assets/app.css" || {
  echo "Enlarged spool QR label layout is missing." >&2; exit 1;
}
grep -q 'spool-picture-lightbox' "$ROOT/app/public/assets/app.js" && \
grep -q 'data-spool-picture-zoom' "$ROOT/app/public/assets/app.js" && \
grep -q 'spool-picture-lightbox::backdrop' "$ROOT/app/public/assets/app.css" || {
  echo "Click-to-enlarge spool picture support is missing." >&2; exit 1;
}
grep -q 'data-show-camera-steps' "$ROOT/app/public/index.php" && \
grep -q 'data-camera-steps' "$ROOT/app/public/assets/app.js" && \
grep -q 'data-qr-retry' "$ROOT/app/public/index.php" || {
  echo "Android QR camera permission recovery controls are missing." >&2; exit 1;
}
grep -q 'save_empty_spool_preset_image' "$ROOT/app/public/index.php" && \
grep -q 'name="preset_image"' "$ROOT/app/public/index.php" && \
grep -q 'empty-spool-select-preview' "$ROOT/app/public/assets/app.js" && \
grep -q 'image/webp' "$ROOT/app/public/empty-spool-preset-image.php" || {
  echo "Empty spool preset picture support is missing." >&2; exit 1;
}
grep -q 'const widthBytes = MAX_WIDTH_BYTES;' "$ROOT/app/public/assets/phomemo-m220.js" && \
grep -q 'raster.widthBytes & 0xff' "$ROOT/app/public/assets/phomemo-m220.js" && \
grep -q 'Math.floor((rasterWidth - contentWidth) / 2)' "$ROOT/app/public/assets/phomemo-m220.js" && \
grep -q 'getImageData(0, 0, rasterWidth, height)' "$ROOT/app/public/assets/phomemo-m220.js" || {
  echo "Full-width, left-anchored M220 raster alignment is missing." >&2; exit 1;
}
if grep -qE '\bWIDTH_(DOTS|BYTES)\b' "$ROOT/app/public/assets/phomemo-m220.js"; then
  echo "Removed fixed-width M220 constants are still referenced." >&2; exit 1
fi
grep -Fq "makeDimension('width_mm'" "$ROOT/app/public/assets/app.js" && \
grep -Fq "makeDimension('height_mm'" "$ROOT/app/public/assets/app.js" && \
grep -q '\$requestedLabelSize' "$ROOT/app/public/index.php" && \
grep -q '\$legacySize' "$ROOT/app/public/index.php" || {
  echo "Preset-resolved millimetre label dimensions are missing." >&2; exit 1;
}
grep -q "'label-printers' => 'Label Printers'" "$ROOT/app/public/index.php" && \
grep -q "label_presets_text" "$ROOT/app/public/index.php" && \
grep -q "label_printers.m220_density" "$ROOT/app/public/index.php" && \
grep -q "data-label-size-presets" "$ROOT/app/public/index.php" && \
grep -q "savedLabelPresets" "$ROOT/app/public/assets/app.js" || {
  echo "Label Printers settings tab or saved preset integration is missing." >&2; exit 1;
}
grep -q 'data-add-label-preset' "$ROOT/app/public/assets/app.js" && \
grep -q 'data-new-label-name' "$ROOT/app/public/assets/app.js" && \
grep -q 'data-new-label-width' "$ROOT/app/public/assets/app.js" && \
grep -q 'data-new-label-height' "$ROOT/app/public/assets/app.js" && \
grep -q '.label-preset-add' "$ROOT/app/public/assets/app.css" || {
  echo "Friendly label preset editor is missing." >&2; exit 1;
}
grep -q 'data-new-label-density' "$ROOT/app/public/assets/app.js" && \
grep -q 'data-preset-density' "$ROOT/app/public/assets/app.js" && \
grep -q "makeDimension('density'" "$ROOT/app/public/assets/app.js" && \
grep -q "'density' => max(1, min(8" "$ROOT/app/public/index.php" || {
  echo "Per-label print density is missing." >&2; exit 1;
}
grep -q 'label-printer-settings-unified' "$ROOT/app/public/assets/app.js" && \
grep -q "sourceLabel.style.display = 'none'" "$ROOT/app/public/assets/app.js" && \
grep -q 'globalDensity?.remove()' "$ROOT/app/public/assets/app.js" && \
grep -q '.label-printer-settings-unified' "$ROOT/app/public/assets/app.css" || {
  echo "Unified Label Printers settings layout is missing." >&2; exit 1;
}
grep -q 'data-preset-default' "$ROOT/app/public/assets/app.js" && \
grep -q "'default' => !empty" "$ROOT/app/public/index.php" && \
grep -q '\$defaultLabelSize' "$ROOT/app/public/index.php" || {
  echo "Default label preset support is missing." >&2; exit 1;
}
grep -q "option.textContent = String(preset.name)" "$ROOT/app/public/assets/app.js" && \
grep -q "input.type = 'hidden'" "$ROOT/app/public/assets/app.js" && \
grep -q 'copiesLabel.style.display' "$ROOT/app/public/assets/app.js" || {
  echo "Preset-only label print controls are missing." >&2; exit 1;
}
grep -q 'contentWidth \* 0.58' "$ROOT/app/public/assets/phomemo-m220.js" && \
grep -q 'Math.min(1.5, availableHeight / requiredHeight)' "$ROOT/app/public/assets/phomemo-m220.js" && \
grep -q 'applySelectedPreset();' "$ROOT/app/public/assets/app.js" || {
  echo "Full-height label fitting is missing." >&2; exit 1;
}
grep -q 'spool-summary-column' "$ROOT/app/public/assets/app.js" && \
grep -q '.spool-details-panel' "$ROOT/app/public/assets/app.css" && \
grep -q 'contentWidth \* 0.58' "$ROOT/app/public/assets/phomemo-m220.js" && \
grep -q 'while (fontSize > 11' "$ROOT/app/public/assets/phomemo-m220.js" || {
  echo "Compact spool layout or label text fitting is missing." >&2; exit 1;
}
grep -q 'defaultControl.addEventListener' "$ROOT/app/public/assets/app.js" && \
grep -q 'form.requestSubmit()' "$ROOT/app/public/assets/app.js" && \
grep -q 'max-width:920px' "$ROOT/app/public/assets/app.css" && \
grep -q '110px 110px 105px' "$ROOT/app/public/assets/app.css" || {
  echo "Compact presets or immediate default saving is missing." >&2; exit 1;
}
if grep -q 'strokeRect' "$ROOT/app/public/assets/phomemo-m220.js"; then
  echo "Bluetooth label border is still present." >&2; exit 1
fi
grep -q '.qr-info-label.*border: 0' "$ROOT/app/public/assets/app.css" || {
  echo "Preview label border is still present." >&2; exit 1;
}
grep -q 'assets/jsQR.js' "$ROOT/app/public/index.php" && \
grep -q "typeof window.jsQR" "$ROOT/app/public/assets/app.js" && \
grep -q "compatibility mode" "$ROOT/app/public/assets/app.js" && \
grep -q "Camera permission was denied" "$ROOT/app/public/assets/app.js" || {
  echo "Mobile QR compatibility scanner is missing." >&2; exit 1;
}
grep -q 'acceptAllDevices: true' "$ROOT/app/public/assets/phomemo-m220.js" && \
grep -q 'Q\[0-9A-Z-\]' "$ROOT/app/public/assets/phomemo-m220.js" && \
grep -q 'availableHeight / requiredHeight' "$ROOT/app/public/assets/phomemo-m220.js" || {
  echo "Serial-name M220 discovery or bounded label layout is missing." >&2; exit 1;
}
grep -q -- '--with-tailscale' "$ROOT/install.sh" && \
grep -q 'TAILSCALE_UPSTREAM_PORT' "$ROOT/install.sh" && \
grep -q 'tailscale-setup)' "$ROOT/app/bin/printpilotctl" || {
  echo "Installer-managed Tailscale HTTPS integration is missing." >&2; exit 1;
}
grep -q "'mobile-https' => 'Mobile HTTPS'" "$ROOT/app/public/index.php" && \
grep -q 'configure-tailscale' "$ROOT/app/bin/printpilot-package-helper" && \
grep -q 'configure-tailscale' "$ROOT/app/bin/printpilot-package-worker" && \
grep -q 'mobile_https.recover' "$ROOT/app/public/index.php" && \
grep -q 'array_key_exists("enabled"' "$ROOT/app/bin/printpilot-mobile-https-recovery" && \
grep -q 'configure-tailscale.*request_values' "$ROOT/app/bin/printpilot-mobile-https-recovery" && \
grep -q 'tailscale serve status' "$ROOT/app/bin/printpilot-mobile-https-recovery" || {
  echo "Settings-managed Mobile HTTPS integration is missing." >&2; exit 1;
}
grep -q 'data-mobile-https-authorize' "$ROOT/app/public/index.php" && \
grep -q 'printpilotMobileHttpsApprovalPending' "$ROOT/app/public/assets/app.js" && \
grep -q 'Set up or repair Mobile HTTPS' "$ROOT/app/public/index.php" || {
  echo "The complete UI-driven Mobile HTTPS flow is missing." >&2; exit 1;
}
if command -v node >/dev/null 2>&1; then
  node --check "$ROOT/app/public/assets/phomemo-m220.js"
fi

grep -q 'queue_package_manager_request' "$ROOT/app/public/index.php" || {
  echo "Package Manager request queue integration is missing." >&2; exit 1;
}
if grep -q '/usr/bin/sudo.*printpilot-package-helper' "$ROOT/app/public/index.php"; then
  echo "The web application still invokes the Package Manager through sudo." >&2; exit 1;
fi
grep -q 'PathExistsGlob=/var/lib/printpilot/packages/requests/.*request.json' "$ROOT/app/systemd/printpilot-package-queue.path" || {
  echo "Package Manager request path watcher is missing." >&2; exit 1;
}
grep -q 'printpilot-package-worker' "$ROOT/app/systemd/printpilot-package-worker.service" || {
  echo "Package Manager worker service is missing." >&2; exit 1;
}
grep -Eq 'self-test.*validate.*queue-install.*queue-rollback|validate.*queue-install.*queue-rollback.*self-test' "$ROOT/app/bin/printpilot-package-worker" || {
  echo "Package Manager worker action validation is missing." >&2; exit 1;
}
grep -q 'app_id.*printpilot.*app_id.*printory\|app_id.*printory.*app_id.*printpilot' "$ROOT/app/bin/printpilot-package-helper" || {
  echo "Package Manager transition package compatibility is missing." >&2; exit 1;
}
grep -q 'PACKAGE_TEST_REQUEST=' "$ROOT/install.sh" && grep -q 'printpilot-package-worker.service' "$ROOT/install.sh" || {
  echo "Installer Package Manager queue self-test is missing." >&2; exit 1;
}
grep -q 'rm -f /etc/sudoers.d/printpilot-package-manager /etc/sudoers.d/printory-package-manager' "$ROOT/install.sh" || {
  echo "Installer does not retire obsolete Package Manager sudo rules." >&2; exit 1;
}
grep -q 'Main Model Library' "$ROOT/app/database/migrations/005_printpilot_branding_and_default_library.sql" || {
  echo "Automatic Main Model Library migration is missing." >&2; exit 1;
}
grep -q 'MANAGED_LIBRARY_ROOT="\$MODEL_ROOT/libraries"' "$ROOT/install.sh" || {
  echo "Managed library root configuration is missing." >&2; exit 1;
}
grep -q 'managed_library_path_for_name' "$ROOT/app/public/index.php" || {
  echo "Automatic managed-library path generation is missing." >&2; exit 1;
}
if grep -q '<label>Absolute path<input name="root_path" required' "$ROOT/app/public/index.php"; then
  echo "The normal library workflow still requires an absolute path." >&2; exit 1;
fi

ADD_LIBRARY_MARKUP="$(grep -F '<input type="hidden" name="action" value="add_library">' "$ROOT/app/public/index.php" || true)"
[[ -n "$ADD_LIBRARY_MARKUP" ]] || { echo "The normal Add Library form is missing." >&2; exit 1; }
if printf '%s\n' "$ADD_LIBRARY_MARKUP" | grep -qE 'root_path|library_type|existing_mode'; then
  echo "The normal Add Library workflow exposes advanced storage controls." >&2; exit 1;
fi
grep -q 'Settings → Libraries' "$ROOT/app/public/index.php" || {
  echo "Advanced library configuration was not moved to Settings." >&2; exit 1;
}
grep -q 'data-upload-kind="model"' "$ROOT/app/public/index.php" && grep -q 'data-upload-drop-zone' "$ROOT/app/public/index.php" || {
  echo "Model drag-and-drop upload UI is missing." >&2; exit 1;
}
grep -q 'data-upload-kind="package"' "$ROOT/app/public/index.php" && grep -q 'Drop a PrintPilot .tar.gz package here' "$ROOT/app/public/index.php" || {
  echo "Package Manager drag-and-drop upload UI is missing." >&2; exit 1;
}
grep -q 'upload_paths\[\]' "$ROOT/app/public/assets/app.js" || {
  echo "Folder-relative model upload paths are missing." >&2; exit 1;
}
grep -q 'function extract_model_zip' "$ROOT/app/src/models.php" && grep -q "extension === 'zip'" "$ROOT/app/public/index.php" || {
  echo "Safe ZIP extraction for model uploads is missing." >&2; exit 1;
}
if grep -qE 'php_admin_value (upload_max_filesize|post_max_size|max_file_uploads|max_execution_time|max_input_time|memory_limit)' "$ROOT/app/apache/printpilot.conf.template"; then
  echo "Apache template contains non-overridable upload settings." >&2; exit 1;
fi
grep -q 'upload_max_filesize = ${upload}M' "$ROOT/app/bin/printpilot-package-helper" && \
grep -q 'post_max_size = ${post}M' "$ROOT/app/bin/printpilot-package-helper" && \
grep -q 'max_file_uploads = ${files}' "$ROOT/app/bin/printpilot-package-helper" || {
  echo "Root-managed PHP upload configuration is missing." >&2; exit 1;
}
grep -q 'data-context-actions' "$ROOT/app/public/index.php" && grep -q "contextmenu" "$ROOT/app/public/assets/app.js" || {
  echo "File Manager right-click context menus are missing." >&2; exit 1;
}
grep -q "item_type IN ('model','category','file')" "$ROOT/app/database/migrations/006_workflow_ui_trash_and_settings.sql" || {
  echo "Trash schema is missing required item types." >&2; exit 1;
}
grep -q 'function trash_model' "$ROOT/app/src/trash.php" && grep -q 'function restore_trash_item' "$ROOT/app/src/trash.php" || {
  echo "Safe Trash and restore functions are missing." >&2; exit 1;
}
grep -q "elseif (\$kind === 'file')" "$ROOT/app/public/index.php" && grep -q 'function move_model_file' "$ROOT/app/src/categories.php" || {
  echo "Individual file drag-and-drop moves are missing." >&2; exit 1;
}
grep -q 'function scan_status_badge' "$ROOT/app/public/index.php" && grep -q "'scan' => 'Scan details'" "$ROOT/app/public/index.php" || {
  echo "Clickable scan status details are missing." >&2; exit 1;
}
for tab in general libraries storage models-uploads file-manager viewer-previews printers filament package-manager users-permissions authentication notifications backups-restore monitoring-health logs-audit integrations advanced; do
  grep -q "'$tab'" "$ROOT/app/public/index.php" || { echo "Settings tab is missing: $tab" >&2; exit 1; }
done

grep -q 'UPDATE model_files mf SET missing_at = COALESCE(mf.missing_at, NOW()) FROM models m' "$ROOT/app/bin/scan-library.php" || {
  echo "Scanner qualified missing_at reconciliation is missing." >&2; exit 1;
}
grep -q "'browser' => 'File Manager'" "$ROOT/app/public/index.php" || {
  echo "File Manager page title is missing." >&2; exit 1;
}
grep -q 'data-drop-category-path' "$ROOT/app/public/index.php" || {
  echo "File Manager drag-and-drop destinations are missing." >&2; exit 1;
}
grep -q 'file-manager-commandbar' "$ROOT/app/public/index.php" && grep -q 'file-address-bar' "$ROOT/app/public/index.php" || {
  echo "Desktop File Manager command bar and address bar are missing." >&2; exit 1;
}
for view in details grid compact; do
  grep -q "'$view'" "$ROOT/app/public/index.php" || { echo "File Manager view is missing: $view" >&2; exit 1; }
done
grep -q 'data-browser-select' "$ROOT/app/public/index.php" && grep -q 'data-selection-count' "$ROOT/app/public/index.php" || {
  echo "File Manager multi-selection controls are missing." >&2; exit 1;
}
grep -q "bulk_browser_action" "$ROOT/app/public/index.php" && grep -q 'data-confirm-bulk-move' "$ROOT/app/public/assets/app.js" || {
  echo "File Manager bulk move and Trash workflows are missing." >&2; exit 1;
}
grep -q 'filesystem_display_metadata' "$ROOT/app/public/index.php" && grep -q "browser_sort_link('Owner'" "$ROOT/app/public/index.php" && grep -q "browser_sort_link('Mode'" "$ROOT/app/public/index.php" || {
  echo "Filesystem Owner and Mode columns are missing." >&2; exit 1;
}
if grep -Rqi 'bookmark' "$ROOT/app/public" "$ROOT/app/src"; then
  echo "The retired File Manager bookmark feature is still present." >&2; exit 1;
fi
grep -q "file_manager.default_sort" "$ROOT/app/database/migrations/007_desktop_file_manager.sql" && grep -q '"details"' "$ROOT/app/database/migrations/007_desktop_file_manager.sql" || {
  echo "Desktop File Manager settings migration is incomplete." >&2; exit 1;
}
grep -q 'save_submitted_settings($allowed, $_POST)' "$ROOT/app/public/index.php" && grep -q 'if (!array_key_exists($field, $post)) continue;' "$ROOT/app/src/settings.php" || {
  echo "Settings Boolean isolation regression fix is missing." >&2; exit 1;
}

grep -q "'file' => 'File preview and properties'" "$ROOT/app/public/index.php" && grep -q 'data-file-inspector' "$ROOT/app/public/index.php" || {
  echo "File preview and properties integration is missing." >&2; exit 1;
}
grep -q 'data-item-link' "$ROOT/app/public/index.php" && grep -q "dblclick" "$ROOT/app/public/assets/app.js" || {
  echo "Single-click preview and double-click behavior is missing." >&2; exit 1;
}
grep -q "item_double_click_url.*page=model" "$ROOT/app/public/index.php" || {
  echo "Model folders do not double-click into full properties." >&2; exit 1;
}
grep -q '\$openModelId = 0;' "$ROOT/app/public/index.php" && grep -q '\$openModel = null;' "$ROOT/app/public/index.php" || {
  echo "Model folders can still open as a nested File Manager level." >&2; exit 1;
}
if grep -q 'data-inspector-open' "$ROOT/app/public/index.php" "$ROOT/app/public/assets/app.js"; then
  echo "The retired File Manager Open button is still present." >&2; exit 1;
fi
grep -q "if (\$kind === 'category'.*item_open_url" "$ROOT/app/public/index.php" || {
  echo "Category-only Open context behavior is missing." >&2; exit 1;
}
grep -q "elseif (\$kind === 'file'" "$ROOT/app/public/index.php" && grep -q 'Preview</a>' "$ROOT/app/public/index.php" || {
  echo "Individual file Preview context behavior is missing." >&2; exit 1;
}
grep -q 'item.dataset.itemDoubleClickUrl' "$ROOT/app/public/assets/app.js" || {
  echo "File Manager does not use the item-specific double-click destination." >&2; exit 1;
}
grep -q 'data-toolbar-cut' "$ROOT/app/public/index.php" && grep -q 'data-toolbar-copy' "$ROOT/app/public/index.php" && grep -q 'data-toolbar-paste' "$ROOT/app/public/index.php" || {
  echo "File Manager clipboard controls are missing." >&2; exit 1;
}
grep -q "operation === 'copy'" "$ROOT/app/public/index.php" && grep -q 'function copy_model_folder' "$ROOT/app/src/categories.php" && grep -q 'function copy_model_file' "$ROOT/app/src/categories.php" || {
  echo "File Manager copy support is incomplete." >&2; exit 1;
}
grep -q 'rename_browser_item' "$ROOT/app/public/index.php" && grep -q 'function rename_model_file' "$ROOT/app/src/categories.php" || {
  echo "File Manager rename support is incomplete." >&2; exit 1;
}
grep -q 'data-pane-resizer' "$ROOT/app/public/index.php" && grep -q 'printpilot.fileManager.layout.v1' "$ROOT/app/public/assets/app.js" || {
  echo "Resizable persistent File Manager panes are missing." >&2; exit 1;
}
grep -q "event.key === 'F2'" "$ROOT/app/public/assets/app.js" && grep -q "event.key === 'Delete'" "$ROOT/app/public/assets/app.js" || {
  echo "Desktop File Manager keyboard shortcuts are missing." >&2; exit 1;
}
grep -q "file_manager.preview_pane_default" "$ROOT/app/database/migrations/008_true_file_manager.sql" || {
  echo "True File Manager settings migration is incomplete." >&2; exit 1;
}

grep -q 'function threemf_parse_resource' "$ROOT/app/src/geometry.php" && grep -q 'function threemf_emit_object_triangles' "$ROOT/app/src/geometry.php" || {
  echo "Multipart 3MF component/resource parsing is missing." >&2; exit 1;
}
grep -q 'extract_3mf_embedded_thumbnail' "$ROOT/app/src/geometry.php" || {
  echo "Embedded 3MF thumbnail fallback is missing." >&2; exit 1;
}
grep -q "item_thumbnail_url" "$ROOT/app/public/index.php" && grep -q "Interactive 3D model" "$ROOT/app/public/index.php" || {
  echo "Model folders do not prefer the interactive 3D preview." >&2; exit 1;
}
grep -q 'data-preview-source="3d"' "$ROOT/app/public/index.php" && grep -q 'data-preview-switcher' "$ROOT/app/public/assets/app.js" || {
  echo "3D and thumbnail preview source switching is missing." >&2; exit 1;
}
grep -q "generated_preview_status IN ('failed', 'unsupported')" "$ROOT/app/database/migrations/009_multipart_3mf_previews.sql" || {
  echo "Failed 3MF preview reprocessing migration is missing." >&2; exit 1;
}


grep -q 'function image_vector_create_preview' "$ROOT/app/src/image_vector.php" && grep -q 'function image_vector_generate_svg' "$ROOT/app/src/image_vector.php" && grep -q 'function image_vector_combine_layers' "$ROOT/app/src/image_vector.php" || {
  echo "Image to SVG conversion workflow is incomplete." >&2; exit 1;
}
grep -q 'preview_image_vectorization' "$ROOT/app/public/index.php" && grep -q 'save_image_vectorization' "$ROOT/app/public/index.php" && grep -q 'data-image-vector-dialog' "$ROOT/app/public/index.php" && grep -q 'image-vector-preview.php' "$ROOT/app/public/index.php" || {
  echo "Image to SVG File Manager integration is incomplete." >&2; exit 1;
}
grep -q 'imagemagick potrace' "$ROOT/install.sh" || {
  echo "Image tracing operating-system dependencies are missing." >&2; exit 1;
}
grep -Fq "return ['jpg', 'jpeg', 'png', 'bmp', 'webp', 'gif'];" "$ROOT/app/src/models.php" || {
  echo "BMP and raster preview support is incomplete." >&2; exit 1;
}
grep -q 'ImageMagick and Potrace' "$ROOT/app/public/index.php" || {
  echo "Image conversion provenance is missing." >&2; exit 1;
}

if command -v php >/dev/null 2>&1; then
php -r '
require $argv[1] . "/app/src/models.php";
require $argv[1] . "/app/src/categories.php";
if (normalize_library_relative_path("/Automotive/Ford/") !== "Automotive/Ford") exit(1);
if (relative_parent_path("Automotive/Ford") !== "Automotive") exit(2);
if (relative_basename("Automotive/Ford") !== "Ford") exit(3);
try { normalize_library_relative_path("../outside"); exit(4); } catch (InvalidArgumentException $e) {}
if (!path_is_same_or_descendant("Automotive/Ford", "Automotive")) exit(5);
' "$ROOT"
fi


grep -q "function geometry_pipeline_version" "$ROOT/app/src/geometry.php" && grep -q "duplicate_triangle_count" "$ROOT/app/src/geometry.php" || {
  echo "Versioned geometry validation pipeline is missing." >&2; exit 1;
}
grep -q "const chunkSize = 65535" "$ROOT/app/public/assets/app.js" && grep -q "getFloat32(geometryOffset + index \* 4, true)" "$ROOT/app/public/assets/app.js" || {
  echo "High-vertex-count browser geometry safeguards are missing." >&2; exit 1;
}
grep -q "item.dataset.itemDoubleClickUrl" "$ROOT/app/public/assets/app.js" && grep -q 'persistNavigationState' "$ROOT/app/public/assets/app.js" || {
  echo "Individual file double-click properties navigation and return-state preservation are missing." >&2; exit 1;
}
grep -q "folder-pane-restore" "$ROOT/app/public/index.php" || {
  echo "Always-visible File Manager sidebar toggle is missing." >&2; exit 1;
}
if grep -q 'name="current_password"' "$ROOT/app/public/index.php"; then
  echo "Package Manager still requires password re-entry." >&2; exit 1;
fi
grep -q "metadata === '' ? '{}' : \$metadata" "$ROOT/app/bin/package-status.php" || {
  echo "Package Manager empty JSON metadata repair is missing." >&2; exit 1;
}



grep -q 'data-folder-tree-toggle' "$ROOT/app/src/categories.php" && grep -q 'printpilot.fileManager.tree.v2' "$ROOT/app/public/assets/app.js" || {
  echo "Independent File Manager folder-tree expand/collapse controls are missing." >&2; exit 1;
}
grep -q 'data-current-folder-drop-overlay' "$ROOT/app/public/index.php" && grep -q 'collectDroppedFiles' "$ROOT/app/public/assets/app.js" && grep -q "printpilot:upload-items" "$ROOT/app/public/assets/app.js" || {
  echo "Automatic current-folder drag-and-drop upload integration is missing." >&2; exit 1;
}
grep -q "isExternalFileDrag" "$ROOT/app/public/assets/app.js" && grep -q "dropEffect = 'copy'" "$ROOT/app/public/assets/app.js" || {
  echo "External uploads are not separated from internal File Manager move drags." >&2; exit 1;
}
grep -q 'name="conflict_mode"' "$ROOT/app/public/index.php" && grep -q "\['rename', 'cancel'\]" "$ROOT/app/public/index.php" || {
  echo "Dropped model-folder conflict handling is missing." >&2; exit 1;
}
grep -q 'data-upload-cancel' "$ROOT/app/public/index.php" || {
  echo "Current-folder upload cancellation control is missing." >&2; exit 1;
}

# PrintPilot 0.11.4 direct uploads, multi-file completion, tree moves, and return navigation.
grep -q 'function wait_for_uploaded_files_index' "$ROOT/app/public/index.php" && \
{ grep -q 'wait_for_uploaded_files_index($libraryId, $uploadedPaths' "$ROOT/app/public/index.php" || grep -q 'index_library_file_now($library' "$ROOT/app/public/index.php"; } || {
  echo "Complete multi-file indexing or immediate indexing is missing." >&2; exit 1;
}
grep -q "'uploaded_paths' => \$uploadedPaths" "$ROOT/app/public/index.php" && \
grep -q "payload.uploaded_paths" "$ROOT/app/public/assets/app.js" || {
  echo "Multi-file upload result reporting is incomplete." >&2; exit 1;
}
grep -q "code' => 'upload_conflict'" "$ROOT/app/public/index.php" && \
grep -q "printpilotChooseConflictMode" "$ROOT/app/public/assets/app.js" || {
  echo "Duplicate-only upload prompting is missing." >&2; exit 1;
}
grep -q 'detail: { items: droppedItems, autoSubmit: true, silent: true }' "$ROOT/app/public/assets/app.js" || {
  echo "Prompt-free current-folder drag upload is missing." >&2; exit 1;
}
if grep -A8 -B4 "printpilot:upload-items" "$ROOT/app/public/assets/app.js" | grep -q 'browserUploadDialog.showModal'; then
  echo "External File Manager drops still open an upload confirmation dialog." >&2; exit 1
fi
grep -q 'move_standalone_file' "$ROOT/app/src/categories.php" && \
grep -q 'submitInternalMove' "$ROOT/app/public/assets/app.js" && \
grep -q 'data-drag-path' "$ROOT/app/src/categories.php" || {
  echo "Sidebar file/folder move support is incomplete." >&2; exit 1;
}
grep -q 'invalidCategoryDrop' "$ROOT/app/public/assets/app.js" && \
grep -q 'data-folder-tree-node.*draggable="true"' "$ROOT/app/src/categories.php" || {
  echo "Folder-tree reorganization safeguards are missing." >&2; exit 1;
}
grep -q 'undo_browser_move' "$ROOT/app/public/index.php" && \
grep -q "actionLabel: 'Undo'" "$ROOT/app/public/assets/app.js" || {
  echo "Move undo support is missing." >&2; exit 1;
}
grep -q 'data-return-to-file-manager' "$ROOT/app/public/index.php" && \
grep -q 'safe_browser_return_url' "$ROOT/app/public/index.php" && \
grep -q "event.key === 'Escape'" "$ROOT/app/public/assets/app.js" || {
  echo "Properties return navigation is incomplete." >&2; exit 1;
}
if grep -q 'id="browser-move-dialog"' "$ROOT/app/public/index.php"; then
  echo "Routine drag moves still use a confirmation dialog." >&2; exit 1
fi

# The retired product name may exist only in upgrade compatibility code outside active user-facing runtime files.
if grep -RniE 'Printory|printory|PRINTORY' \
    "$ROOT/app/public" "$ROOT/app/src" "$ROOT/app/apache" "$ROOT/app/systemd" "$ROOT/app/logrotate" \
    --exclude='*.sql'; then
  echo "Retired product branding remains in a user-facing or active runtime file." >&2
  exit 1
fi

if grep -RniE 'precisionresource|american heat treat|AHTFS|PR-Canada' "$ROOT" --exclude='MANIFEST.sha256' --exclude='validate-package.sh'; then
  echo "Customer-specific content was found." >&2; exit 1
fi

if find "$ROOT" -type d -name '__pycache__' -o -type f \( -name '*.pyc' -o -name '*.pyo' \) | grep -q .; then
  echo "Python cache artifacts were found." >&2; exit 1
fi
if find "$ROOT" -type l | grep -q .; then
  echo "Symlinks are not permitted inside a PrintPilot package." >&2; exit 1
fi
if [[ -f "$ROOT/MANIFEST.sha256" ]]; then
  (cd "$ROOT" && sha256sum --check --quiet MANIFEST.sha256)
fi



grep -q 'repair_managed_library_storage' "$ROOT/install.sh" && grep -q 'verify_www_data_directory_create' "$ROOT/install.sh" || {
  echo "Managed-library self-healing installer repair is missing." >&2; exit 1;
}
grep -q "action === 'rename_library'" "$ROOT/app/public/index.php" && grep -q 'Rename library' "$ROOT/app/public/index.php" || {
  echo "Library rename workflow is missing." >&2; exit 1;
}
grep -q "action === 'update_library_scan'" "$ROOT/app/public/index.php" && grep -q 'Scan schedule' "$ROOT/app/public/index.php" || {
  echo "Per-library scan scheduling controls are missing." >&2; exit 1;
}
grep -q 'library_next_scan_label' "$ROOT/app/public/index.php" || {
  echo "Next library scan status is missing." >&2; exit 1;
}
if grep -q '<summary aria-label="Actions for .*•••' "$ROOT/app/public/index.php"; then
  echo "Redundant File Manager three-dot buttons remain visible." >&2; exit 1;
fi


grep -q 'apply-upload-limits' "$ROOT/app/bin/printpilot-package-worker" && grep -q 'apply_upload_limits' "$ROOT/app/bin/printpilot-package-helper" || {
  echo "Upload-limit root-worker action is missing." >&2; exit 1;
}
grep -q 'php.upload_max_filesize_mb' "$ROOT/app/public/index.php" && grep -q 'Effective server values' "$ROOT/app/public/index.php" || {
  echo "Upload Limits Settings UI is missing." >&2; exit 1;
}
grep -q 'function sanitize_upload_filename' "$ROOT/app/src/files.php" && grep -q "require_once __DIR__ . '/files.php'" "$ROOT/app/src/bootstrap.php" || {
  echo "Shared upload filename sanitizer is missing from bootstrap." >&2; exit 1;
}
grep -q 'Content-Range:' "$ROOT/app/public/file.php" && grep -q "Accept-Ranges: bytes" "$ROOT/app/public/file.php" && grep -q "application/pdf" "$ROOT/app/public/file.php" || {
  echo "Authenticated PDF byte-range delivery is incomplete." >&2; exit 1;
}
grep -q 'pdf-viewer-shell' "$ROOT/app/public/index.php" && grep -q 'data-pdf-fullscreen' "$ROOT/app/public/assets/app.js" || {
  echo "PDF preview and full-screen viewer integration is missing." >&2; exit 1;
}
if grep -n 'pdf-reader' "$ROOT/app/public/index.php" | grep -q 'sandbox'; then
  echo "PDF iframe is incorrectly sandboxed." >&2; exit 1;
fi
grep -q "find \"\$TMP_RELEASE\" -type f -name '\*.php'" "$ROOT/install.sh" || {
  echo "Pre-activation PHP syntax validation is missing." >&2; exit 1;
}
grep -q 'poppler-utils' "$ROOT/install.sh" || {
  echo "PDF metadata dependency is missing from the installer." >&2; exit 1;
}

echo "Static package validation passed."


grep -q 'data-toggle-app-sidebar' "$ROOT/app/public/index.php" && grep -q 'app-sidebar-collapsed' "$ROOT/app/public/assets/app.css" || {
  echo "Global application sidebar collapse controls are missing." >&2; exit 1;
}
grep -q 'data-tree-expand-all' "$ROOT/app/public/index.php" && grep -q 'data-tree-collapse-all' "$ROOT/app/public/index.php" || {
  echo "Folder-tree Expand All and Collapse All controls are missing." >&2; exit 1;
}
grep -q 'printpilot.fileManager.layout.v2' "$ROOT/app/public/assets/app.js" && grep -q 'data-reset-file-manager-layout' "$ROOT/app/public/index.php" || {
  echo "Safe File Manager layout recovery is missing." >&2; exit 1;
}
grep -q 'refreshCurrentFolder' "$ROOT/app/public/assets/app.js" && \
grep -q 'uploaded_paths' "$ROOT/app/public/assets/app.js" && \
grep -q 'highlightPaths' "$ROOT/app/public/assets/app.js" || {
  echo "Automatic current-folder refresh after upload is missing." >&2; exit 1;
}

grep -q 'const positionContextMenu' "$ROOT/app/public/assets/app.js" && \
grep -q 'window.innerWidth - rect.width - margin' "$ROOT/app/public/assets/app.js" && \
grep -q 'window.innerHeight - rect.height - margin' "$ROOT/app/public/assets/app.js" || {
  echo "Viewport-aware File Manager context-menu placement is missing." >&2; exit 1;
}
grep -q 'context-menu-delete-form' "$ROOT/app/public/index.php" && \
grep -q 'class="context-properties"' "$ROOT/app/public/index.php" || {
  echo "Context-menu Delete and bottom Properties actions are missing." >&2; exit 1;
}
if command -v php >/dev/null 2>&1; then
php -r '
$text=file_get_contents($argv[1]);
$delete=strpos($text, "context-menu-delete-form");
$properties=strpos($text, "class=\"context-properties\"");
if ($delete === false || $properties === false || $properties < $delete) exit(1);
' "$ROOT/app/public/index.php" || {
  echo "Properties is not ordered after Delete in File Manager context menus." >&2; exit 1;
}
fi
grep -q 'class="viewer-stage"' "$ROOT/app/public/index.php" && \
grep -q 'data-viewer-fit' "$ROOT/app/public/index.php" && \
grep -q 'fitToView(markAsUserAction' "$ROOT/app/public/assets/app.js" || {
  echo "Centered viewer stage and Fit to view controls are missing." >&2; exit 1;
}
grep -q '^\.viewer-controls {' "$ROOT/app/public/assets/app.css" && grep -q 'position: static;' "$ROOT/app/public/assets/app.css" || {
  echo "3D viewer controls are not positioned below the canvas." >&2; exit 1;
}

grep -q 'context-menu-portal' "$ROOT/app/public/assets/app.js" && \
grep -q 'document.body.append(panel)' "$ROOT/app/public/assets/app.js" && \
grep -q 'positionContextMenu(menu, event.clientX, event.clientY)' "$ROOT/app/public/assets/app.js" || {
  echo "Viewport-portaled context-menu positioning is missing." >&2; exit 1;
}
grep -q 'function wait_for_uploaded_model_index' "$ROOT/app/public/index.php" && \
grep -q "'indexed' => \$indexed" "$ROOT/app/public/index.php" || {
  echo "Reliable post-upload indexing wait is missing." >&2; exit 1;
}
if grep -q 'queue-file-progress' "$ROOT/app/public/assets/app.js"; then
  echo "Duplicate per-file upload progress bars remain in the upload controller." >&2; exit 1
fi
grep -q 'scheduleAutomaticPackageUpload' "$ROOT/app/public/assets/app.js" && \
grep -q "kind === 'package'" "$ROOT/app/public/assets/app.js" || {
  echo "Automatic Package Manager upload and validation is missing." >&2; exit 1;
}
if grep -q 'Upload and validate\|Cancel upload' "$ROOT/app/public/index.php"; then
  echo "Retired Package Manager upload buttons remain in the UI." >&2; exit 1
fi
grep -q 'upload-inline-cancel' "$ROOT/app/public/index.php" && \
grep -q 'Package selected. Upload is starting' "$ROOT/app/public/assets/app.js" || {
  echo "Inline active-transfer cancellation or automatic package status is missing." >&2; exit 1;
}


# PrintPilot 0.11 authentication, user management, standalone-file, and PDF workflows.
grep -q 'function generate_mfa_secret' "$ROOT/app/src/security.php" && \
grep -q 'function verify_totp' "$ROOT/app/src/security.php" && \
grep -q 'function mfa_qr_svg' "$ROOT/app/src/security.php" || {
  echo "Microsoft Authenticator compatible TOTP support is missing." >&2; exit 1;
}
grep -q 'authentication.login_required' "$ROOT/app/database/migrations/011_users_mfa_and_standalone_files.sql" && \
grep -q 'mfa_recovery_codes' "$ROOT/app/database/migrations/011_users_mfa_and_standalone_files.sql" || {
  echo "User authentication and MFA migration is incomplete." >&2; exit 1;
}
for action in create_user update_user toggle_user delete_user reset_user_password reset_user_mfa begin_mfa_enrollment confirm_mfa_enrollment disable_own_mfa; do
  grep -q "action === '$action'" "$ROOT/app/public/index.php" || { echo "User or MFA action is missing: $action" >&2; exit 1; }
done
grep -q 'Require users to sign in' "$ROOT/app/public/index.php" && \
grep -q 'everyone who can reach PrintPilot receives full administrator access' "$ROOT/app/public/index.php" && \
grep -q 'MFA policy' "$ROOT/app/public/index.php" || {
  echo "Authentication settings UI is incomplete." >&2; exit 1;
}
grep -q "modelKey = '@file/'" "$ROOT/app/bin/scan-library.php" && \
grep -Fq 'str_starts_with($modelKey, '"'@file/'"')' "$ROOT/app/bin/scan-library.php" || {
  echo "Standalone File Manager file indexing is missing." >&2; exit 1;
}
grep -q "if (\$action === 'upload_files')" "$ROOT/app/public/index.php" && \
grep -q 'Standalone PDFs and documents stay as files' "$ROOT/app/public/index.php" || {
  echo "Standalone File Manager upload workflow is missing." >&2; exit 1;
}
grep -q "extension === 'pdf'" "$ROOT/app/public/index.php" && \
grep -q 'view=FitH' "$ROOT/app/public/index.php" && \
! grep -q "Content-Security-Policy: sandbox.*pdf" "$ROOT/app/public/file.php" || {
  echo "Embedded PDF reader support is incomplete." >&2; exit 1;
}
grep -q "renameForm = renameDialog?.querySelector('form')" "$ROOT/app/public/assets/app.js" && \
grep -q "action === 'rename_browser_item'" "$ROOT/app/public/index.php" || {
  echo "AJAX File Manager rename repair is missing." >&2; exit 1;
}
grep -q 'qrencode' "$ROOT/install.sh" || {
  echo "QR-code enrollment dependency is missing from the installer." >&2; exit 1;
}


grep -q 'app-layout.app-sidebar-collapsed > .main' "$ROOT/app/public/assets/app.css" || {
  echo "Collapsed global navigation does not expand the main content area." >&2; exit 1;
}
grep -q 'inspector-pane-restore' "$ROOT/app/public/index.php" && grep -q 'data-toggle-inspector' "$ROOT/app/public/index.php" || {
  echo "The permanent Preview and Properties restore control is missing." >&2; exit 1;
}
grep -q 'ui-recovery.js?v=' "$ROOT/app/public/index.php" || {
  echo "The independent UI recovery bootstrap is not loaded." >&2; exit 1;
}
grep -q 'printpilotAppShellReady' "$ROOT/app/public/assets/app.js" && grep -q 'printpilotFileManagerReady' "$ROOT/app/public/assets/app.js" || {
  echo "Primary UI initialization readiness markers are missing." >&2; exit 1;
}
grep -q 'initializeFileManagerRecovery' "$ROOT/app/public/assets/ui-recovery.js" && grep -q 'data-reset-file-manager-layout' "$ROOT/app/public/assets/ui-recovery.js" || {
  echo "File Manager toolbar and layout recovery is incomplete." >&2; exit 1;
}
grep -q 'file-manager-commandbar.*z-index' "$ROOT/app/public/assets/app.css" || true


# PrintPilot 0.11.5 immediate indexing, pending receipts, background folder menu,
# and multi-selection drag moves.
grep -q 'function index_library_file_now' "$ROOT/app/src/files.php" && \
grep -q 'function reconcile_library_folder_now' "$ROOT/app/src/files.php" || {
  echo "Immediate upload indexing and current-folder reconciliation are missing." >&2; exit 1;
}
grep -q 'CREATE TABLE IF NOT EXISTS upload_receipts' "$ROOT/app/database/migrations/013_upload_receipts_and_reconciliation.sql" && \
grep -q "status IN ('stored', 'pending')" "$ROOT/app/bin/scan-library.php" || {
  echo "Pending upload receipt reconciliation is missing." >&2; exit 1;
}
grep -q "index_library_file_now(\$library" "$ROOT/app/public/index.php" && \
grep -q "'pending_paths' => \$pendingPaths" "$ROOT/app/public/index.php" || {
  echo "Upload completion does not index files immediately or report pending indexing." >&2; exit 1;
}
grep -q 'rescan_current_folder' "$ROOT/app/public/index.php" && \
grep -q 'data-background-new-folder' "$ROOT/app/public/index.php" && \
grep -q 'data-background-context-actions' "$ROOT/app/public/assets/app.js" || {
  echo "Current-folder rescan or blank-area context menu is missing." >&2; exit 1;
}
grep -q 'draggedItems.length > 1' "$ROOT/app/public/assets/app.js" && \
grep -q 'selected_items.*JSON.stringify' "$ROOT/app/public/assets/app.js" || {
  echo "Multi-selection drag move support is missing." >&2; exit 1;
}
grep -q 'data-max-file-bytes' "$ROOT/app/public/index.php" && \
grep -q 'data-max-batch-bytes' "$ROOT/app/public/index.php" && \
grep -q 'combined upload batch' "$ROOT/app/public/index.php" || {
  echo "Per-file and combined upload limit reporting is incomplete." >&2; exit 1;
}


# PrintPilot 0.11.6 safe SVG preview and SVG-to-STL conversion.
grep -q "if (\$extension === 'svg')" "$ROOT/app/public/index.php" && \
grep -q 'svg-preview.php?id=' "$ROOT/app/public/index.php" && \
grep -q 'data-svg-viewer' "$ROOT/app/public/index.php" && \
grep -q 'setupSvgViewer' "$ROOT/app/public/assets/app.js" || {
  echo "Safe SVG preview integration is missing." >&2; exit 1;
}
grep -q "Content-Security-Policy: default-src 'none'" "$ROOT/app/public/svg-preview.php" && \
grep -q 'svg_sanitized_markup' "$ROOT/app/public/svg-preview.php" && \
grep -q 'sandbox' "$ROOT/app/public/svg-preview.php" || {
  echo "SVG preview sandboxing and sanitization are incomplete." >&2; exit 1;
}
for action in preview_svg_conversion save_svg_conversion cancel_svg_conversion; do
  grep -q "action === '$action'" "$ROOT/app/public/index.php" || { echo "SVG conversion action is missing: $action" >&2; exit 1; }
done
grep -q 'function svg_create_conversion_preview' "$ROOT/app/src/svg.php" && \
grep -q 'function svg_run_openscad' "$ROOT/app/src/svg.php" && \
grep -q 'function svg_filter_selected_elements' "$ROOT/app/src/svg.php" && \
grep -q 'Convert SVG to STL' "$ROOT/app/public/index.php" || {
  echo "SVG-to-STL conversion workflow is incomplete." >&2; exit 1;
}
grep -q 'openscad' "$ROOT/install.sh" && \
grep -q 'svg-conversions' "$ROOT/install.sh" || {
  echo "OpenSCAD or SVG conversion workspace dependency repair is missing." >&2; exit 1;
}
grep -q 'conversion_metadata JSONB' "$ROOT/app/database/migrations/014_svg_preview_and_conversion.sql" && \
grep -q 'source_file_id BIGINT' "$ROOT/app/database/migrations/014_svg_preview_and_conversion.sql" || {
  echo "SVG conversion provenance migration is incomplete." >&2; exit 1;
}
if grep -q "extension === 'svg'.*inlineAllowed" "$ROOT/app/public/file.php"; then
  echo "Raw SVG files are incorrectly allowed through the unsanitized inline endpoint." >&2; exit 1;
fi

# PrintPilot 0.11.8 hardened managed-storage and conversion-indexing regressions.
grep -q '@mkdir($base, 0770, true)' "$ROOT/app/public/index.php" && \
grep -q '@mkdir($probe, 0770, false)' "$ROOT/app/public/index.php" && \
grep -q '@mkdir($candidate, 0770, false)' "$ROOT/app/public/index.php" || {
  echo "Managed-library runtime mkdir calls are not RestrictSUIDSGID-safe." >&2; exit 1;
}
if grep -qE '@mkdir\([^\n]*0?2[0-7]{3}' "$ROOT/app/public/index.php"; then
  echo "Runtime PHP still requests a setgid directory mode." >&2; exit 1
fi
grep -q 'repair_managed_library_storage' "$ROOT/install.sh" && \
grep -q 'repair_directory "$directory" www-data www-data 2770' "$ROOT/install.sh" && \
grep -q 'verify_www_data_directory_create' "$ROOT/install.sh" || {
  echo "Root-installer managed-storage setgid/ACL repair or write test is missing." >&2; exit 1;
}
[[ "$(grep -Fc "\$indexLibrary = library_by_id((int) \$sourceFile['library_id'], true);" "$ROOT/app/public/index.php")" -eq 3 ]] || {
  echo "Generated-file conversion saves do not resolve the real library record for every workflow." >&2; exit 1;
}
if grep -Fq 'index_library_file_now($sourceFile, $relativePath)' "$ROOT/app/public/index.php"; then
  echo "A conversion save still passes a model_files row as a library record." >&2; exit 1
fi


# PrintPilot 0.11.9 mesh metadata and mobile filament identity workflows.
grep -q 'CREATE TABLE IF NOT EXISTS model_file_metadata' "$ROOT/app/database/migrations/016_model_file_metadata.sql" || {
  echo "STL/3MF metadata migration is missing." >&2; exit 1;
}
grep -q 'tag_token UUID' "$ROOT/app/database/migrations/017_filament_tags_and_labels.sql" && \
grep -q "tag_kind IN ('nfc','qr')" "$ROOT/app/database/migrations/017_filament_tags_and_labels.sql" || {
  echo "Filament NFC/QR identity schema is missing." >&2; exit 1;
}
grep -q "update_file_metadata" "$ROOT/app/public/index.php" && \
grep -q "Print QR information tag" "$ROOT/app/public/index.php" || {
  echo "Mesh metadata or informational QR label UI is missing." >&2; exit 1;
}
grep -q "NDEFReader" "$ROOT/app/public/assets/app.js" && grep -q "BarcodeDetector" "$ROOT/app/public/assets/app.js" || {
  echo "Mobile NFC/QR scanning support is missing." >&2; exit 1;
}
if grep -q "'jobs' => \['Print jobs'" "$ROOT/app/public/index.php"; then
  echo "Print Jobs is still present in the main navigation." >&2; exit 1;
fi
if grep -q "'print-jobs' => 'Print Jobs'" "$ROOT/app/public/index.php"; then
  echo "Print Jobs is still present in Settings tabs." >&2; exit 1;
fi

# PrintPilot 0.11.11 filament list, tare calculator, presets, and source-link regressions.
grep -q 'measured_total_weight_g' "$ROOT/app/database/migrations/019_filament_measured_total_weight.sql" || {
  echo "Measured total spool weight migration is missing." >&2; exit 1;
}
grep -q 'resolve_filament_weight_inputs' "$ROOT/app/public/index.php" && grep -q 'Remaining spool weight (g)' "$ROOT/app/public/index.php" || {
  echo "Measured spool weight server/UI integration is missing." >&2; exit 1;
}
grep -q 'const calculated = measured - empty;' "$ROOT/app/public/assets/app.js" || {
  echo "Client-side tare subtraction is missing." >&2; exit 1;
}

grep -q 'CREATE TABLE IF NOT EXISTS filament_empty_spool_presets' "$ROOT/app/database/migrations/018_empty_spool_presets.sql" && \
grep -q 'weight_g NUMERIC' "$ROOT/app/database/migrations/018_empty_spool_presets.sql" || {
  echo "Empty spool/tare preset migration is incomplete." >&2; exit 1;
}
grep -q 'class="filament-list-table"' "$ROOT/app/public/index.php" && \
grep -q 'data-new-spool-dialog' "$ROOT/app/public/index.php" && \
grep -q 'spool-count-summary' "$ROOT/app/public/index.php" || {
  echo "Filament list, spool count, or modal New Spool UI is missing." >&2; exit 1;
}
if grep -q 'class="spool-grid"' "$ROOT/app/public/index.php"; then
  echo "Filament Management still uses spool cards." >&2; exit 1;
fi
grep -q 'data-empty-spool-preset' "$ROOT/app/public/index.php" && \
grep -q 'add_empty_spool_preset' "$ROOT/app/public/index.php" && \
grep -q 'delete_empty_spool_preset' "$ROOT/app/public/index.php" || {
  echo "Empty spool preset management is incomplete." >&2; exit 1;
}
grep -q 'validated_optional_http_url' "$ROOT/app/public/index.php" && \
grep -q 'rel="noopener noreferrer">Visit</a>' "$ROOT/app/public/index.php" || {
  echo "Validated STL/3MF Source URL Visit action is missing." >&2; exit 1;
}

# Layerling .LYL integration
grep -q "'lyl'" "$ROOT/app/src/models.php" && \
grep -q "application/x-layerling-design" "$ROOT/app/src/models.php" && \
grep -q "layerling-preview.php" "$ROOT/app/public/index.php" && \
grep -q "function layerling_preview_for_path" "$ROOT/app/src/layerling.php" || {
  echo "Layerling .LYL preview integration is missing." >&2; exit 1;
}

grep -q "ORDER BY pu.uploaded_at DESC LIMIT 10" "$ROOT/app/public/index.php" && \
grep -q "array_slice(\$releasePaths, 0, 10)" "$ROOT/app/public/index.php" && \
grep -q 'package-download.php?id=' "$ROOT/app/public/index.php" && \
grep -q "require_permission(\$user, 'manage_packages')" "$ROOT/app/public/package-download.php" || {
  echo "Package history limit or secure package download support is missing." >&2; exit 1;
}

grep -Fq "geometry_write_all(\$handle, 'PPG2')" "$ROOT/app/public/geometry.php" && \
grep -q "function threemf_instanced_scene" "$ROOT/app/src/geometry.php" && \
grep -q "signature === 'PPG2'" "$ROOT/app/public/assets/app.js" && \
grep -q "VIEWER_MAX_INSTANCED_TRIANGLES" "$ROOT/app/public/geometry.php" || {
  echo "Instanced 3MF viewer support is missing." >&2; exit 1;
}
