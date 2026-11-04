(() => {
    'use strict';

    const SERVICE_UUIDS = [0xff00, 0xffe0, 0xae30, '49535343-fe7d-4ae5-8fa9-9fafd205e455', '0000ff00-0000-1000-8000-00805f9b34fb'];
    const WRITE_CHARACTERISTIC = 0xff02;
    const MAX_WIDTH_BYTES = 72;
    const DOTS_PER_MM = 8;
    const CHUNK_SIZE = 128;
    const SAVED_PRINTER_KEY = 'printpilot-phomemo-m220-device';
    const wait = (ms) => new Promise((resolve) => window.setTimeout(resolve, ms));

    const loadSavedPrinter = () => {
        try {
            const saved = JSON.parse(localStorage.getItem(SAVED_PRINTER_KEY) || 'null');
            return saved && typeof saved.id === 'string' ? saved : null;
        } catch (_) {
            return null;
        }
    };

    const savePrinter = (device) => {
        if (!device?.id) return;
        try {
            localStorage.setItem(SAVED_PRINTER_KEY, JSON.stringify({ id: device.id, name: device.name || 'M220' }));
        } catch (_) {
            // Bluetooth permission remains usable even if browser storage is unavailable.
        }
    };

    const isM220Device = (device) => /^(?:M220|Phomemo|Q[0-9A-Z-]+)/i.test(device?.name || '');

    class M220Printer {
        constructor() {
            this.device = null;
            this.characteristic = null;
            this.withResponse = false;
        }

        connected() {
            return Boolean(this.device?.gatt?.connected && this.characteristic);
        }

        async restoreGrantedDevice() {
            if (typeof navigator.bluetooth?.getDevices !== 'function') return null;
            const granted = await navigator.bluetooth.getDevices();
            const saved = loadSavedPrinter();
            this.device = (saved ? granted.find((device) => device.id === saved.id) : null)
                || granted.find(isM220Device)
                || null;
            if (this.device) savePrinter(this.device);
            return this.device;
        }

        async connect(forcePicker = false) {
            if (!navigator.bluetooth) throw new Error('Web Bluetooth is unavailable. Use Chrome or Edge on Android.');
            if (forcePicker && this.device?.gatt?.connected) this.device.gatt.disconnect();
            if (forcePicker) {
                this.device = null;
                this.characteristic = null;
            }
            if (this.connected()) return this.device.name || loadSavedPrinter()?.name || 'M220';

            if (!this.device && !forcePicker) await this.restoreGrantedDevice();
            if (!this.device) {
                this.device = await navigator.bluetooth.requestDevice({
                    // M220-family printers frequently advertise a serial-style name such as
                    // Q218E3CS1350005, so a model-name filter makes valid printers invisible.
                    acceptAllDevices: true,
                    optionalServices: SERVICE_UUIDS,
                });
                savePrinter(this.device);
            }
            this.device.addEventListener('gattserverdisconnected', () => { this.characteristic = null; });
            const server = await this.device.gatt.connect();
            let service = null;
            for (const uuid of SERVICE_UUIDS) {
                try { service = await server.getPrimaryService(uuid); break; } catch (_) { /* try next */ }
            }
            if (!service) throw new Error('The selected device does not expose a supported Phomemo service.');
            this.characteristic = await service.getCharacteristic(WRITE_CHARACTERISTIC);
            this.withResponse = !this.characteristic.properties.writeWithoutResponse && this.characteristic.properties.write;
            savePrinter(this.device);
            return this.device.name || loadSavedPrinter()?.name || 'M220';
        }

        async send(bytes) {
            if (!this.connected()) throw new Error('The M220 is not connected.');
            const data = bytes instanceof Uint8Array ? bytes : new Uint8Array(bytes);
            const buffer = data.buffer.slice(data.byteOffset, data.byteOffset + data.byteLength);
            if (this.withResponse) await this.characteristic.writeValue(buffer);
            else await this.characteristic.writeValueWithoutResponse(buffer);
        }

        async print(raster, copies, density, progress) {
            const heat = [40, 60, 80, 100, 120, 140, 160, 200][Math.max(0, Math.min(7, density - 1))];
            for (let copy = 0; copy < copies; copy += 1) {
                await this.send([0x1b, 0x40]);
                await wait(100);
                await this.send([0x1b, 0x37, 0x07, heat, 0x02]);
                await wait(30);
                await this.send([0x1d, 0x7c, density]);
                await wait(50);
                await this.send([0x1d, 0x76, 0x30, 0x00, raster.widthBytes & 0xff, (raster.widthBytes >> 8) & 0xff, raster.height & 0xff, (raster.height >> 8) & 0xff]);
                for (let offset = 0; offset < raster.data.length; offset += CHUNK_SIZE) {
                    await this.send(raster.data.slice(offset, offset + CHUNK_SIZE));
                    await wait(20);
                    const sentFraction = Math.min(1, (offset + CHUNK_SIZE) / raster.data.length);
                    progress(Math.round(((copy + sentFraction) / copies) * 100));
                }
                await wait(300);
                await this.send([0x1b, 0x4a, 0x20]);
                await wait(800);
            }
            progress(100);
        }
    }

    async function loadImage(url) {
        return new Promise((resolve, reject) => {
            const image = new Image();
            image.onload = () => resolve(image);
            image.onerror = () => reject(new Error('Could not render the spool QR code.'));
            image.src = url;
        });
    }

    async function renderLabel(root) {
        const widthMm = Math.min(72, Math.max(10, Number(root.dataset.labelWidthMm) || 50));
        const height = Math.max(80, Math.min(1200, Math.round((Number(root.dataset.labelHeightMm) || 30) * DOTS_PER_MM)));
        const contentWidth = Math.min(MAX_WIDTH_BYTES * 8, Math.round(widthMm * DOTS_PER_MM));
        // The M220 centers narrow media under its 72 mm printhead. Send a full-width
        // raster and center the selected physical label within that printhead.
        const widthBytes = MAX_WIDTH_BYTES;
        const rasterWidth = widthBytes * 8;
        const left = Math.max(0, Math.floor((rasterWidth - contentWidth) / 2));
        const canvas = document.createElement('canvas');
        canvas.width = rasterWidth;
        canvas.height = height;
        const ctx = canvas.getContext('2d', { willReadFrequently: true });
        ctx.fillStyle = '#fff';
        ctx.fillRect(0, 0, canvas.width, canvas.height);
        const padding = 10;
        // Give the QR code most of the usable label height for more reliable
        // phone scanning while preserving a readable text column beside it.
        const qrSize = Math.min(height - padding * 2, Math.round(contentWidth * 0.58));
        const qr = await loadImage(root.dataset.qrUrl);
        ctx.drawImage(qr, left + padding, Math.round((height - qrSize) / 2), qrSize, qrSize);

        const textLeft = left + qrSize + padding * 2;
        const textWidth = Math.max(40, contentWidth - qrSize - padding * 3);
        const lines = JSON.parse(root.dataset.labelLines || '[]');
        const titleSize = 28;
        const bodySize = 20;
        const titleStep = 36;
        const bodyStep = 25;
        const availableHeight = Math.max(40, height - padding * 2);
        const requiredHeight = lines.length > 0 ? titleStep + Math.max(0, lines.length - 1) * bodyStep : bodyStep;
        const scale = Math.min(1.5, availableHeight / requiredHeight);
        const fontScale = Math.min(1.2, scale);
        let y = padding + Math.round(titleSize * fontScale);
        lines.forEach((line, index) => {
            const title = index === 0;
            let fontSize = Math.max(13, Math.round((title ? titleSize : bodySize) * fontScale));
            ctx.font = `${title ? 'bold ' : ''}${fontSize}px sans-serif`;
            ctx.fillStyle = '#000';
            const value = String(line);
            while (fontSize > 11 && ctx.measureText(value).width > textWidth) {
                fontSize -= 1;
                ctx.font = `${title ? 'bold ' : ''}${fontSize}px sans-serif`;
            }
            ctx.fillText(value, textLeft, y, textWidth);
            y += Math.round((title ? titleStep : bodyStep) * scale);
        });

        const pixels = ctx.getImageData(0, 0, rasterWidth, height).data;
        const packed = new Uint8Array(widthBytes * height);
        for (let yPos = 0; yPos < height; yPos += 1) {
            for (let x = 0; x < rasterWidth; x += 1) {
                const pixel = (yPos * rasterWidth + x) * 4;
                const luminance = pixels[pixel] * 0.299 + pixels[pixel + 1] * 0.587 + pixels[pixel + 2] * 0.114;
                if (luminance < 160) packed[yPos * widthBytes + Math.floor(x / 8)] |= (0x80 >> (x % 8));
            }
        }
        return { data: packed, height, widthBytes };
    }

    const root = document.querySelector('[data-m220-label]');
    if (!root) return;
    const connectButton = root.querySelector('[data-m220-connect]');
    const printButton = root.querySelector('[data-m220-print]');
    const status = root.querySelector('[data-m220-status]');
    const progress = root.querySelector('[data-m220-progress]');
    const printer = new M220Printer();
    const setStatus = (message, error = false) => {
        status.textContent = message;
        status.classList.toggle('error', error);
    };

    if (!window.isSecureContext) {
        connectButton.disabled = true;
        printButton.disabled = true;
        const address = window.location.hostname || 'this server';
        setStatus(`Bluetooth is blocked because ${address} was opened over HTTP. Open PrintPilot from its trusted HTTPS address in Chrome or Edge on Android.`, true);
        return;
    }
    if (!navigator.bluetooth) {
        connectButton.disabled = true;
        printButton.disabled = true;
        setStatus('This browser does not provide Web Bluetooth. Use Chrome or Edge on Android.', true);
        return;
    }

    const prepareSavedPrinter = async () => {
        printButton.disabled = false;
        const saved = loadSavedPrinter();
        if (typeof navigator.bluetooth.getDevices !== 'function') {
            setStatus(saved
                ? 'This browser cannot restore saved Bluetooth devices. The printer chooser may appear when you print.'
                : 'Tap Print label to choose your M220.');
            return;
        }
        try {
            const device = await printer.restoreGrantedDevice();
            if (device) {
                const name = device.name || saved?.name || 'M220';
                connectButton.textContent = 'Change printer';
                setStatus(`${name} is saved. It will reconnect automatically when you print.`);
            } else if (saved) {
                setStatus('The saved printer is no longer authorized or available. Tap Print label to choose it again.', true);
            } else {
                setStatus('Tap Print label to choose your M220. PrintPilot will remember it for future labels.');
            }
        } catch (_) {
            setStatus('Tap Print label to connect. PrintPilot will reuse the printer whenever the browser allows it.');
        }
    };

    connectButton.addEventListener('click', async () => {
        connectButton.disabled = true;
        setStatus('Choose the M220 you want PrintPilot to remember.');
        try {
            const name = await printer.connect(true);
            setStatus(`${name} is connected and saved for future labels.`);
            printButton.disabled = false;
            connectButton.textContent = 'Change printer';
        } catch (error) {
            setStatus(error.message || 'Could not connect to the M220.', true);
        } finally {
            connectButton.disabled = false;
        }
    });

    printButton.addEventListener('click', async () => {
        printButton.disabled = true;
        progress.hidden = false;
        progress.value = 0;
        try {
            if (!printer.connected()) {
                const saved = loadSavedPrinter();
                setStatus(saved ? `Reconnecting to ${saved.name || 'the saved M220'}…` : 'Choose your powered-on M220. PrintPilot will remember it.');
                const name = await printer.connect();
                connectButton.textContent = 'Change printer';
                setStatus(`Connected to ${name}. Rendering label…`);
            }
            setStatus('Rendering label…');
            const raster = await renderLabel(root);
            setStatus('Sending label to M220…');
            await printer.print(raster, Number(root.dataset.copies) || 1, Number(root.dataset.density) || 6, (value) => { progress.value = value; });
            setStatus('Label sent successfully.');
        } catch (error) {
            setStatus(error.message || 'Printing failed.', true);
        } finally {
            printButton.disabled = false;
        }
    });

    prepareSavedPrinter();
})();
