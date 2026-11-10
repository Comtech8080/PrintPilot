# PrintPilot

## Updates from GitHub (0.12.77 and later)

Install 0.12.77 once using Package Manager's existing upload option. Then open
Package Manager > Update from GitHub. For the private Comtech8080/PrintPilot
repository, save a fine-grained GitHub token limited to this repository with
Contents: Read-only. Leave the token blank on later saves to keep it, or choose
Remove saved token to clear it. The server encrypts it using its APP_KEY.

Choose Check for updates, Download update, then Install package after validation
succeeds. No installation starts automatically. Existing backups, health checks,
and rollback remain in use. Internet access from the server is required. GitHub
connection access in ChatGPT is separate from the application's token.

Updates use published stable releases with printpilot-VERSION.tar.gz and
printpilot-VERSION.tar.gz.sha256 assets, not GitHub's automatic source archives.
Only versions newer than the installed version are offered. A failed download
or checksum check does not modify the installed application.

### Publishing updates

Update VERSION, PACKAGE.json and CHANGELOG.md, commit, then push a matching tag
such as v0.12.78. The GitHub Actions release workflow validates the package and
publishes the installer and checksum. It can also be started manually for the
version on the chosen branch. Existing releases are not overwritten.

For a local build, run bash scripts/build-package.sh (PHP, Node.js and Python 3
are needed for all build checks). The Python builder excludes repository metadata
and workflow files and preserves executable scripts in the installer.

## Earlier installation and feature notes

# PrintPilot 0.12.10

**Settings → Mobile HTTPS** owns the complete setup. Select **Set up or repair Mobile HTTPS** to install Tailscale, start its service, authorize the server, configure HTTPS Serve, verify the address, and repair the connection without SSH commands.

## Installer-managed mobile HTTPS

The cumulative installer now installs Tailscale by default for trusted private HTTPS needed by Android Web Bluetooth. If the server is already signed in to Tailscale, upgrades automatically restore the HTTPS proxy to Apache on `127.0.0.1:80`.

On a fresh server, open **Settings → Mobile HTTPS**, select **Set up or repair Mobile HTTPS**, then use the displayed **Authorize this server** button. After browser approval, returning to PrintPilot resumes setup automatically and displays the trusted `https://...ts.net` URL. No SSH setup commands are required.

Owners and administrators can also manage this under **Settings → Mobile HTTPS**. The page enables or disables managed Tailscale HTTPS, configures the local PrintPilot HTTP port, shows authorization state, and displays the trusted phone URL.

PrintPilot 0.12.4 makes spool math explicit. Enter the full initial and current spool readings from the scale; PrintPilot subtracts the selected empty-spool weight and stores the calculated net filament values. The remaining percentage compares net remaining filament with net initial filament.

## Phomemo M220 phone printing

PrintPilot also includes direct Phomemo M220 label printing from an Android phone while retaining every cumulative feature from 0.11.11.

Open a spool's **QR label options** page in Chrome or Edge on an Android phone over HTTPS. Select an M220 label size, tap **Connect M220**, choose the powered-on printer the first time, and tap **Print label**. Previously authorized M220 devices reconnect without opening the picker again.

Direct printing uses Web Bluetooth and the M220's 203 DPI, 72-byte ESC/POS raster format. Browsers without Web Bluetooth can continue to use **System print**.

## Previous release

PrintPilot 0.11.11 introduced accurate filament weighing and remains included in this cumulative package.

## Highlights

- Adds **Measured total spool weight (g)** to New Spool and Edit Spool.
- Automatically calculates **Remaining filament = measured total spool weight - empty spool weight**.
- Uses the selected Empty Spool Preset or custom tare weight in the calculation.
- Performs the calculation live in the browser and repeats it server-side before saving so the database value cannot depend only on JavaScript.
- Rejects impossible measurements where total spool weight is below the empty spool weight.
- Stores the last measured total weight in PrintPilot and shows it on the spool details page.
- Retains the list-based filament inventory, spool counts, NFC/QR identification, printable QR information tags, purchase details, empty spool presets, and Source URL support from 0.11.10.

## Install through Package Manager

Upload `printpilot-0.12.0.tar.gz`, wait for validation, then select **Install package**.

The cumulative installer already manages the `qrencode` dependency used for printable spool QR codes.

## Command-line fallback

```bash
cd /home/mitchv
rm -rf printpilot-0.12.0
tar -xzf printpilot-0.12.0.tar.gz
cd printpilot-0.12.0

sudo ./install.sh \
  --non-interactive \
  --fqdn printpilot.emmveemusic.com \
  --app-url https://printpilot.emmveemusic.com
```

Web NFC requires a secure HTTPS browser context. QR scanning and printed QR labels remain the cross-platform fallback.

## Validate

```bash
sudo printpilotctl status
sudo printpilotctl health
command -v qrencode
sudo -u www-data php /opt/printpilot/current/tests/test-filament-tags-and-file-metadata.php
```

Expected version: `PrintPilot version: 0.11.11`.
