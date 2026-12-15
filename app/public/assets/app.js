'use strict';

document.querySelectorAll('[data-dialog-open]').forEach((button) => {
    button.addEventListener('click', () => {
        const dialog = document.getElementById(button.dataset.dialogOpen);
        if (dialog && typeof dialog.showModal === 'function') dialog.showModal();
    });
});

document.querySelectorAll('[data-dialog-close]').forEach((button) => {
    button.addEventListener('click', () => button.closest('dialog')?.close());
});

document.querySelectorAll('dialog[data-auto-open-dialog]').forEach((dialog) => {
    if (typeof dialog.showModal === 'function' && !dialog.open) dialog.showModal();
});

document.querySelectorAll('[data-model-conversion-form]').forEach((form) => {
    form.addEventListener('submit', () => {
        const button = form.querySelector('[data-model-conversion-submit]');
        if (!button) return;
        button.disabled = true;
        button.textContent = 'Converting…';
        button.setAttribute('aria-busy', 'true');
    });
});

document.querySelectorAll('.alert').forEach((alert) => {
    window.setTimeout(() => alert.classList.add('fade'), 7000);
});

const spoolDetailPage = document.querySelector('.spool-detail-grid[data-spool-page]');
if (spoolDetailPage) {
    const panels = Array.from(spoolDetailPage.children);
    const summaryPanel = panels[0];
    const detailsPanel = panels[1];
    const tagPanel = panels[2];
    if (summaryPanel && detailsPanel && tagPanel) {
        const leftColumn = document.createElement('div');
        leftColumn.className = 'spool-summary-column';
        spoolDetailPage.insertBefore(leftColumn, summaryPanel);
        leftColumn.append(summaryPanel, tagPanel);
        detailsPanel.classList.add('spool-details-panel');
        tagPanel.classList.add('spool-tag-panel');
    }
}

// Global application navigation sidebar. State is isolated per signed-in user.
const appShell = document.querySelector('[data-app-shell]');
if (appShell) {
    const appSidebarKey = `printpilot.appSidebar.collapsed.v1:${appShell.dataset.userId || '0'}`;
    const mobileSidebar = window.matchMedia('(max-width: 900px)');
    let desktopSidebarCollapsed = false;
    let mobileSidebarOpen = false;
    try { desktopSidebarCollapsed = window.localStorage.getItem(appSidebarKey) === '1'; } catch (_) {}
    const isCollapsed = () => mobileSidebar.matches ? !mobileSidebarOpen : desktopSidebarCollapsed;
    const applyAppSidebarState = () => {
        const collapsed = isCollapsed();
        appShell.classList.toggle('app-sidebar-collapsed', collapsed);
        appShell.classList.toggle('app-sidebar-mobile-open', mobileSidebar.matches && mobileSidebarOpen);
        document.querySelectorAll('[data-toggle-app-sidebar]').forEach((button) => {
            button.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
            button.setAttribute('aria-label', collapsed ? 'Show navigation sidebar' : 'Hide navigation sidebar');
            button.setAttribute('title', collapsed ? 'Show navigation' : 'Hide navigation');
            if (button.classList.contains('sidebar-collapse-button')) button.textContent = collapsed ? '›' : '‹';
        });
    };
    document.querySelectorAll('[data-toggle-app-sidebar]').forEach((button) => button.addEventListener('click', () => {
        if (mobileSidebar.matches) mobileSidebarOpen = !mobileSidebarOpen;
        else {
            desktopSidebarCollapsed = !desktopSidebarCollapsed;
            try { window.localStorage.setItem(appSidebarKey, desktopSidebarCollapsed ? '1' : '0'); } catch (_) {}
        }
        applyAppSidebarState();
    }));
    appShell.querySelectorAll('.sidebar .nav-link').forEach((link) => link.addEventListener('click', () => {
        if (mobileSidebar.matches) { mobileSidebarOpen = false; applyAppSidebarState(); }
    }));
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && mobileSidebar.matches && mobileSidebarOpen) {
            mobileSidebarOpen = false;
            applyAppSidebarState();
        }
    });
    mobileSidebar.addEventListener?.('change', () => { mobileSidebarOpen = false; applyAppSidebarState(); });
    applyAppSidebarState();
    document.documentElement.dataset.printpilotAppShellReady = '1';
}

// Remove the one-time upload marker without causing another page load.
try {
    const loadedUrl = new URL(window.location.href);
    if (loadedUrl.searchParams.has('upload_complete')) {
        loadedUrl.searchParams.delete('upload_complete');
        window.history.replaceState({}, '', loadedUrl.toString());
    }
} catch (_) {}


class PrintPilotModelViewer {
    constructor(container) {
        this.container = container;
        this.canvas = container.querySelector('canvas');
        this.message = container.querySelector('[data-viewer-message]');
        this.url = container.dataset.geometryUrl;
        this.gl = this.canvas.getContext('webgl', { antialias: true, alpha: false });
        this.yaw = -0.65;
        this.pitch = -0.45;
        this.zoom = 2.6;
        this.panX = 0;
        this.panY = 0;
        this.drag = null;
        this.spinning = container.dataset.autoRotate === '1';
        this.vertexCount = 0;
        this.center = [0, 0, 0];
        this.normalScale = 1;
        this.normalizedDimensions = [1, 1, 1];
        this.hasUserView = false;
        if (!this.gl) {
            this.fail('WebGL is unavailable in this browser.');
            return;
        }
        try {
            this.initializeGraphics();
            this.bindEvents();
            this.load().catch((error) => {
                this.fail(error instanceof Error ? error.message : 'Unable to load the 3D model.');
            });
        } catch (error) {
            this.fail(error instanceof Error ? error.message : 'Unable to initialize the 3D viewer.');
        }
    }

    shader(type, source) {
        const shader = this.gl.createShader(type);
        this.gl.shaderSource(shader, source);
        this.gl.compileShader(shader);
        if (!this.gl.getShaderParameter(shader, this.gl.COMPILE_STATUS)) {
            throw new Error(this.gl.getShaderInfoLog(shader) || 'Shader compilation failed.');
        }
        return shader;
    }

    initializeGraphics() {
        const gl = this.gl;
        const vertex = this.shader(gl.VERTEX_SHADER, `
            attribute vec3 aPosition;
            attribute vec3 aNormal;
            uniform mat4 uMvp;
            uniform mat4 uModel;
            varying vec3 vNormal;
            varying vec3 vPosition;
            void main() {
                vec4 world = uModel * vec4(aPosition, 1.0);
                vPosition = world.xyz;
                vNormal = normalize(mat3(uModel) * aNormal);
                gl_Position = uMvp * vec4(aPosition, 1.0);
            }
        `);
        const fragment = this.shader(gl.FRAGMENT_SHADER, `
            precision mediump float;
            varying vec3 vNormal;
            varying vec3 vPosition;
            void main() {
                vec3 light = normalize(vec3(-0.45, 0.65, 0.75));
                float diffuse = max(dot(normalize(vNormal), light), 0.0);
                float rim = pow(1.0 - max(abs(vNormal.z), 0.0), 2.0);
                vec3 base = vec3(0.38, 0.34, 0.86);
                vec3 colour = base * (0.40 + 0.72 * diffuse) + vec3(0.15, 0.12, 0.28) * rim;
                gl_FragColor = vec4(colour, 1.0);
            }
        `);
        this.program = gl.createProgram();
        gl.attachShader(this.program, vertex);
        gl.attachShader(this.program, fragment);
        gl.linkProgram(this.program);
        if (!gl.getProgramParameter(this.program, gl.LINK_STATUS)) {
            throw new Error(gl.getProgramInfoLog(this.program) || 'Shader link failed.');
        }
        this.locations = {
            position: gl.getAttribLocation(this.program, 'aPosition'),
            normal: gl.getAttribLocation(this.program, 'aNormal'),
            mvp: gl.getUniformLocation(this.program, 'uMvp'),
            model: gl.getUniformLocation(this.program, 'uModel'),
        };
        gl.enable(gl.DEPTH_TEST);
        gl.depthFunc(gl.LEQUAL);
        gl.enable(gl.CULL_FACE);
        gl.cullFace(gl.BACK);
        gl.frontFace(gl.CCW);
        this.twoSided = false;
        gl.clearColor(0.945, 0.95, 0.98, 1.0);
    }

    async load() {
        this.setMessage('Loading 3D model…');
        const response = await fetch(this.url, { credentials: 'same-origin' });
        if (!response.ok) {
            throw new Error((await response.text()) || `Viewer request failed (${response.status}).`);
        }
        const buffer = await response.arrayBuffer();
        if (buffer.byteLength < 32) throw new Error('The geometry response was incomplete.');
        const signature = String.fromCharCode(...new Uint8Array(buffer, 0, 4));
        if (!['PPG1', 'PPG2'].includes(signature)) throw new Error('The geometry response format was not recognized.');
        const view = new DataView(buffer);
        this.vertexCount = view.getUint32(4, true);
        let geometryOffset = 32;
        let instanceCount = 1;
        let min;
        let max;
        this.instanceMatrices = [mat4Identity()];
        if (signature === 'PPG2') {
            instanceCount = view.getUint32(8, true);
            if (instanceCount < 1 || instanceCount > 4096) throw new Error('The geometry response contains an invalid instance count.');
            min = [view.getFloat32(12, true), view.getFloat32(16, true), view.getFloat32(20, true)];
            max = [view.getFloat32(24, true), view.getFloat32(28, true), view.getFloat32(32, true)];
            geometryOffset = 36;
            const matrixOffset = geometryOffset + this.vertexCount * 24;
            const expected = matrixOffset + instanceCount * 64;
            if (this.vertexCount < 3 || buffer.byteLength < expected) throw new Error('The instanced geometry response was truncated.');
            this.instanceMatrices = [];
            for (let instance = 0; instance < instanceCount; instance++) {
                const matrix = new Float32Array(16);
                for (let element = 0; element < 16; element++) {
                    const value = view.getFloat32(matrixOffset + instance * 64 + element * 4, true);
                    if (!Number.isFinite(value) || Math.abs(value) > 1e12) throw new Error('The geometry response contains an invalid instance transform.');
                    matrix[element] = value;
                }
                this.instanceMatrices.push(matrix);
            }
        } else {
            const expected = geometryOffset + this.vertexCount * 24;
            if (this.vertexCount < 3 || buffer.byteLength < expected) throw new Error('The geometry response was truncated.');
            min = [view.getFloat32(8, true), view.getFloat32(12, true), view.getFloat32(16, true)];
            max = [view.getFloat32(20, true), view.getFloat32(24, true), view.getFloat32(28, true)];
        }
        this.center = [(min[0] + max[0]) / 2, (min[1] + max[1]) / 2, (min[2] + max[2]) / 2];
        const rawDimensions = [max[0] - min[0], max[1] - min[1], max[2] - min[2]];
        const span = Math.max(rawDimensions[0], rawDimensions[1], rawDimensions[2], 0.0001);
        this.normalScale = 1.7 / span;
        this.normalizedDimensions = rawDimensions.map((value) => Math.max(0.0001, value * this.normalScale));
        // Decode explicitly as little-endian rather than relying on the host's
        // typed-array byte order. Validate every coordinate before it reaches
        // the GPU so malformed cache data cannot produce cross-model spikes.
        const geometry = new Float32Array(this.vertexCount * 6);
        for (let index = 0; index < geometry.length; index++) {
            const value = view.getFloat32(geometryOffset + index * 4, true);
            if (!Number.isFinite(value) || Math.abs(value) > 1e12) {
                throw new Error('The geometry response contains an invalid coordinate.');
            }
            geometry[index] = value;
        }
        this.buffer = this.gl.createBuffer();
        this.gl.bindBuffer(this.gl.ARRAY_BUFFER, this.buffer);
        this.gl.bufferData(this.gl.ARRAY_BUFFER, geometry, this.gl.STATIC_DRAW);
        if (this.gl.getError() !== this.gl.NO_ERROR) throw new Error('The browser could not allocate the model geometry buffer.');
        this.setMessage('');
        this.resize();
        this.resetView();
        if (this.spinning) this.animate();
    }

    bindEvents() {
        const canvas = this.canvas;
        canvas.addEventListener('pointerdown', (event) => {
            canvas.setPointerCapture(event.pointerId);
            this.drag = { x: event.clientX, y: event.clientY, button: event.button, shift: event.shiftKey };
        });
        canvas.addEventListener('pointermove', (event) => {
            if (!this.drag) return;
            const dx = event.clientX - this.drag.x;
            const dy = event.clientY - this.drag.y;
            this.drag.x = event.clientX;
            this.drag.y = event.clientY;
            this.hasUserView = true;
            if (this.drag.button === 2 || this.drag.shift) {
                this.panX += dx / Math.max(200, canvas.clientWidth) * 2;
                this.panY -= dy / Math.max(200, canvas.clientHeight) * 2;
            } else {
                this.yaw += dx * 0.01;
                this.pitch = Math.max(-1.5, Math.min(1.5, this.pitch + dy * 0.01));
            }
            this.draw();
        });
        const clearDrag = () => { this.drag = null; };
        canvas.addEventListener('pointerup', clearDrag);
        canvas.addEventListener('pointercancel', clearDrag);
        canvas.addEventListener('contextmenu', (event) => event.preventDefault());
        canvas.addEventListener('wheel', (event) => {
            event.preventDefault();
            this.hasUserView = true;
            this.zoom = Math.max(0.8, Math.min(24, this.zoom * Math.exp(event.deltaY * 0.001)));
            this.draw();
        }, { passive: false });
        this.container.querySelector('[data-viewer-fit]')?.addEventListener('click', () => this.fitToView());
        this.container.querySelector('[data-viewer-reset]')?.addEventListener('click', () => this.resetView());
        this.container.querySelector('[data-viewer-spin]')?.addEventListener('click', (event) => {
            this.spinning = !this.spinning;
            event.currentTarget.textContent = this.spinning ? 'Stop rotation' : 'Auto rotate';
            if (this.spinning) this.animate();
        });
        this.container.querySelector('[data-viewer-fullscreen]')?.addEventListener('click', () => {
            if (document.fullscreenElement) document.exitFullscreen(); else this.container.requestFullscreen?.();
        });
        document.addEventListener('fullscreenchange', () => {
            if (document.fullscreenElement === this.container || document.fullscreenElement === null) {
                window.setTimeout(() => {
                    this.resize();
                    this.fitToView();
                }, 60);
            }
        });
        const controls = this.container.querySelector('.viewer-controls');
        let sidedButton = this.container.querySelector('[data-viewer-two-sided]');
        if (!sidedButton && controls) {
            sidedButton = document.createElement('button');
            sidedButton.type = 'button';
            sidedButton.className = 'button secondary small';
            sidedButton.dataset.viewerTwoSided = '';
            sidedButton.textContent = 'Two-sided';
            controls.insertBefore(sidedButton, controls.querySelector('[data-viewer-fullscreen]'));
        }
        sidedButton?.addEventListener('click', () => {
            this.twoSided = !this.twoSided;
            if (this.twoSided) this.gl.disable(this.gl.CULL_FACE); else this.gl.enable(this.gl.CULL_FACE);
            sidedButton.classList.toggle('active', this.twoSided);
            sidedButton.textContent = this.twoSided ? 'Cull back faces' : 'Two-sided';
            this.draw();
        });
        new ResizeObserver(() => this.resize()).observe(this.container);
    }

    animate() {
        if (!this.spinning) return;
        this.yaw += 0.008;
        this.draw();
        requestAnimationFrame(() => this.animate());
    }

    fitToView(markAsUserAction = true) {
        if (!this.vertexCount) return;
        const aspect = Math.max(0.2, this.canvas.clientWidth / Math.max(1, this.canvas.clientHeight));
        const verticalFov = Math.PI / 4;
        const horizontalFov = 2 * Math.atan(Math.tan(verticalFov / 2) * aspect);
        const fitFov = Math.max(0.2, Math.min(verticalFov, horizontalFov));
        const [width, height, depth] = this.normalizedDimensions;
        const radius = Math.max(0.25, Math.hypot(width, height, depth) / 2);
        this.zoom = Math.max(1.4, Math.min(24, (radius / Math.sin(fitFov / 2) + depth / 2) * 1.18));
        this.panX = 0;
        this.panY = 0;
        if (markAsUserAction) this.hasUserView = true;
        this.draw();
    }

    resetView() {
        this.yaw = -0.65;
        this.pitch = -0.45;
        this.hasUserView = false;
        this.fitToView(false);
    }

    resize() {
        const ratio = Math.min(2, window.devicePixelRatio || 1);
        const width = Math.max(1, Math.floor(this.canvas.clientWidth * ratio));
        const height = Math.max(1, Math.floor(this.canvas.clientHeight * ratio));
        const changed = this.canvas.width !== width || this.canvas.height !== height;
        if (changed) {
            this.canvas.width = width;
            this.canvas.height = height;
        }
        this.gl.viewport(0, 0, width, height);
        if (changed && this.vertexCount && !this.hasUserView) this.fitToView(false);
        else this.draw();
    }

    draw() {
        if (!this.buffer || !this.vertexCount) return;
        const gl = this.gl;
        gl.clear(gl.COLOR_BUFFER_BIT | gl.DEPTH_BUFFER_BIT);
        gl.useProgram(this.program);
        gl.bindBuffer(gl.ARRAY_BUFFER, this.buffer);
        gl.enableVertexAttribArray(this.locations.position);
        gl.vertexAttribPointer(this.locations.position, 3, gl.FLOAT, false, 24, 0);
        gl.enableVertexAttribArray(this.locations.normal);
        gl.vertexAttribPointer(this.locations.normal, 3, gl.FLOAT, false, 24, 12);

        const translateCenter = mat4Translation(-this.center[0], -this.center[1], -this.center[2]);
        const scale = mat4Scale(this.normalScale, this.normalScale, this.normalScale);
        const rotation = mat4Multiply(mat4RotationX(this.pitch), mat4RotationY(this.yaw));
        const sceneModel = mat4Multiply(rotation, mat4Multiply(scale, translateCenter));
        const view = mat4Translation(this.panX, this.panY, -this.zoom);
        const aspect = this.canvas.width / Math.max(1, this.canvas.height);
        const projection = mat4Perspective(Math.PI / 4, aspect, 0.05, 100);
        // Some older WebGL/GPU combinations corrupt very large draw calls even
        // for non-indexed geometry. Draw triangle-aligned chunks below the
        // classic 65,535-vertex boundary. PPG2 repeats the same base buffer with
        // separate transforms instead of duplicating geometry in memory.
        const chunkSize = 65535;
        const instances = this.instanceMatrices?.length ? this.instanceMatrices : [mat4Identity()];
        for (const instanceMatrix of instances) {
            const model = mat4Multiply(sceneModel, instanceMatrix);
            const mvp = mat4Multiply(projection, mat4Multiply(view, model));
            gl.uniformMatrix4fv(this.locations.model, false, model);
            gl.uniformMatrix4fv(this.locations.mvp, false, mvp);
            for (let first = 0; first < this.vertexCount; first += chunkSize) {
                const count = Math.min(chunkSize, this.vertexCount - first);
                gl.drawArrays(gl.TRIANGLES, first, count - (count % 3));
            }
        }
    }

    setMessage(message) {
        if (!this.message) return;
        this.message.textContent = message;
        this.message.hidden = message === '';
    }

    fail(message) {
        this.setMessage(message);
        this.container.classList.add('viewer-failed');
    }
}

function mat4Multiply(a, b) {
    const out = new Float32Array(16);
    for (let column = 0; column < 4; column++) {
        for (let row = 0; row < 4; row++) {
            out[column * 4 + row] =
                a[0 * 4 + row] * b[column * 4 + 0] +
                a[1 * 4 + row] * b[column * 4 + 1] +
                a[2 * 4 + row] * b[column * 4 + 2] +
                a[3 * 4 + row] * b[column * 4 + 3];
        }
    }
    return out;
}
function mat4Identity() {
    return new Float32Array([1,0,0,0, 0,1,0,0, 0,0,1,0, 0,0,0,1]);
}
function mat4Translation(x, y, z) {
    return new Float32Array([1,0,0,0, 0,1,0,0, 0,0,1,0, x,y,z,1]);
}
function mat4Scale(x, y, z) {
    return new Float32Array([x,0,0,0, 0,y,0,0, 0,0,z,0, 0,0,0,1]);
}
function mat4RotationX(angle) {
    const c = Math.cos(angle), s = Math.sin(angle);
    return new Float32Array([1,0,0,0, 0,c,s,0, 0,-s,c,0, 0,0,0,1]);
}
function mat4RotationY(angle) {
    const c = Math.cos(angle), s = Math.sin(angle);
    return new Float32Array([c,0,-s,0, 0,1,0,0, s,0,c,0, 0,0,0,1]);
}
function mat4Perspective(fov, aspect, near, far) {
    const f = 1 / Math.tan(fov / 2);
    const nf = 1 / (near - far);
    return new Float32Array([f/aspect,0,0,0, 0,f,0,0, 0,0,(far+near)*nf,-1, 0,0,(2*far*near)*nf,0]);
}

document.querySelectorAll('.model-viewer').forEach((container) => new PrintPilotModelViewer(container));

const packageWatch = document.querySelector('[data-package-watch]');
if (packageWatch) {
    const id = packageWatch.dataset.packageWatch;
    const message = packageWatch.querySelector('[data-package-watch-message]');
    const check = async () => {
        try {
            const response = await fetch(`api/package-status.php?id=${encodeURIComponent(id)}`, { cache: 'no-store' });
            const payload = await response.json();
            if (!response.ok || payload.status !== 'ok') throw new Error(payload.message || 'Unable to read package status.');
            const status = payload.package.status;
            if (message) message.textContent = `Package status: ${status.replaceAll('_', ' ')}.`;
            if (['validated', 'installed', 'failed', 'rejected'].includes(status)) {
                window.setTimeout(() => window.location.assign('?page=packages'), 1500);
                return;
            }
        } catch (error) {
            if (message) message.textContent = error instanceof Error ? error.message : 'Unable to read package status.';
        }
        window.setTimeout(check, 4000);
    };
    check();
}

function synchronizeCategorySelect(form) {
    const librarySelect = form.querySelector('[data-library-select]');
    const categorySelect = form.querySelector('[data-category-select]');
    if (!librarySelect || !categorySelect) return;
    const update = () => {
        const libraryId = librarySelect.value;
        let firstVisible = null;
        let selectedVisible = false;
        Array.from(categorySelect.options).forEach((option) => {
            const visible = option.dataset.libraryId === libraryId;
            option.hidden = !visible;
            option.disabled = !visible;
            if (visible && firstVisible === null) firstVisible = option;
            if (visible && option.selected) selectedVisible = true;
        });
        if (!selectedVisible && firstVisible) firstVisible.selected = true;
    };
    librarySelect.addEventListener('change', update);
    update();
}

document.querySelectorAll('form').forEach(synchronizeCategorySelect);

// Expand and collapse category branches independently while keeping the active path visible.
document.querySelectorAll('.folder-tree-scroll').forEach((tree) => {
    const activeLibrary = document.querySelector('[data-file-manager]')?.dataset.libraryId || '0';
    const stateKey = `printpilot.fileManager.tree.v2:${activeLibrary}`;
    let storedExpanded = null;
    try {
        const parsed = JSON.parse(window.localStorage.getItem(stateKey) || 'null');
        storedExpanded = Array.isArray(parsed) ? new Set(parsed.map(String)) : null;
    } catch (_) {
        storedExpanded = null;
    }
    const nodes = Array.from(tree.querySelectorAll('[data-folder-tree-node]'));
    const branchFor = (node) => Array.from(node.children).find((child) => child.matches?.('[data-folder-tree-branch]'));
    const containsActive = (node) => node.querySelector(':scope > .folder-tree-row .folder-tree-link.active') !== null
        || node.querySelector('.folder-tree-link.active') !== null;
    const persistTreeState = () => {
        const expandedPaths = nodes
            .filter((candidate) => candidate.classList.contains('is-expanded'))
            .map((candidate) => candidate.dataset.folderTreePath || '')
            .filter(Boolean);
        try { window.localStorage.setItem(stateKey, JSON.stringify(expandedPaths)); } catch (_) {}
    };
    const applyNodeState = (node, expanded, persist = true) => {
        const branch = branchFor(node);
        const button = node.querySelector(':scope > .folder-tree-row [data-folder-tree-toggle]');
        if (!branch || !button) return;
        node.classList.toggle('is-expanded', expanded);
        branch.hidden = !expanded;
        button.setAttribute('aria-expanded', expanded ? 'true' : 'false');
        button.setAttribute('aria-label', `${expanded ? 'Collapse' : 'Expand'} ${node.dataset.folderTreePath || 'folder'}`);
        const glyph = button.querySelector('span');
        if (glyph) glyph.textContent = expanded ? '▾' : '▸';
        if (persist) persistTreeState();
    };
    nodes.forEach((node) => {
        const path = node.dataset.folderTreePath || '';
        const expanded = containsActive(node) || (storedExpanded === null
            ? node.dataset.defaultExpanded === '1'
            : storedExpanded.has(path));
        applyNodeState(node, expanded, false);
        node.querySelector(':scope > .folder-tree-row [data-folder-tree-toggle]')?.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();
            applyNodeState(node, !node.classList.contains('is-expanded'));
        });
    });
    const pane = tree.closest('[data-folder-pane]');
    pane?.querySelector('[data-tree-expand-all]')?.addEventListener('click', () => {
        nodes.forEach((node) => applyNodeState(node, true, false));
        persistTreeState();
    });
    pane?.querySelector('[data-tree-collapse-all]')?.addEventListener('click', () => {
        nodes.forEach((node) => applyNodeState(node, containsActive(node), false));
        persistTreeState();
        tree.querySelector('.folder-tree-link.active')?.scrollIntoView({ block: 'nearest' });
    });
});

const fileManager = document.querySelector('[data-file-manager]');
if (fileManager) {
    const shell = fileManager.closest('[data-file-manager-shell]');
    const writable = fileManager.dataset.writable === '1';
    const libraryId = Number(fileManager.dataset.libraryId || 0);
    const currentPath = fileManager.dataset.currentPath || '';
    const currentModelId = Number(fileManager.dataset.currentModelId || 0);
    const items = Array.from(fileManager.querySelectorAll('.selectable-item[data-item-reference]'));
    const selectionInputs = Array.from(fileManager.querySelectorAll('[data-browser-select]'));
    const countNodes = fileManager.querySelectorAll('[data-selection-count]');
    const bulkActions = fileManager.querySelector('[data-bulk-actions]');
    const selectAllCheckbox = fileManager.querySelector('[data-select-all-checkbox]');
    const bulkForm = document.getElementById('browser-bulk-form');
    const bulkMoveDialog = document.getElementById('browser-bulk-move-dialog');
    const renameDialog = document.getElementById('browser-rename-dialog');
    const newFolderDialog = document.getElementById('new-folder-dialog');
    const newFolderForm = newFolderDialog?.querySelector('form');
    newFolderForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        const input = newFolderForm.elements.namedItem('name');
        const error = newFolderForm.querySelector('#new-folder-error');
        const submit = newFolderForm.querySelector('button:not([type])');
        if (submit.disabled) return;
        error.hidden = true;
        input.removeAttribute('aria-invalid');
        submit.disabled = true;
        try {
            const response = await fetch(newFolderForm.getAttribute('action') || window.location.href, {
                method: 'POST', body: new FormData(newFolderForm),
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            const result = await response.json().catch(() => {
                throw new Error('The server returned an unexpected response. Refresh the page and sign in again if prompted, then check whether the folder exists before retrying.');
            });
            if (!response.ok || result.status !== 'ok') {
                throw new Error(result.message || 'Unable to create the folder.');
            }
            persistNavigationState();
            window.location.reload();
        } catch (exception) {
            error.textContent = exception.message || 'Unable to create the folder. Please try again.';
            error.hidden = false;
            input.setAttribute('aria-invalid', 'true');
            input.focus();
        } finally {
            submit.disabled = false;
        }
    });
    const backgroundContextMenu = document.querySelector('[data-background-context-actions]');
    const renameForm = renameDialog?.querySelector('form');
    const inspector = shell?.querySelector('[data-file-inspector]');
    const inspectorPreview = inspector?.querySelector('[data-inspector-preview]');
    const inspectorProperties = inspector?.querySelector('[data-inspector-properties]');
    const inspectorActions = inspector?.querySelector('[data-inspector-actions]');
    const inspectorTitle = inspector?.querySelector('[data-inspector-title]');
    const inspectorSubtitle = inspector?.querySelector('[data-inspector-subtitle]');
    const clipboardStatus = fileManager.querySelector('[data-clipboard-status]');
    const clipboardKey = 'printpilot.fileManager.clipboard.v2';
    let activeItem = null;
    let lastSelectedIndex = -1;
    const fileContent = fileManager.querySelector('[data-file-content]');
    const currentFolderDropOverlay = fileManager.querySelector('[data-current-folder-drop-overlay]');
    const browserUploadDialog = document.getElementById('browser-upload-dialog');
    const browserUploadForm = browserUploadDialog?.querySelector('[data-upload-form]');
    let externalDragDepth = 0;
    const browserDragForm = document.getElementById('browser-drag-form');
    const treeScroll = shell?.querySelector('.folder-tree-scroll');
    const navigationStateKey = `printpilot.fileManager.navigation.v4:${libraryId}:${currentPath}`;
    const navigationTransferKey = `printpilot.fileManager.navigation.v4:${libraryId}:__transfer__`;
    let pendingNavigationState = null;
    try {
        const folderState = JSON.parse(window.sessionStorage.getItem(navigationStateKey) || 'null');
        const transferState = JSON.parse(window.sessionStorage.getItem(navigationTransferKey) || 'null');
        const now = Date.now();
        const folderFresh = folderState && now - Number(folderState.storedAt || 0) < 120000;
        const transferFresh = transferState && now - Number(transferState.storedAt || 0) < 120000;
        // A one-shot transfer carries the viewport into the folder being opened.
        // Folder-specific state remains available for browser Back/Forward.
        pendingNavigationState = transferFresh ? transferState : (folderFresh ? folderState : null);
        window.sessionStorage.removeItem(navigationTransferKey);
    } catch (_) {
        pendingNavigationState = null;
    }

    const persistNavigationState = (extra = {}, transfer = true) => {
        const state = {
            storedAt: Date.now(),
            windowY: window.scrollY,
            contentScrollTop: fileContent?.scrollTop || 0,
            treeScrollTop: treeScroll?.scrollTop || 0,
            selected: selectionInputs.filter((input) => input.checked).map((input) => input.value),
            ...extra,
        };
        try {
            window.sessionStorage.setItem(navigationStateKey, JSON.stringify(state));
            if (transfer) window.sessionStorage.setItem(navigationTransferKey, JSON.stringify(state));
        } catch (_) {}
    };

    const showToast = (message, options = {}) => {
        let toast = document.querySelector('[data-printpilot-toast]');
        if (!toast) {
            toast = document.createElement('div');
            toast.className = 'printpilot-toast';
            toast.dataset.printpilotToast = '1';
            toast.innerHTML = '<span data-toast-message></span><button type="button" class="button secondary small" data-toast-action hidden></button><button type="button" class="icon-button" data-toast-close aria-label="Dismiss">×</button>';
            document.body.append(toast);
            toast.querySelector('[data-toast-close]')?.addEventListener('click', () => toast.remove());
        }
        toast.querySelector('[data-toast-message]').textContent = message;
        const action = toast.querySelector('[data-toast-action]');
        action.hidden = !options.actionLabel;
        action.textContent = options.actionLabel || '';
        action.onclick = options.onAction || null;
        toast.classList.toggle('error', options.error === true);
        toast.hidden = false;
        window.clearTimeout(toast._dismissTimer);
        toast._dismissTimer = window.setTimeout(() => toast.remove(), options.actionLabel ? 10000 : 4500);
        return toast;
    };
    window.printpilotShowToast = showToast;

    const refreshCurrentFolder = (extra = {}) => {
        persistNavigationState(extra, false);
        const url = new URL(window.location.href);
        url.searchParams.delete('upload_complete');
        url.searchParams.delete('_refresh');
        window.location.replace(url.toString());
    };
    window.printpilotRefreshFileManager = refreshCurrentFolder;

    const chooseConflictMode = (payload, purpose = 'move') => new Promise((resolve) => {
        const allowed = Array.isArray(payload.allowed_modes) && payload.allowed_modes.length
            ? payload.allowed_modes
            : (purpose === 'upload' ? ['replace', 'rename', 'skip', 'cancel'] : ['rename', 'cancel']);
        const labels = {
            replace: 'Replace existing',
            rename: 'Keep both',
            skip: 'Skip',
            cancel: 'Cancel',
        };
        const dialog = document.createElement('dialog');
        dialog.className = 'conflict-dialog';
        const form = document.createElement('form');
        form.method = 'dialog';
        form.className = 'dialog-form';
        const header = document.createElement('div');
        header.className = 'dialog-header';
        header.innerHTML = `<h2>${purpose === 'upload' ? 'Duplicate files found' : 'Destination conflict'}</h2>`;
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'icon-button';
        close.textContent = '×';
        close.addEventListener('click', () => { dialog.close(); resolve('cancel'); });
        header.append(close);
        const message = document.createElement('p');
        message.textContent = payload.message || 'An item with the same name already exists.';
        const list = document.createElement('ul');
        list.className = 'conflict-list';
        (payload.conflicts || []).slice(0, 12).forEach((conflict) => {
            const row = document.createElement('li');
            row.textContent = conflict.path || conflict.name || 'Conflicting item';
            list.append(row);
        });
        if (!(payload.conflicts || []).length) list.hidden = true;
        const actions = document.createElement('div');
        actions.className = 'dialog-actions';
        allowed.forEach((mode) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = mode === 'replace' ? 'button danger' : (mode === 'rename' ? 'button primary' : 'button secondary');
            button.textContent = labels[mode] || mode;
            button.addEventListener('click', () => { dialog.close(); resolve(mode); });
            actions.append(button);
        });
        form.append(header, message, list, actions);
        dialog.append(form);
        dialog.addEventListener('cancel', (event) => { event.preventDefault(); dialog.close(); resolve('cancel'); });
        dialog.addEventListener('close', () => dialog.remove(), { once: true });
        document.body.append(dialog);
        dialog.showModal();
    });
    window.printpilotChooseConflictMode = chooseConflictMode;

    const submitInternalMove = async (dragged, destinationPath, destinationModelId = '', conflictMode = 'cancel') => {
        if (!dragged) return;
        const draggedItems = Array.isArray(dragged.items) && dragged.items.length ? dragged.items : [dragged];
        const multiple = draggedItems.length > 1;
        const formSource = multiple ? bulkForm : browserDragForm;
        if (!formSource) return;
        const data = new FormData(formSource);
        if (multiple) {
            data.set('operation', 'move');
            data.set('selected_items', JSON.stringify(draggedItems.map((item) => `${item.kind}:${item.id}`)));
            data.set('destination_path', destinationPath || '');
            data.set('destination_model_id', destinationModelId || '');
            data.set('conflict_mode', conflictMode === 'cancel' ? 'rename' : conflictMode);
        } else {
            data.set('item_kind', dragged.kind);
            data.set('item_id', dragged.id);
            data.set('destination_path', destinationPath || '');
            data.set('destination_model_id', destinationModelId || '');
            data.set('conflict_mode', conflictMode);
        }
        const response = await fetch(window.location.href, {
            method: 'POST',
            body: data,
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
        });
        const payload = await response.json().catch(() => null);
        if (response.status === 409 && payload?.code === 'move_conflict') {
            const mode = await chooseConflictMode(payload, 'move');
            if (mode !== 'cancel') return submitInternalMove(dragged, destinationPath, destinationModelId, mode);
            return;
        }
        if (!response.ok || payload?.status !== 'ok') throw new Error(payload?.message || `Move failed (${response.status}).`);
        refreshCurrentFolder({
            toast: { message: payload.message || `${draggedItems.length} item${draggedItems.length === 1 ? '' : 's'} moved.`, undoToken: payload.undo_token || '' },
            selected: [],
        });
    };

    let draggedItem = null;
    let expandTimer = null;
    const dragSources = Array.from(shell?.querySelectorAll('[draggable="true"][data-drag-kind][data-drag-id]') || []);
    const dropTargets = Array.from(shell?.querySelectorAll('[data-drop-category-path], [data-drop-model-id]') || []);
    const clearDropTargets = () => {
        window.clearTimeout(expandTimer);
        expandTimer = null;
        shell?.querySelectorAll('.is-drop-target, .is-invalid-drop-target').forEach((target) => target.classList.remove('is-drop-target', 'is-invalid-drop-target'));
    };
    const invalidCategoryDrop = (targetPath) => {
        const draggedItems = Array.isArray(draggedItem?.items) && draggedItem.items.length ? draggedItem.items : (draggedItem ? [draggedItem] : []);
        return draggedItems.some((item) => item.kind === 'category'
            && item.sourcePath
            && (targetPath === item.sourcePath || targetPath.startsWith(`${item.sourcePath}/`)));
    };

    dragSources.forEach((source) => {
        source.addEventListener('dragstart', (event) => {
            const sourceReference = `${source.dataset.dragKind || ''}:${source.dataset.dragId || ''}`;
            const selectableSource = source.closest('.selectable-item');
            if (selectableSource && !selectedValues().includes(sourceReference)) {
                selectItem(selectableSource, {});
            }
            const references = selectableSource ? selectedValues() : [sourceReference];
            const dragItems = references.map((reference) => {
                const [kind, id] = reference.split(':');
                const element = items.find((item) => item.dataset.itemReference === reference);
                return {
                    kind,
                    id,
                    sourcePath: element?.dataset.dragPath || element?.dataset.itemRelativePath || element?.dataset.itemFolder || '',
                };
            });
            draggedItem = {
                kind: source.dataset.dragKind || '',
                id: source.dataset.dragId || '',
                sourcePath: source.dataset.dragPath || source.dataset.itemRelativePath || source.dataset.itemFolder || '',
                items: dragItems.length ? dragItems : undefined,
                count: Math.max(1, dragItems.length),
            };
            selectedItems().forEach((item) => item.classList.add('is-dragging'));
            if (event.dataTransfer) {
                event.dataTransfer.effectAllowed = 'move';
                event.dataTransfer.setData('application/x-printpilot-item', JSON.stringify(draggedItem));
                event.dataTransfer.setData('text/plain', dragItems.map((item) => `${item.kind}:${item.id}`).join(','));
                if (dragItems.length > 1) {
                    const badge = document.createElement('div');
                    badge.className = 'multi-drag-badge';
                    badge.textContent = `${dragItems.length} items`;
                    document.body.append(badge);
                    event.dataTransfer.setDragImage(badge, 18, 18);
                    window.setTimeout(() => badge.remove(), 0);
                }
            }
        });
        source.addEventListener('dragend', () => {
            draggedItem = null;
            shell?.querySelectorAll('.is-dragging').forEach((item) => item.classList.remove('is-dragging'));
            clearDropTargets();
        });
    });

    dropTargets.forEach((target) => {
        target.addEventListener('dragover', (event) => {
            if (!draggedItem) return;
            const destination = target.dataset.dropCategoryPath || '';
            const destinationModelId = target.dataset.dropModelId || '';
            const draggedItems = Array.isArray(draggedItem.items) && draggedItem.items.length ? draggedItem.items : [draggedItem];
            const invalid = (destinationModelId && draggedItems.some((item) => item.kind !== 'file')) || invalidCategoryDrop(destination);
            event.preventDefault();
            if (event.dataTransfer) event.dataTransfer.dropEffect = invalid ? 'none' : 'move';
            target.classList.toggle('is-invalid-drop-target', invalid);
            target.classList.toggle('is-drop-target', !invalid);
            if (!invalid) {
                const node = target.closest('[data-folder-tree-node]');
                if (node && !node.classList.contains('is-expanded') && node.classList.contains('has-children')) {
                    window.clearTimeout(expandTimer);
                    expandTimer = window.setTimeout(() => node.querySelector(':scope > .folder-tree-row [data-folder-tree-toggle]')?.click(), 650);
                }
            }
            if (treeScroll && target.closest('.folder-tree-scroll')) {
                const rect = treeScroll.getBoundingClientRect();
                if (event.clientY < rect.top + 36) treeScroll.scrollTop -= 18;
                else if (event.clientY > rect.bottom - 36) treeScroll.scrollTop += 18;
            }
        });
        target.addEventListener('dragleave', (event) => {
            if (!target.contains(event.relatedTarget)) target.classList.remove('is-drop-target', 'is-invalid-drop-target');
        });
        target.addEventListener('drop', async (event) => {
            if (!draggedItem) return;
            event.preventDefault();
            event.stopPropagation();
            const destination = target.dataset.dropCategoryPath || '';
            const destinationModelId = target.dataset.dropModelId || '';
            const draggedItems = Array.isArray(draggedItem.items) && draggedItem.items.length ? draggedItem.items : [draggedItem];
            const invalid = (destinationModelId && draggedItems.some((item) => item.kind !== 'file')) || invalidCategoryDrop(destination);
            const moving = draggedItem;
            clearDropTargets();
            if (invalid) {
                showToast('That folder cannot be moved into itself or one of its subfolders.', { error: true });
                return;
            }
            try {
                await submitInternalMove(moving, destination, destinationModelId, 'cancel');
            } catch (error) {
                showToast(error instanceof Error ? error.message : 'Move failed.', { error: true });
            }
        });
    });

    const isExternalFileDrag = (event) => Array.from(event.dataTransfer?.types || []).includes('Files');
    const setCurrentFolderDropState = (active) => {
        fileContent?.classList.toggle('is-external-file-drop-target', active);
        if (currentFolderDropOverlay) currentFolderDropOverlay.hidden = !active;
    };
    if (writable && currentModelId === 0 && fileContent && browserUploadForm) {
        fileContent.addEventListener('dragenter', (event) => {
            if (!isExternalFileDrag(event)) return;
            event.preventDefault();
            externalDragDepth++;
            setCurrentFolderDropState(true);
        });
        fileContent.addEventListener('dragover', (event) => {
            if (!isExternalFileDrag(event)) return;
            event.preventDefault();
            event.stopPropagation();
            if (event.dataTransfer) event.dataTransfer.dropEffect = 'copy';
            setCurrentFolderDropState(true);
        });
        fileContent.addEventListener('dragleave', (event) => {
            if (!isExternalFileDrag(event)) return;
            externalDragDepth = Math.max(0, externalDragDepth - 1);
            if (externalDragDepth === 0) setCurrentFolderDropState(false);
        });
        fileContent.addEventListener('drop', async (event) => {
            if (!isExternalFileDrag(event)) return;
            event.preventDefault();
            event.stopPropagation();
            externalDragDepth = 0;
            setCurrentFolderDropState(false);
            try {
                const droppedItems = await collectDroppedFiles(event.dataTransfer);
                if (!droppedItems.length) throw new Error('No readable files were found in the drop.');
                const modelNameInput = browserUploadForm.querySelector('[data-model-name]');
                if (modelNameInput) modelNameInput.value = inferDroppedModelName(droppedItems);
                browserUploadForm.dispatchEvent(new CustomEvent('printpilot:upload-items', {
                    detail: { items: droppedItems, autoSubmit: true, silent: true },
                }));
            } catch (error) {
                window.alert(error instanceof Error ? error.message : 'Unable to read the dropped files.');
            }
        });
    }

    if (fileContent && backgroundContextMenu && writable) {
        if (currentModelId !== 0) backgroundContextMenu.querySelectorAll('[data-background-new-folder], [data-background-upload]').forEach(button => { button.hidden = true; });
        fileContent.addEventListener('contextmenu', (event) => {
            const target = event.target instanceof Element ? event.target : null;
            if (target?.closest('[data-context-item], input, textarea, select, button, a, summary, dialog')) return;
            event.preventDefault();
            clearSelection();
            positionContextMenu(backgroundContextMenu, event.clientX, event.clientY);
        });
        backgroundContextMenu.querySelector('[data-background-new-folder]')?.addEventListener('click', () => {
            closeContextMenus();
            newFolderDialog?.showModal();
            window.setTimeout(() => newFolderDialog?.querySelector('input[name="name"]')?.focus(), 0);
        });
        backgroundContextMenu.querySelector('[data-background-upload]')?.addEventListener('click', () => {
            closeContextMenus();
            browserUploadDialog?.showModal();
        });
    }

    fileManager.querySelector('[data-browser-back]')?.addEventListener('click', () => window.history.back());
    fileManager.querySelector('[data-browser-forward]')?.addEventListener('click', () => window.history.forward());
    shell?.addEventListener('click', (event) => {
        const link = event.target instanceof Element ? event.target.closest('a[href*="page=browser"]') : null;
        if (!link || link.closest('[data-context-actions]')) return;
        // Save before normal folder/tree/breadcrumb navigation so the destination
        // receives the same viewport instead of starting at the top.
        persistNavigationState({}, true);
    }, true);

    const selectedItems = () => items.filter((item) => item.querySelector('[data-browser-select]')?.checked);
    const selectedValues = () => selectedItems().map((item) => item.dataset.itemReference);

    const setInspectorEmpty = () => {
        if (inspectorTitle) inspectorTitle.textContent = 'Preview and properties';
        if (inspectorSubtitle) inspectorSubtitle.textContent = 'Select an item';
        if (inspectorPreview) inspectorPreview.innerHTML = '<div class="inspector-empty"><span>▱</span><strong>Select a file, model, or folder</strong><p>Single-click shows its preview and properties. Double-click opens folders or full model properties.</p></div>';
        if (inspectorProperties) { inspectorProperties.innerHTML = ''; inspectorProperties.hidden = true; }
        if (inspectorActions) inspectorActions.hidden = true;
    };

    const propertyRow = (label, value, code = false) => {
        const wrapper = document.createElement('div');
        const term = document.createElement('dt');
        const definition = document.createElement('dd');
        term.textContent = label;
        if (code) {
            const element = document.createElement('code');
            element.textContent = value || '—';
            definition.append(element);
        } else {
            definition.textContent = value || '—';
        }
        wrapper.append(term, definition);
        return wrapper;
    };

    const renderInspector = (item) => {
        activeItem = item;
        if (!inspector || !inspectorPreview || !inspectorProperties || !inspectorActions) return;
        const kind = item.dataset.itemKind || 'item';
        const previewKind = item.dataset.itemPreviewKind || 'file';
        const name = item.dataset.itemName || 'Selected item';
        if (inspectorTitle) inspectorTitle.textContent = name;
        if (inspectorSubtitle) inspectorSubtitle.textContent = item.dataset.itemType || kind;
        inspectorPreview.innerHTML = '';

        if ((previewKind === 'mesh' || previewKind === 'layerling') && item.dataset.itemGeometryUrl) {
            const previewSurface = document.createElement('div');
            previewSurface.className = 'inspector-preview-surface';
            const loadingLabel = previewKind === 'layerling' ? 'Loading Layerling model…' : 'Loading 3D model…';
            const viewerLabel = previewKind === 'layerling' ? 'Interactive Layerling 3D preview' : 'Interactive 3D preview';
            const renderMesh = () => {
                previewSurface.innerHTML = '';
                const viewer = document.createElement('div');
                viewer.className = 'model-viewer file-preview-viewer inspector-model-viewer';
                viewer.dataset.geometryUrl = item.dataset.itemGeometryUrl;
                viewer.innerHTML = `<div class="viewer-stage"><canvas aria-label="${viewerLabel}"></canvas><div class="viewer-message" data-viewer-message>${loadingLabel}</div></div><div class="viewer-controls" role="toolbar" aria-label="3D preview controls"><button type="button" class="button secondary small" data-viewer-fit>Fit to view</button><button type="button" class="button secondary small" data-viewer-reset>Reset view</button><button type="button" class="button secondary small" data-viewer-spin>Auto rotate</button><button type="button" class="button secondary small" data-viewer-two-sided>Two-sided</button><button type="button" class="button secondary small" data-viewer-fullscreen>Full screen</button></div>`;
                previewSurface.append(viewer);
                new PrintPilotModelViewer(viewer);
            };
            const renderThumbnail = () => {
                previewSurface.innerHTML = '';
                const image = document.createElement('img');
                image.className = 'inspector-image-preview';
                image.src = item.dataset.itemPreviewUrl || item.dataset.itemThumbnailUrl;
                image.alt = `${name} thumbnail`;
                previewSurface.append(image);
            };
            if (item.dataset.itemPreviewUrl || item.dataset.itemThumbnailUrl) {
                const sourceSwitch = document.createElement('div');
                sourceSwitch.className = 'preview-source-switch';
                const modelButton = document.createElement('button');
                const thumbnailButton = document.createElement('button');
                modelButton.type = thumbnailButton.type = 'button';
                modelButton.className = 'button secondary small active';
                thumbnailButton.className = 'button secondary small';
                modelButton.textContent = '3D Model';
                thumbnailButton.textContent = 'Thumbnail';
                modelButton.addEventListener('click', () => {
                    modelButton.classList.add('active');
                    thumbnailButton.classList.remove('active');
                    renderMesh();
                });
                thumbnailButton.addEventListener('click', () => {
                    thumbnailButton.classList.add('active');
                    modelButton.classList.remove('active');
                    renderThumbnail();
                });
                sourceSwitch.append(modelButton, thumbnailButton);
                inspectorPreview.append(sourceSwitch, previewSurface);
            } else {
                inspectorPreview.append(previewSurface);
            }
            renderMesh();
        } else if ((previewKind === 'image' || previewKind === 'layerling') && item.dataset.itemPreviewUrl) {
            const image = document.createElement('img');
            image.className = 'inspector-image-preview';
            image.src = item.dataset.itemPreviewUrl;
            image.alt = name;
            inspectorPreview.append(image);
        } else if (['pdf', 'text', 'svg'].includes(previewKind) && item.dataset.itemPreviewUrl) {
            const frame = document.createElement('iframe');
            frame.className = `inspector-document-preview${previewKind === 'pdf' ? ' inspector-pdf-preview' : (previewKind === 'svg' ? ' inspector-svg-preview' : '')}`;
            frame.src = previewKind === 'pdf' ? `${item.dataset.itemPreviewUrl}#toolbar=1&navpanes=0&view=FitH` : item.dataset.itemPreviewUrl;
            frame.title = `Preview of ${name}`;
            frame.setAttribute('allowfullscreen', '');
            if (previewKind === 'text' || previewKind === 'svg') frame.setAttribute('sandbox', '');
            inspectorPreview.append(frame);
        } else {
            const placeholder = document.createElement('div');
            placeholder.className = 'inspector-type-preview';
            const glyph = previewKind === 'folder' ? '📁' : (previewKind === 'model' ? '3D' : (item.dataset.itemType || 'FILE'));
            placeholder.innerHTML = '<span></span><strong></strong><p></p>';
            placeholder.querySelector('span').textContent = glyph;
            placeholder.querySelector('strong').textContent = name;
            placeholder.querySelector('p').textContent = previewKind === 'folder' ? 'Folder' : (previewKind === 'model' ? 'Model project' : 'No inline preview is available.');
            inspectorPreview.append(placeholder);
        }

        inspectorProperties.innerHTML = '';
        inspectorProperties.append(
            propertyRow('Name', name),
            propertyRow('Type', item.dataset.itemType || kind),
            propertyRow('Size', item.dataset.itemSize || '—'),
            propertyRow('Folder', item.dataset.itemFolder || 'Library root'),
            propertyRow('Modified', item.dataset.itemModified || '—'),
            propertyRow('Owner', item.dataset.itemOwner || '—'),
            propertyRow('Permissions', item.dataset.itemPermissions || '—', true),
            propertyRow('Preview', item.dataset.itemPreviewSource || (previewKind === 'mesh' ? 'Interactive 3D model' : 'Automatic')),
        );
        if (item.dataset.itemHash) inspectorProperties.append(propertyRow('SHA-256', item.dataset.itemHash, true));
        if (item.dataset.itemFileCount) inspectorProperties.append(propertyRow('Files', item.dataset.itemFileCount));
        inspectorProperties.hidden = false;

        if (kind === 'file') {
            const usageRow = propertyRow('Estimated filament', 'Loading…');
            inspectorProperties.append(usageRow);
            fetch(`filament-usage.php?id=${encodeURIComponent(item.dataset.itemId)}`, {headers: {Accept: 'application/json'}})
                .then(async response => {
                    const result = await response.json();
                    if (!response.ok || result.status !== 'ok') throw new Error(result.message || 'Unable to read filament estimate.');
                    usageRow.querySelector('dd').textContent = result.label;
                }).catch(error => { usageRow.querySelector('dd').textContent = error.message || 'Estimate unavailable'; });
        }

        const properties = inspectorActions.querySelector('[data-inspector-properties-link]');
        const download = inspectorActions.querySelector('[data-inspector-download]');
        if (properties) { properties.href = item.dataset.itemPropertiesUrl || '#'; properties.hidden = !item.dataset.itemPropertiesUrl; }
        if (download) { download.href = item.dataset.itemDownloadUrl || '#'; download.hidden = !item.dataset.itemDownloadUrl; }
        inspectorActions.hidden = false;

        const url = new URL(window.location.href);
        if (kind === 'file') url.searchParams.set('file_id', item.dataset.itemId || '');
        else url.searchParams.delete('file_id');
        window.history.replaceState(window.history.state, '', url);
    };

    const readClipboard = () => {
        for (const storage of ['localStorage', 'sessionStorage']) {
            try {
                const value = JSON.parse(window[storage].getItem(clipboardKey) || 'null');
                if (value && ['copy', 'move'].includes(value.operation) && Array.isArray(value.items) && value.items.length) return value;
            } catch (_) {}
        }
        return null;
    };
    const saveClipboard = (value) => {
        let saved = false;
        for (const storage of ['localStorage', 'sessionStorage']) {
            try {
                if (value) window[storage].setItem(clipboardKey, JSON.stringify(value));
                else window[storage].removeItem(clipboardKey);
                saved = true;
            } catch (_) {}
        }
        if (!saved) throw new Error('Browser storage is unavailable. Allow site storage to use Copy, Cut, and Paste.');
    };
    const refreshClipboardStatus = () => {
        const clipboard = readClipboard();
        const valid = clipboard && Array.isArray(clipboard.items) && clipboard.items.length;
        if (clipboardStatus) clipboardStatus.textContent = valid ? `${clipboard.items.length} item${clipboard.items.length === 1 ? '' : 's'} ${clipboard.operation === 'copy' ? 'copied' : 'cut'}` : 'No clipboard items';
        document.querySelectorAll('[data-toolbar-paste], [data-context-paste]').forEach((button) => { button.disabled = !valid || (clipboard.operation !== 'copy' && Number(clipboard.libraryId) !== libraryId) || !writable; });
        return valid ? clipboard : null;
    };

    const refreshSelection = () => {
        const selected = selectedItems();
        countNodes.forEach((node) => { node.textContent = String(selected.length); });
        if (bulkActions) bulkActions.hidden = selected.length === 0;
        fileManager.querySelectorAll('[data-bulk-move], [data-bulk-delete]').forEach((button) => { button.disabled = selected.length === 0 || !writable; });
        fileManager.querySelectorAll('[data-toolbar-cut]').forEach((button) => { button.disabled = selected.length === 0 || !writable; });
        fileManager.querySelectorAll('[data-toolbar-copy]').forEach((button) => { button.disabled = selected.length === 0 || !writable; });
        fileManager.querySelectorAll('[data-toolbar-rename], [data-toolbar-properties]').forEach((button) => { button.disabled = selected.length !== 1; });
        fileManager.querySelectorAll('[data-toolbar-download]').forEach((button) => { button.disabled = selected.length !== 1 || !selected[0]?.dataset.itemDownloadUrl; });
        if (selectAllCheckbox) {
            selectAllCheckbox.checked = selected.length > 0 && selected.length === selectionInputs.length;
            selectAllCheckbox.indeterminate = selected.length > 0 && selected.length < selectionInputs.length;
        }
        items.forEach((item) => item.classList.toggle('is-selected', Boolean(item.querySelector('[data-browser-select]')?.checked)));
        if (selected.length === 1) renderInspector(selected[0]);
        else if (selected.length === 0) { activeItem = null; setInspectorEmpty(); }
        else {
            activeItem = selected[0];
            if (inspectorTitle) inspectorTitle.textContent = `${selected.length} items selected`;
            if (inspectorSubtitle) inspectorSubtitle.textContent = 'Multiple selection';
        }
        refreshClipboardStatus();
    };

    const clearSelection = () => {
        selectionInputs.forEach((input) => { input.checked = false; });
        refreshSelection();
    };

    const selectItem = (item, event = {}) => {
        const input = item.querySelector('[data-browser-select]');
        if (!input) return;
        const index = items.indexOf(item);
        if (event.shiftKey && lastSelectedIndex >= 0) {
            if (!event.ctrlKey && !event.metaKey) selectionInputs.forEach((candidate) => { candidate.checked = false; });
            const [start, end] = [lastSelectedIndex, index].sort((a, b) => a - b);
            for (let pointer = start; pointer <= end; pointer++) {
                items[pointer].querySelector('[data-browser-select]').checked = true;
            }
        } else if (event.ctrlKey || event.metaKey) {
            input.checked = !input.checked;
            lastSelectedIndex = index;
        } else {
            selectionInputs.forEach((candidate) => { candidate.checked = false; });
            input.checked = true;
            lastSelectedIndex = index;
        }
        refreshSelection();
    };

    items.forEach((item) => {
        item.addEventListener('click', (event) => {
            if (event.target.closest('details, form, button, input, label.selection-check')) return;
            const link = event.target.closest('[data-item-link]');
            if (link) event.preventDefault();
            selectItem(item, event);
        });
        item.addEventListener('dblclick', (event) => {
            if (event.target.closest('details, form, button, input, label.selection-check')) return;
            event.preventDefault();
            const kind = item.dataset.itemKind || '';
            const destination = kind === 'model'
                ? item.dataset.itemPropertiesUrl
                : (item.dataset.itemDoubleClickUrl || item.dataset.itemOpenUrl);
            if (destination) {
                persistNavigationState({ selected: [item.dataset.itemReference] });
                window.location.assign(destination);
            }
        });
        item.querySelector('[data-browser-select]')?.addEventListener('change', () => {
            lastSelectedIndex = items.indexOf(item);
            refreshSelection();
        });
        item.querySelector('[data-context-cut]')?.addEventListener('click', () => { if (!item.querySelector('[data-browser-select]')?.checked) selectItem(item); writeClipboard('move'); });
        item.querySelector('[data-context-copy]')?.addEventListener('click', () => { if (!item.querySelector('[data-browser-select]')?.checked) selectItem(item); writeClipboard('copy'); });
        item.querySelector('[data-context-rename]')?.addEventListener('click', () => { selectItem(item); openRenameDialog(); });
    });

    fileManager.addEventListener('click', (event) => {
        const link = event.target.closest('a.context-properties, a[href*="page=file"], a[href*="page=model"]');
        if (link && !link.closest('[data-item-link]')) persistNavigationState();
    }, true);

    selectAllCheckbox?.addEventListener('change', () => {
        selectionInputs.forEach((input) => { input.checked = selectAllCheckbox.checked; });
        refreshSelection();
    });
    fileManager.querySelectorAll('[data-select-all-items]').forEach((button) => button.addEventListener('click', () => {
        selectionInputs.forEach((input) => { input.checked = true; });
        refreshSelection();
        button.closest('details')?.removeAttribute('open');
    }));
    fileManager.querySelectorAll('[data-clear-selection]').forEach((button) => button.addEventListener('click', () => {
        clearSelection();
        button.closest('details')?.removeAttribute('open');
    }));

    const submitBulk = (operation, values, destinationPath = currentPath, destinationModelId = currentModelId) => {
        if (!bulkForm || !values.length) return;
        bulkForm.elements.operation.value = operation;
        bulkForm.elements.selected_items.value = JSON.stringify(values);
        bulkForm.elements.destination_path.value = destinationPath;
        bulkForm.elements.destination_model_id.value = String(destinationModelId || 0);
        bulkForm.submit();
    };

    const writeClipboard = (operation) => {
        const values = selectedValues();
        if (!values.length || !writable) return;
        try {
            saveClipboard({ operation, libraryId, items: values, createdAt: Date.now() });
            refreshClipboardStatus();
            closeContextMenus();
            document.querySelectorAll('.desktop-menu[open]').forEach(menu => menu.removeAttribute('open'));
            showToast(`${values.length} item${values.length === 1 ? '' : 's'} ${operation === 'copy' ? 'copied' : 'cut'}. Open the destination folder and choose Paste.`);
        } catch (error) { showToast(error.message, { error: true }); }
    };

    let pasteInProgress = false;
    const pasteClipboard = async (destinationPath = currentPath, destinationModelId = currentModelId) => {
        const clipboard = refreshClipboardStatus();
        if (!clipboard || !writable || pasteInProgress) return;
        if (clipboard.operation !== 'copy' && Number(clipboard.libraryId) !== libraryId) {
            showToast('Cut items can only be moved within the same library. Use Copy for another library.', { error: true });
            return;
        }
        closeContextMenus();
        const operation = clipboard.operation === 'copy' ? 'copy' : 'move';
        if (!window.confirm(`${operation === 'copy' ? 'Copy' : 'Move'} ${clipboard.items.length} item${clipboard.items.length === 1 ? '' : 's'} into this folder?`)) return;
        pasteInProgress = true;
        const progress = showToast(operation === 'copy' ? 'Copying items… Large folders may take a while.' : 'Moving items…');
        window.clearTimeout(progress._dismissTimer);
        try {
            if (!bulkForm) throw new Error('File Manager could not prepare Paste. Refresh the page and try again.');
            const data = new FormData(bulkForm);
            data.set('action', 'bulk_browser_action');
            data.set('source_library_id', String(clipboard.libraryId));
            data.set('operation', operation);
            data.set('selected_items', JSON.stringify(clipboard.items));
            data.set('destination_path', destinationPath);
            data.set('destination_model_id', String(destinationModelId || 0));
            const response = await fetch(window.location.href, {
                method: 'POST', body: data, credentials: 'same-origin',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            });
            const result = await response.json().catch(() => { throw new Error('The server did not return a valid Paste result. Check the destination before retrying; a large copy may still be running.'); });
            const details = Array.isArray(result.errors) ? result.errors.join(' ') : '';
            if (!response.ok || result.status !== 'ok') throw new Error([result.message || 'Paste failed.', details].filter(Boolean).join(' '));
            if (operation === 'move') {
                const successful = new Set(result.successful_items || []);
                const remaining = result.errors?.length ? clipboard.items.filter(value => !successful.has(value)) : [];
                saveClipboard(remaining.length ? { ...clipboard, items: remaining } : null);
            }
            refreshClipboardStatus();
            refreshCurrentFolder({ toast: { message: [result.message, details].filter(Boolean).join(' ') } });
        } catch (error) {
            showToast(error.message || 'Paste failed. Please try again.', { error: true });
        } finally {
            pasteInProgress = false;
            if (!progress.classList.contains('error')) progress.remove();
        }
    };
    window.addEventListener('storage', refreshClipboardStatus);

    const showFolderProperties = async (path) => {
        const dialog = document.createElement('dialog');
        dialog.className = 'folder-properties-dialog';
        const heading = document.createElement('h2');
        heading.textContent = 'Folder properties';
        const content = document.createElement('div');
        content.textContent = 'Calculating folder and subfolder sizes…';
        const close = document.createElement('button');
        close.type = 'button'; close.className = 'button secondary'; close.textContent = 'Close';
        close.onclick = () => dialog.close();
        const abort = new AbortController();
        dialog.addEventListener('close', () => { abort.abort(); dialog.remove(); });
        dialog.append(heading, content, close); document.body.append(dialog); dialog.showModal();
        try {
            const query = new URLSearchParams({library_id: String(libraryId), path});
            const response = await fetch(`folder-properties.php?${query}`, {signal: abort.signal, headers: {Accept: 'application/json'}});
            const result = await response.json();
            if (!response.ok || result.status !== 'ok') throw new Error(result.message || 'Unable to read folder properties.');
            heading.textContent = `${result.name} — Properties`;
            content.replaceChildren(renderFolderStorageProperties(result));
        } catch (error) { if (error.name !== 'AbortError') content.textContent = error.message; }
    };

    const createTreeFolder = (parentPath) => {
        const dialog = document.createElement('dialog');
        dialog.innerHTML = '<form class="dialog-form" novalidate><h2>Create New Folder</h2><p data-parent></p><label>Folder name<input name="name" autofocus required aria-describedby="tree-folder-error"></label><p id="tree-folder-error" role="alert" hidden></p><div class="dialog-actions"><button type="button" class="button secondary">Cancel</button><button type="submit" class="button primary">Create folder</button></div></form>';
        dialog.querySelector('[data-parent]').textContent = `Inside: ${parentPath || 'Library root'}`;
        dialog.querySelector('[type="button"]').onclick = () => dialog.close();
        dialog.addEventListener('close', () => dialog.remove());
        dialog.querySelector('form').onsubmit = async event => {
            event.preventDefault();
            const submit = dialog.querySelector('[type="submit"]');
            if (submit.disabled) return;
            submit.disabled = true;
            const error = dialog.querySelector('[role="alert"]'); error.hidden = true;
            try {
                const data = new FormData(bulkForm);
                data.set('action', 'create_category'); data.set('parent_path', parentPath);
                data.set('name', dialog.querySelector('input').value);
                const response = await fetch(window.location.href, {method: 'POST', body: data, headers: {Accept: 'application/json'}});
                const result = await response.json();
                if (!response.ok || result.status !== 'ok') throw new Error(result.message || 'Unable to create folder.');
                dialog.close(); refreshCurrentFolder({toast: {message: 'Folder created.'}});
            } catch (exception) { error.textContent = exception.message; error.hidden = false; dialog.querySelector('input').focus(); }
            finally { submit.disabled = false; }
        };
        document.body.append(dialog); dialog.showModal();
    };

    const treeMenu = document.createElement('div');
    treeMenu.hidden = true;
    treeMenu.innerHTML = '<div class="context-menu-links" role="menu" aria-label="Folder actions"></div>';
    document.body.append(treeMenu);
    shell?.querySelectorAll('.folder-tree-link:not(.trash-tree-link)').forEach(link => {
        link.addEventListener('contextmenu', event => {
            event.preventDefault(); event.stopPropagation(); closeContextMenus();
            const path = new URL(link.href, window.location.href).searchParams.get('path') || '';
            const id = Number(link.closest('[data-folder-tree-node]')?.dataset.dragId || 0);
            const panel = treeMenu.querySelector('.context-menu-links'); panel.replaceChildren();
            const add = (label, callback, disabled = false) => {
                const button = document.createElement('button'); button.type = 'button'; button.role = 'menuitem';
                button.textContent = label; button.disabled = disabled;
                button.onclick = () => { closeContextMenus(); callback(); };
                panel.append(button);
            };
            add('Create New Folder', () => createTreeFolder(path), !writable || !bulkForm);
            for (const [label, operation] of [['Cut', 'move'], ['Copy', 'copy']]) {
                add(label, () => {
                    try {
                        saveClipboard({operation, libraryId, items: [`category:${id}`], createdAt: Date.now()});
                        refreshClipboardStatus();
                        showToast(`Folder ${operation === 'copy' ? 'copied' : 'cut'}. Right-click the destination folder and choose Paste.`);
                    } catch (error) { showToast(error.message, {error: true}); }
                }, !writable || !id);
            }
            const clipboard = readClipboard();
            add('Paste', () => pasteClipboard(path, 0), !writable || !clipboard || (clipboard.operation !== 'copy' && Number(clipboard.libraryId) !== libraryId));
            add('Delete', async () => {
                if (!window.confirm(`Move “${path}” and all its contents to Trash?`)) return;
                try {
                    const data = new FormData(bulkForm);
                    data.set('operation', 'trash'); data.set('selected_items', JSON.stringify([`category:${id}`]));
                    const response = await fetch(window.location.href, {method: 'POST', body: data, headers: {Accept: 'application/json'}});
                    const result = await response.json();
                    if (!response.ok || result.status !== 'ok') throw new Error([result.message, ...(result.errors || [])].join(' '));
                    if (currentPath === path || currentPath.startsWith(path + '/')) {
                        const url = new URL(window.location.href); url.searchParams.set('path', path.includes('/') ? path.slice(0, path.lastIndexOf('/')) : '');
                        url.searchParams.delete('model_id'); url.searchParams.delete('file_id');
                        persistNavigationState(); window.location.assign(url.toString());
                    } else refreshCurrentFolder({toast: {message: result.message}});
                } catch (error) { showToast(error.message, {error: true}); }
            }, !writable || !id || !bulkForm);
            add('Properties', () => showFolderProperties(path));
            positionContextMenu(treeMenu, event.clientX, event.clientY);
        });
    });

    const openRenameDialog = () => {
        const selected = selectedItems();
        if (selected.length !== 1 || !renameDialog || !renameForm || !writable) return;
        const item = selected[0];
        renameForm.elements.item_kind.value = item.dataset.itemKind || '';
        renameForm.elements.item_id.value = item.dataset.itemId || '';
        const input = renameDialog.querySelector('[data-rename-input]');
        if (input) { input.value = item.dataset.itemName || ''; window.setTimeout(() => { input.focus(); input.select(); }, 30); }
        const errorBox = renameDialog.querySelector('#rename-item-error');
        if (errorBox) { errorBox.hidden = true; errorBox.textContent = ''; }
        renameDialog.showModal();
    };

    renameForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        const selected = selectedItems();
        if (selected.length !== 1) return;
        const item = selected[0];
        const submitButton = renameForm.querySelector('button[type="submit"], button:not([type])');
        if (submitButton?.disabled) return;
        if (submitButton) submitButton.disabled = true;
        try {
            const response = await fetch(window.location.href, {
                method: 'POST', body: new FormData(renameForm), credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
            });
            const payload = await response.json().catch(() => {
                throw new Error('The server returned an unexpected response. Refresh the page and sign in again if prompted, then check the folder name before retrying.');
            });
            if (!response.ok || payload?.status !== 'ok') throw new Error(payload?.message || `Rename failed (${response.status}).`);
            const newName = payload.name || renameForm.elements.new_name.value;
            item.dataset.itemName = newName;
            item.querySelector('[data-item-link] strong')?.replaceChildren(document.createTextNode(newName));
            item.querySelector('[data-context-actions] summary')?.setAttribute('aria-label', `Actions for ${newName}`);
            if (inspectorTitle && activeItem === item) inspectorTitle.textContent = newName;
            renameDialog.close();
            // Refresh every folder link and drag/drop target after a path change.
            if (item.dataset.itemKind !== 'file') {
                persistNavigationState();
                window.location.reload();
            }
        } catch (error) {
            const errorBox = renameDialog.querySelector('#rename-item-error');
            if (errorBox) { errorBox.textContent = error instanceof Error ? error.message : 'Rename failed.'; errorBox.hidden = false; }
        } finally {
            if (submitButton) submitButton.disabled = false;
        }
    });

    fileManager.querySelectorAll('[data-toolbar-cut]').forEach((button) => button.addEventListener('click', () => writeClipboard('move')));
    fileManager.querySelectorAll('[data-toolbar-copy]').forEach((button) => button.addEventListener('click', () => writeClipboard('copy')));
    document.querySelectorAll('[data-toolbar-paste], [data-context-paste]').forEach((button) => button.addEventListener('click', () => pasteClipboard()));
    fileManager.querySelectorAll('[data-toolbar-rename]').forEach((button) => button.addEventListener('click', openRenameDialog));
    fileManager.querySelectorAll('[data-toolbar-properties]').forEach((button) => button.addEventListener('click', () => {
        const selected = selectedItems();
        if (selected.length === 1 && selected[0].dataset.itemPropertiesUrl) {
            persistNavigationState({ selected: [selected[0].dataset.itemReference] });
            window.location.assign(selected[0].dataset.itemPropertiesUrl);
        } else if (selected.length === 1) renderInspector(selected[0]);
    }));
    fileManager.querySelectorAll('[data-toolbar-download]').forEach((button) => button.addEventListener('click', () => {
        const selected = selectedItems();
        if (selected.length === 1 && selected[0].dataset.itemDownloadUrl) window.location.assign(selected[0].dataset.itemDownloadUrl);
    }));
    fileManager.querySelectorAll('[data-bulk-delete]').forEach((button) => button.addEventListener('click', () => {
        const selected = selectedValues();
        if (!selected.length || !writable) return;
        if (!window.confirm(`Move ${selected.length} selected item${selected.length === 1 ? '' : 's'} to Trash?`)) return;
        submitBulk('trash', selected, currentPath, currentModelId);
    }));
    fileManager.querySelectorAll('[data-bulk-move]').forEach((button) => button.addEventListener('click', () => {
        if (!selectedValues().length || !bulkMoveDialog || !writable) return;
        bulkMoveDialog.showModal();
        button.closest('details')?.removeAttribute('open');
    }));
    bulkMoveDialog?.querySelector('[data-confirm-bulk-move]')?.addEventListener('click', () => {
        const selected = selectedValues();
        if (!selected.length) return;
        const destination = bulkMoveDialog.querySelector('[data-bulk-destination]')?.value || '';
        const conflict = bulkMoveDialog.querySelector('[data-bulk-conflict]')?.value || 'rename';
        if (bulkForm) bulkForm.elements.conflict_mode.value = conflict;
        submitBulk('move', selected, destination, 0);
    });

    const paneStateKey = `printpilot.fileManager.layout.v2:${document.body.dataset.userId || '0'}`;
    const legacyPaneStateKey = 'printpilot.fileManager.layout.v1';
    const clampNumber = (value, minimum, maximum, fallback) => {
        const number = Number(value);
        return Number.isFinite(number) ? Math.max(minimum, Math.min(maximum, number)) : fallback;
    };
    const defaultPaneState = () => ({
        leftWidth: 248,
        rightWidth: 360,
        folderCollapsed: false,
        inspectorCollapsed: false,
    });
    let paneState = defaultPaneState();
    try {
        const parsed = JSON.parse(window.localStorage.getItem(paneStateKey) || 'null');
        if (parsed && typeof parsed === 'object') paneState = { ...paneState, ...parsed };
    } catch (_) {
        paneState = defaultPaneState();
    }
    const normalizePaneState = () => {
        const viewport = Math.max(700, window.innerWidth || 1200);
        paneState.leftWidth = clampNumber(paneState.leftWidth, 180, Math.min(460, viewport * 0.34), 248);
        paneState.rightWidth = clampNumber(paneState.rightWidth, 280, Math.min(520, viewport * 0.38), 360);
        paneState.folderCollapsed = paneState.folderCollapsed === true;
        paneState.inspectorCollapsed = paneState.inspectorCollapsed === true;
        if (shell) {
            const shellWidth = shell.getBoundingClientRect().width || viewport;
            const minimumFileWidth = Math.min(520, Math.max(330, shellWidth * 0.42));
            let used = (paneState.folderCollapsed ? 0 : paneState.leftWidth) + (paneState.inspectorCollapsed ? 0 : paneState.rightWidth) + 10;
            if (shellWidth - used < minimumFileWidth && !paneState.inspectorCollapsed) {
                paneState.rightWidth = Math.max(280, paneState.rightWidth - (minimumFileWidth - (shellWidth - used)));
                used = (paneState.folderCollapsed ? 0 : paneState.leftWidth) + paneState.rightWidth + 10;
            }
            if (shellWidth - used < minimumFileWidth && !paneState.folderCollapsed) {
                paneState.leftWidth = Math.max(180, paneState.leftWidth - (minimumFileWidth - (shellWidth - used)));
            }
        }
    };
    const savePaneState = () => {
        normalizePaneState();
        try { window.localStorage.setItem(paneStateKey, JSON.stringify(paneState)); } catch (_) {}
    };
    const updatePaneToggles = () => {
        const folderCollapsed = shell?.classList.contains('folder-pane-collapsed') === true;
        const inspectorCollapsed = shell?.classList.contains('inspector-collapsed') === true;
        shell?.querySelectorAll('[data-toggle-folder-pane]').forEach((button) => {
            button.setAttribute('aria-label', folderCollapsed ? 'Show folder pane' : 'Hide folder pane');
            button.setAttribute('title', folderCollapsed ? 'Show folders' : 'Hide folders');
        });
        shell?.querySelectorAll('[data-toggle-inspector]').forEach((button) => {
            button.setAttribute('aria-label', inspectorCollapsed ? 'Show preview and properties pane' : 'Hide preview and properties pane');
            button.setAttribute('title', inspectorCollapsed ? 'Show preview and properties' : 'Hide preview and properties');
        });
    };
    const applyPaneState = () => {
        if (!shell) return;
        normalizePaneState();
        shell.style.setProperty('--folder-pane-width', `${Math.round(paneState.leftWidth)}px`);
        shell.style.setProperty('--inspector-width', `${Math.round(paneState.rightWidth)}px`);
        shell.classList.toggle('folder-pane-collapsed', paneState.folderCollapsed);
        shell.classList.toggle('inspector-collapsed', paneState.inspectorCollapsed);
        updatePaneToggles();
    };
    const resetPaneState = () => {
        paneState = defaultPaneState();
        try {
            window.localStorage.removeItem(paneStateKey);
            window.localStorage.removeItem(legacyPaneStateKey);
        } catch (_) {}
        applyPaneState();
        savePaneState();
    };
    applyPaneState();
    shell?.querySelectorAll('[data-toggle-folder-pane]').forEach((button) => button.addEventListener('click', () => {
        paneState.folderCollapsed = !shell.classList.contains('folder-pane-collapsed');
        applyPaneState();
        savePaneState();
    }));
    shell?.querySelectorAll('[data-toggle-inspector]').forEach((button) => button.addEventListener('click', () => {
        paneState.inspectorCollapsed = !shell.classList.contains('inspector-collapsed');
        applyPaneState();
        savePaneState();
    }));
    shell?.querySelectorAll('[data-reset-file-manager-layout]').forEach((button) => button.addEventListener('click', resetPaneState));
    window.addEventListener('resize', () => {
        applyPaneState();
        savePaneState();
    });
    shell?.querySelectorAll('[data-pane-resizer]').forEach((resizer) => {
        resizer.addEventListener('pointerdown', (event) => {
            event.preventDefault();
            resizer.setPointerCapture(event.pointerId);
            const side = resizer.dataset.paneResizer;
            const startX = event.clientX;
            const startWidth = side === 'left'
                ? shell.querySelector('[data-folder-pane]')?.getBoundingClientRect().width || paneState.leftWidth
                : shell.querySelector('[data-file-inspector]')?.getBoundingClientRect().width || paneState.rightWidth;
            const move = (moveEvent) => {
                const delta = moveEvent.clientX - startX;
                const requested = side === 'left' ? startWidth + delta : startWidth - delta;
                if (side === 'left') paneState.leftWidth = requested;
                else paneState.rightWidth = requested;
                applyPaneState();
            };
            const end = () => {
                resizer.removeEventListener('pointermove', move);
                resizer.removeEventListener('pointerup', end);
                resizer.removeEventListener('pointercancel', end);
                savePaneState();
            };
            resizer.addEventListener('pointermove', move);
            resizer.addEventListener('pointerup', end);
            resizer.addEventListener('pointercancel', end);
        });
    });

    fileManager.querySelectorAll('.column-resize-handle').forEach((handle) => {
        handle.addEventListener('pointerdown', (event) => {
            event.preventDefault();
            event.stopPropagation();
            const column = handle.parentElement;
            const table = handle.closest('[data-resizable-columns]');
            if (!column || !table) return;
            const startX = event.clientX;
            const startWidth = column.getBoundingClientRect().width;
            const variable = column.classList.contains('column-name') ? '--name-column' : (column.classList.contains('column-type') ? '--type-column' : '--size-column');
            handle.setPointerCapture(event.pointerId);
            const move = (moveEvent) => table.style.setProperty(variable, `${Math.max(90, startWidth + moveEvent.clientX - startX)}px`);
            const end = () => {
                handle.removeEventListener('pointermove', move);
                handle.removeEventListener('pointerup', end);
                handle.removeEventListener('pointercancel', end);
            };
            handle.addEventListener('pointermove', move);
            handle.addEventListener('pointerup', end);
            handle.addEventListener('pointercancel', end);
        });
    });

    document.addEventListener('keydown', (event) => {
        const tag = event.target instanceof HTMLElement ? event.target.tagName : '';
        const typing = ['INPUT', 'TEXTAREA', 'SELECT'].includes(tag) || event.target?.isContentEditable;
        if (typing && !(event.key === 'Escape')) return;
        if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'a') { event.preventDefault(); selectionInputs.forEach((input) => { input.checked = true; }); refreshSelection(); }
        else if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'c') { event.preventDefault(); writeClipboard('copy'); }
        else if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'x') { event.preventDefault(); writeClipboard('move'); }
        else if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'v') { event.preventDefault(); pasteClipboard(); }
        else if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 'f') { event.preventDefault(); fileManager.querySelector('.file-manager-search input[name="q"]')?.focus(); }
        else if (event.key === 'F2') { event.preventDefault(); openRenameDialog(); }
        else if (event.key === 'Delete') { event.preventDefault(); fileManager.querySelector('[data-bulk-delete]:not([disabled])')?.click(); }
        else if (event.key === 'F5') { event.preventDefault(); window.location.reload(); }
        else if (event.altKey && event.key === 'ArrowLeft') { event.preventDefault(); window.history.back(); }
        else if (event.altKey && event.key === 'ArrowRight') { event.preventDefault(); window.history.forward(); }
        else if (event.altKey && event.key === 'ArrowUp') { event.preventDefault(); window.location.assign(fileManager.querySelector('.navigation-buttons a[title="Up one folder"]')?.href || window.location.href); }
        else if (event.key === 'Escape') { clearSelection(); document.querySelectorAll('dialog[open]').forEach((dialog) => dialog.close()); }
    });

    if (pendingNavigationState && Date.now() - Number(pendingNavigationState.storedAt || 0) < 120000) {
        const selectedReferences = Array.isArray(pendingNavigationState.selected) ? pendingNavigationState.selected : [];
        selectionInputs.forEach((input) => { input.checked = selectedReferences.includes(input.value); });
        const highlightPaths = Array.isArray(pendingNavigationState.highlightPaths) ? pendingNavigationState.highlightPaths : [];
        items.forEach((item) => {
            const highlighted = highlightPaths.includes(item.dataset.itemRelativePath || '');
            item.classList.toggle('recently-uploaded', highlighted);
            if (highlighted) window.setTimeout(() => item.classList.remove('recently-uploaded'), 6000);
        });
        window.requestAnimationFrame(() => {
            if (fileContent) fileContent.scrollTop = Number(pendingNavigationState.contentScrollTop || 0);
            if (treeScroll) treeScroll.scrollTop = Number(pendingNavigationState.treeScrollTop || 0);
            window.scrollTo({ top: Number(pendingNavigationState.windowY || 0), behavior: 'instant' });
        });
        const toast = pendingNavigationState.toast;
        if (toast?.message) {
            const undoToken = String(toast.undoToken || '');
            showToast(String(toast.message), undoToken ? {
                actionLabel: 'Undo',
                onAction: async () => {
                    try {
                        const data = new FormData(browserDragForm);
                        data.set('action', 'undo_browser_move');
                        data.set('undo_token', undoToken);
                        const response = await fetch(window.location.href, {
                            method: 'POST', body: data, credentials: 'same-origin',
                            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                        });
                        const payload = await response.json().catch(() => null);
                        if (!response.ok || payload?.status !== 'ok') throw new Error(payload?.message || 'Unable to undo the move.');
                        refreshCurrentFolder({ toast: { message: payload.message || 'Move undone.' } });
                    } catch (error) {
                        showToast(error instanceof Error ? error.message : 'Unable to undo the move.', { error: true });
                    }
                },
            } : {});
        }
    }
    refreshSelection();
    refreshClipboardStatus();
    document.documentElement.dataset.printpilotFileManagerReady = '1';
}


// Right-click menus are moved to a document-body portal so transformed File Manager
// panes cannot change the coordinate system used by position: fixed.
const contextMenus = Array.from(document.querySelectorAll('[data-context-actions]'));
let activeContextPortal = null;

const restoreContextPortal = () => {
    if (!activeContextPortal) return;
    const { menu, panel, placeholder } = activeContextPortal;
    panel.classList.remove('context-menu-portal');
    panel.removeAttribute('style');
    if (placeholder?.parentNode) {
        placeholder.replaceWith(panel);
    } else {
        menu.append(panel);
    }
    menu.open = false;
    menu.classList.remove('context-open');
    activeContextPortal = null;
};

const closeContextMenus = () => {
    restoreContextPortal();
    contextMenus.forEach((menu) => {
        menu.open = false;
        menu.classList.remove('context-open');
    });
};

const positionContextMenu = (menu, clientX, clientY) => {
    closeContextMenus();
    const panel = menu.querySelector(':scope > .context-menu-links');
    if (!panel) return;

    const placeholder = document.createComment('printpilot-context-menu');
    panel.replaceWith(placeholder);
    document.body.append(panel);
    panel.classList.add('context-menu-portal');
    panel.style.visibility = 'hidden';
    panel.style.left = '0px';
    panel.style.top = '0px';
    menu.open = true;
    menu.classList.add('context-open');
    activeContextPortal = { menu, panel, placeholder };

    window.requestAnimationFrame(() => {
        if (!activeContextPortal || activeContextPortal.panel !== panel) return;
        const margin = 8;
        const gap = 7;
        const rect = panel.getBoundingClientRect();
        let left = Number(clientX) + gap;
        let top = Number(clientY) + gap;

        if (left + rect.width > window.innerWidth - margin) {
            left = Number(clientX) - rect.width - gap;
        }
        if (top + rect.height > window.innerHeight - margin) {
            top = Number(clientY) - rect.height - gap;
        }

        left = Math.max(margin, Math.min(left, window.innerWidth - rect.width - margin));
        top = Math.max(margin, Math.min(top, window.innerHeight - rect.height - margin));
        panel.style.left = `${Math.round(left)}px`;
        panel.style.top = `${Math.round(top)}px`;
        panel.style.visibility = 'visible';
        panel.querySelector('a, button')?.focus({ preventScroll: true });
    });
};

document.querySelectorAll('[data-context-item]').forEach((item) => {
    const menu = item.querySelector('[data-context-actions]');
    if (!menu) return;

    item.addEventListener('contextmenu', (event) => {
        if (event.target.closest('input, textarea, select')) return;
        event.preventDefault();
        if (!item.querySelector('[data-browser-select]')?.checked) item.dispatchEvent(new MouseEvent('click', {
            bubbles: true,
            ctrlKey: event.ctrlKey,
            metaKey: event.metaKey,
        }));
        positionContextMenu(menu, event.clientX, event.clientY);
    });

    const summary = menu.querySelector(':scope > summary');
    summary?.addEventListener('click', (event) => {
        event.preventDefault();
        event.stopPropagation();
        if (activeContextPortal?.menu === menu) {
            closeContextMenus();
            return;
        }
        const rect = summary.getBoundingClientRect();
        const anchorX = Math.min(rect.right, window.innerWidth - 8);
        const anchorY = Math.min(rect.bottom, window.innerHeight - 8);
        positionContextMenu(menu, anchorX, anchorY);
    });
});

document.addEventListener('click', (event) => {
    const target = event.target;
    if (activeContextPortal?.panel.contains(target)) return;
    if (target instanceof Element && target.closest('[data-context-actions]')) return;
    closeContextMenus();
});
document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') closeContextMenus();
});
window.addEventListener('resize', closeContextMenus);
window.addEventListener('scroll', closeContextMenus, true);
window.addEventListener('pagehide', closeContextMenus);

document.querySelectorAll('[data-return-to-file-manager]').forEach((link) => {
    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !document.querySelector('dialog[open]')) {
            event.preventDefault();
            window.location.assign(link.href);
        }
    });
});

async function filesFromEntry(entry, prefix = '') {
    if (entry.isFile) {
        return new Promise((resolve, reject) => entry.file(
            (file) => resolve([{ file, path: `${prefix}${file.name}` }]),
            reject,
        ));
    }
    if (!entry.isDirectory) return [];
    const reader = entry.createReader();
    const entries = [];
    while (true) {
        const batch = await new Promise((resolve, reject) => reader.readEntries(resolve, reject));
        if (!batch.length) break;
        entries.push(...batch);
    }
    const nested = await Promise.all(entries.map((child) => filesFromEntry(child, `${prefix}${entry.name}/`)));
    return nested.flat();
}

async function collectDroppedFiles(dataTransfer) {
    const transferItems = Array.from(dataTransfer?.items || []);
    const entries = transferItems.map((item) => item.webkitGetAsEntry?.()).filter(Boolean);
    if (entries.length) {
        const groups = await Promise.all(entries.map((entry) => filesFromEntry(entry)));
        return groups.flat();
    }
    return Array.from(dataTransfer?.files || []).map((file) => ({
        file,
        path: file.webkitRelativePath || file.name,
    }));
}

function inferDroppedModelName(items) {
    if (!items.length) return 'Uploaded model';
    const normalizedPaths = items.map((item) => String(item.path || item.file?.name || '').replace(/^\/+/, ''));
    const topFolders = normalizedPaths
        .filter((path) => path.includes('/'))
        .map((path) => path.split('/')[0]);
    if (topFolders.length === normalizedPaths.length && new Set(topFolders).size === 1) {
        return topFolders[0];
    }
    const preferred = items.find((item) => /\.(3mf|stl|obj|ply|glb|gltf)$/i.test(item.file?.name || '')) || items[0];
    return String(preferred.file?.name || 'Uploaded model').replace(/\.[^.]+$/, '') || 'Uploaded model';
}

function setupUploadForm(form) {
    const kind = form.dataset.uploadKind || 'model';
    const dropZone = form.querySelector('[data-upload-drop-zone]');
    const fileInput = form.querySelector('[data-file-input]');
    const folderInput = form.querySelector('[data-folder-input]');
    const queue = form.querySelector('[data-upload-queue]');
    const progress = form.querySelector('[data-upload-progress]');
    const progressBar = form.querySelector('[data-upload-progress-bar]');
    const status = form.querySelector('[data-upload-status]');
    const submit = form.querySelector('[data-upload-submit]');
    const cancel = form.querySelector('[data-upload-cancel]');
    let selected = [];
    let request = null;
    let autoStartTimer = null;
    let silentMode = false;
    let conflictMode = 'prompt';

    const setStatus = (message, error = false) => {
        if (status) {
            status.textContent = message;
            status.classList.toggle('error', error);
        }
        if (silentMode && kind === 'files' && message && window.printpilotShowToast) {
            window.printpilotShowToast(message, { error });
        }
    };

    const setBusy = (busy) => {
        if (submit) submit.disabled = busy;
        if (cancel) cancel.hidden = !busy;
        form.querySelectorAll('[data-queue-remove]').forEach((button) => { button.disabled = busy; });
    };

    const resetProgress = () => {
        if (progress) progress.hidden = true;
        if (progressBar) progressBar.style.width = '0%';
    };

    const render = () => {
        if (!queue) return;
        queue.hidden = selected.length === 0;
        queue.innerHTML = '';
        selected.forEach((item, index) => {
            const row = document.createElement('div');
            row.className = 'upload-queue-row';
            row.dataset.queueIndex = String(index);
            const label = document.createElement('div');
            const strong = document.createElement('strong');
            const small = document.createElement('small');
            strong.textContent = item.path;
            const sizeLabel = `${(item.file.size / 1024 / 1024).toFixed(item.file.size > 1024 * 1024 ? 1 : 3)} MB`;
            small.textContent = item.state ? `${sizeLabel} · ${item.state}${item.message ? `: ${item.message}` : ''}` : sizeLabel;
            row.classList.toggle('upload-row-failed', item.state === 'failed');
            row.classList.toggle('upload-row-complete', item.state === 'uploaded');
            row.classList.toggle('upload-row-skipped', item.state === 'skipped');
            label.append(strong, small);
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'icon-button';
            remove.dataset.queueRemove = '1';
            remove.textContent = '×';
            remove.title = 'Remove from upload';
            remove.disabled = request !== null;
            remove.addEventListener('click', () => {
                selected.splice(index, 1);
                render();
            });
            row.append(label, remove);
            queue.append(row);
        });
        const modelName = form.querySelector('[data-model-name]');
        if (kind === 'model' && modelName && !modelName.value && selected.length) {
            const firstPath = selected[0].path.split('/');
            const suggested = firstPath.length > 1 ? firstPath[0] : selected[0].file.name.replace(/\.[^.]+$/, '');
            modelName.value = suggested;
        }
    };

    const scheduleAutomaticPackageUpload = () => {
        if (kind !== 'package' || !selected.length || request !== null) return;
        window.clearTimeout(autoStartTimer);
        autoStartTimer = window.setTimeout(() => {
            if (selected.length && request === null) form.requestSubmit();
        }, 50);
    };

    const validateAndSet = (items, autoStartPackage = false) => {
        const unique = new Map();
        items.forEach((item) => unique.set(`${item.path}:${item.file.size}:${item.file.lastModified}`, item));
        const next = Array.from(unique.values());
        const legacyMaxBytes = Number(form.dataset.maxBytes || 0);
        const maxFileBytes = Number(form.dataset.maxFileBytes || legacyMaxBytes || 0);
        const maxBatchBytes = Number(form.dataset.maxBatchBytes || legacyMaxBytes || 0);
        const maxFiles = Number(form.dataset.maxFiles || 0);
        if (maxFiles > 0 && next.length > maxFiles) {
            setStatus(`The selection contains ${next.length} files, but the server allows ${maxFiles} files per upload.`, true);
            return false;
        }
        const tooLarge = maxFileBytes > 0 ? next.find((item) => item.file.size > maxFileBytes) : null;
        if (tooLarge) {
            setStatus(`${tooLarge.file.name} exceeds the configured per-file limit of ${(maxFileBytes / 1024 / 1024).toFixed(0)} MB.`, true);
            return false;
        }
        const totalBytes = next.reduce((sum, item) => sum + item.file.size, 0);
        if (maxBatchBytes > 0 && totalBytes > maxBatchBytes) {
            setStatus(`The combined selection is ${(totalBytes / 1024 / 1024).toFixed(1)} MB, above the effective request limit of ${(maxBatchBytes / 1024 / 1024).toFixed(0)} MB. Upload fewer files at once or increase post_max_size.`, true);
            return false;
        }
        if (kind === 'package') {
            if (next.length !== 1) {
                setStatus('Choose exactly one PrintPilot package.', true);
                return false;
            }
            if (!next[0].file.name.toLowerCase().endsWith('.tar.gz')) {
                setStatus('The package filename must end in .tar.gz.', true);
                return false;
            }
        }
        selected = next;
        resetProgress();
        setStatus(selected.length
            ? (kind === 'package' ? 'Package selected. Upload is starting…' : `${selected.length} file${selected.length === 1 ? '' : 's'} ready.`)
            : '');
        render();
        if (autoStartPackage) scheduleAutomaticPackageUpload();
        return selected.length > 0;
    };

    form.querySelector('[data-browse-files]')?.addEventListener('click', () => fileInput?.click());
    form.querySelector('[data-browse-folder]')?.addEventListener('click', () => folderInput?.click());
    fileInput?.addEventListener('change', () => {
        silentMode = false;
        conflictMode = 'prompt';
        const accepted = validateAndSet(
            Array.from(fileInput.files || []).map((file) => ({ file, path: file.name })),
            kind === 'package',
        );
        if (!accepted && fileInput) fileInput.value = '';
    });
    folderInput?.addEventListener('change', () => {
        silentMode = false;
        conflictMode = 'prompt';
        validateAndSet(Array.from(folderInput.files || []).map((file) => ({ file, path: file.webkitRelativePath || file.name })));
    });
    dropZone?.addEventListener('click', (event) => {
        if (!event.target.closest('button')) fileInput?.click();
    });
    dropZone?.addEventListener('keydown', (event) => {
        if (event.key === 'Enter' || event.key === ' ') fileInput?.click();
    });
    ['dragenter', 'dragover'].forEach((name) => dropZone?.addEventListener(name, (event) => {
        event.preventDefault();
        dropZone.classList.add('is-file-drop-target');
    }));
    ['dragleave', 'drop'].forEach((name) => dropZone?.addEventListener(name, (event) => {
        event.preventDefault();
        if (name === 'drop' || !dropZone.contains(event.relatedTarget)) dropZone.classList.remove('is-file-drop-target');
    }));
    dropZone?.addEventListener('drop', async (event) => {
        try {
            silentMode = false;
            conflictMode = 'prompt';
            validateAndSet(await collectDroppedFiles(event.dataTransfer), kind === 'package');
        } catch (error) {
            setStatus(error instanceof Error ? error.message : 'Unable to read the dropped folder.', true);
        }
    });

    form.addEventListener('printpilot:upload-items', (event) => {
        const detail = event.detail || {};
        silentMode = detail.silent === true;
        conflictMode = 'prompt';
        const accepted = validateAndSet(Array.isArray(detail.items) ? detail.items : []);
        if (accepted && detail.autoSubmit) {
            window.setTimeout(() => form.requestSubmit(), 30);
        }
    });

    cancel?.addEventListener('click', () => request?.abort());
    form.addEventListener('submit', (event) => {
        event.preventDefault();
        if (request !== null) return;
        if (!selected.length) {
            setStatus(kind === 'package' ? 'Drop or choose a package first.' : 'Drop or choose files first.', true);
            return;
        }

        const data = new FormData(form);
        data.delete('model_files[]');
        data.delete('package_file');
        if (kind !== 'package') {
            selected.forEach((item) => {
                data.append('model_files[]', item.file, item.file.name);
                data.append('upload_paths[]', item.path);
            });
            data.set('conflict_mode', conflictMode);
        } else {
            data.append('package_file', selected[0].file, selected[0].file.name);
        }

        request = new XMLHttpRequest();
        request.open('POST', window.location.href);
        request.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        request.setRequestHeader('Accept', 'application/json');
        if (progress) progress.hidden = false;
        setBusy(true);
        setStatus(kind === 'package' ? 'Uploading package…' : (kind === 'model' ? 'Uploading model files…' : 'Uploading files…'));

        request.upload.addEventListener('progress', (uploadEvent) => {
            if (!uploadEvent.lengthComputable) return;
            const percent = Math.max(0, Math.min(100, (uploadEvent.loaded / uploadEvent.total) * 100));
            if (progressBar) progressBar.style.width = `${percent}%`;
            if (kind === 'package' && percent >= 100) {
                setStatus('Upload complete. Queuing automatic validation…');
            } else {
                setStatus(`${Math.round(percent)}% uploaded`);
            }
        });

        request.addEventListener('load', async () => {
            let payload = null;
            try { payload = JSON.parse(request.responseText); } catch (_) {}
            const responseStatus = request.status;
            request = null;
            if (responseStatus === 409 && payload?.code === 'upload_conflict') {
                setBusy(false);
                const mode = window.printpilotChooseConflictMode
                    ? await window.printpilotChooseConflictMode({ ...payload, allowed_modes: ['replace', 'rename', 'skip', 'cancel'] }, 'upload')
                    : 'cancel';
                if (mode !== 'cancel') {
                    conflictMode = mode;
                    window.setTimeout(() => form.requestSubmit(), 20);
                } else {
                    setStatus('Upload cancelled. No files were changed.');
                    resetProgress();
                }
                return;
            }
            if (responseStatus >= 200 && responseStatus < 300 && payload?.status === 'ok') {
                if (progressBar) progressBar.style.width = '100%';
                if (Array.isArray(payload.results)) {
                    payload.results.forEach((result) => {
                        const item = selected[Number(result.index)];
                        if (!item) return;
                        item.state = result.status || '';
                        item.message = result.message || '';
                    });
                    render();
                }
                if (kind === 'package') {
                    setStatus(payload.message || 'Package uploaded. Validation is running…');
                    window.setTimeout(() => {
                        window.location.assign(new URL(payload.redirect || '?page=packages', window.location.href).toString());
                    }, 150);
                } else {
                    setStatus(payload.message || 'Upload completed. Refreshing the current folder…');
                    const highlightPaths = Array.isArray(payload.uploaded_paths) ? payload.uploaded_paths : [];
                    const delay = payload.indexed === true ? 120 : 1200;
                    window.setTimeout(() => {
                        if (window.printpilotRefreshFileManager) {
                            window.printpilotRefreshFileManager({
                                highlightPaths,
                                toast: { message: payload.message || 'Upload completed.' },
                                selected: [],
                            });
                        } else {
                            window.location.reload();
                        }
                    }, delay);
                }
                return;
            }
            setStatus(payload?.message || `Upload failed (${responseStatus}).`, true);
            setBusy(false);
        });
        request.addEventListener('error', () => {
            request = null;
            setStatus('The upload connection failed. You can retry without selecting the files again.', true);
            setBusy(false);
        });
        request.addEventListener('abort', () => {
            request = null;
            setStatus('Upload cancelled.');
            setBusy(false);
            resetProgress();
        });
        request.send(data);
    });
}


function setupSvgViewer(viewer) {
    const stage = viewer.querySelector('[data-svg-stage]');
    const frame = viewer.querySelector('iframe');
    if (!stage || !frame) return;
    let scale = 1;
    let rotation = 0;
    const apply = () => {
        frame.style.transform = `scale(${scale}) rotate(${rotation}deg)`;
        frame.style.transformOrigin = 'center center';
    };
    viewer.querySelector('[data-svg-zoom-in]')?.addEventListener('click', () => {
        scale = Math.min(8, scale * 1.2);
        apply();
    });
    viewer.querySelector('[data-svg-zoom-out]')?.addEventListener('click', () => {
        scale = Math.max(0.1, scale / 1.2);
        apply();
    });
    viewer.querySelector('[data-svg-fit]')?.addEventListener('click', () => {
        scale = 1;
        rotation = 0;
        apply();
    });
    viewer.querySelector('[data-svg-rotate]')?.addEventListener('click', () => {
        rotation = (rotation + 90) % 360;
        apply();
    });
    viewer.querySelector('[data-svg-fullscreen]')?.addEventListener('click', async () => {
        try {
            if (document.fullscreenElement === viewer) await document.exitFullscreen();
            else await viewer.requestFullscreen();
        } catch (_) {
            if (frame.src) window.open(frame.src, '_blank', 'noopener');
        }
    });
    stage.addEventListener('wheel', (event) => {
        if (!event.ctrlKey) return;
        event.preventDefault();
        scale = Math.max(0.1, Math.min(8, scale * (event.deltaY < 0 ? 1.1 : 0.9)));
        apply();
    }, { passive: false });
    apply();
}

document.querySelectorAll('[data-svg-viewer]').forEach(setupSvgViewer);

document.querySelectorAll('[data-open-svg-convert]').forEach((button) => {
    button.addEventListener('click', () => {
        const dialog = document.querySelector('[data-svg-convert-dialog]');
        if (dialog && typeof dialog.showModal === 'function') dialog.showModal();
    });
});
const automaticSvgConvertDialog = document.querySelector('[data-svg-convert-dialog]');
if (automaticSvgConvertDialog && new URL(window.location.href).searchParams.get('convert') === '1') {
    window.setTimeout(() => automaticSvgConvertDialog.showModal?.(), 0);
}
document.querySelectorAll('[data-pdf-viewer]').forEach((viewer) => {
    viewer.querySelector('[data-pdf-fullscreen]')?.addEventListener('click', async () => {
        try {
            if (document.fullscreenElement === viewer) {
                await document.exitFullscreen();
            } else {
                await viewer.requestFullscreen();
            }
        } catch (_) {
            const frame = viewer.querySelector('iframe');
            if (frame?.src) window.open(frame.src, '_blank', 'noopener');
        }
    });
});

document.querySelectorAll('[data-upload-form]').forEach(setupUploadForm);

document.querySelectorAll('[data-copy-text]').forEach((button) => {
    button.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(button.dataset.copyText || '');
            const original = button.textContent;
            button.textContent = 'Copied';
            window.setTimeout(() => { button.textContent = original; }, 1200);
        } catch (_) {
            window.prompt('Copy these details:', button.dataset.copyText || '');
        }
    });
});



document.querySelectorAll('[data-preview-switcher]').forEach((switcher) => {
    const buttons = Array.from(switcher.querySelectorAll('[data-preview-source]'));
    const panels = Array.from(switcher.querySelectorAll('[data-preview-panel]'));
    buttons.forEach((button) => {
        button.addEventListener('click', () => {
            const source = button.dataset.previewSource || '3d';
            buttons.forEach((candidate) => candidate.classList.toggle('active', candidate === button));
            panels.forEach((panel) => { panel.hidden = panel.dataset.previewPanel !== source; });
        });
    });
});

document.querySelectorAll('[data-open-image-vector]').forEach((button) => {
    button.addEventListener('click', () => {
        const dialog = document.querySelector('[data-image-vector-dialog]');
        if (dialog && typeof dialog.showModal === 'function') dialog.showModal();
    });
});
const automaticImageVectorDialog = document.querySelector('[data-image-vector-dialog]');
if (automaticImageVectorDialog && new URL(window.location.href).searchParams.get('vectorize') === '1') {
    window.setTimeout(() => automaticImageVectorDialog.showModal?.(), 0);
}

// PrintPilot 0.11.11 mobile filament inventory, NFC/QR, tare presets, and scale-weight calculations.
(() => {
    const scanner = document.querySelector('[data-filament-scanner]');
    const spoolPage = document.querySelector('[data-spool-page]');

    const extractSpoolToken = (value) => {
        const text = String(value || '').trim();
        const uuid = text.match(/[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}/i);
        if (!uuid) return '';
        try {
            const parsed = new URL(text, window.location.origin);
            const queryToken = parsed.searchParams.get('token');
            if (queryToken && queryToken.toLowerCase() === uuid[0].toLowerCase()) return uuid[0].toLowerCase();
        } catch (_) {
            // A raw UUID token is also accepted.
        }
        return uuid[0].toLowerCase();
    };

    const spoolScanUrl = (token, kind, serial = '') => {
        const url = new URL(window.location.href);
        url.search = '';
        url.hash = '';
        url.searchParams.set('page', 'spool');
        url.searchParams.set('token', token);
        url.searchParams.set('tag_kind', kind);
        if (serial) url.searchParams.set('serial', serial);
        return url.toString();
    };

    const decodeNdefRecord = (record) => {
        try {
            if (!record || !record.data) return '';
            return new TextDecoder(record.encoding || 'utf-8').decode(record.data);
        } catch (_) {
            return '';
        }
    };

    if (scanner) {
        const status = scanner.querySelector('[data-filament-scan-status]');
        const qrDialog = scanner.querySelector('[data-qr-scan-dialog]');
        const qrVideo = scanner.querySelector('[data-qr-video]');
        const qrStatus = scanner.querySelector('[data-qr-status]');
        const qrPermissionHelp = scanner.querySelector('[data-qr-permission-help]');
        const qrCameraSteps = scanner.querySelector('[data-camera-steps]');
        const spoolForm = scanner.querySelector('[data-new-spool-form]');
        const spoolDialog = scanner.querySelector('[data-new-spool-dialog]');
        let qrStream = null;
        let qrFrame = 0;
        let nfcReader = null;

        const setStatus = (message) => { if (status) status.textContent = message; };
        const stopQr = () => {
            if (qrFrame) cancelAnimationFrame(qrFrame);
            qrFrame = 0;
            if (qrStream) qrStream.getTracks().forEach((track) => track.stop());
            qrStream = null;
            if (qrVideo) qrVideo.srcObject = null;
        };
        const closeQr = () => {
            stopQr();
            if (qrDialog?.open) qrDialog.close();
        };

        scanner.querySelectorAll('[data-qr-scan-close]').forEach((button) => button.addEventListener('click', closeQr));
        qrDialog?.addEventListener('close', stopQr);
        scanner.querySelectorAll('[data-new-spool-close]').forEach((button) => button.addEventListener('click', () => spoolDialog?.close()));
        scanner.querySelector('[data-new-spool-open]')?.addEventListener('click', () => {
            const postCreate = spoolForm?.querySelector('[data-new-spool-post-create]');
            if (postCreate) postCreate.value = '';
            spoolDialog?.showModal?.();
            window.setTimeout(() => spoolForm?.querySelector('input[name="name"]')?.focus(), 0);
        });
        if (scanner.dataset.newSpoolAutoOpen === '1') {
            window.setTimeout(() => spoolDialog?.showModal?.(), 0);
        }

        scanner.querySelector('[data-show-camera-steps]')?.addEventListener('click', (event) => {
            if (!qrCameraSteps) return;
            qrCameraSteps.hidden = !qrCameraSteps.hidden;
            event.currentTarget.textContent = qrCameraSteps.hidden ? 'Show permission steps' : 'Hide permission steps';
        });

        const startQrScanner = async () => {
            if (qrDialog && typeof qrDialog.showModal === 'function') {
                if (!qrDialog.open) qrDialog.showModal();
            }
            else {
                setStatus('The QR scanner dialog is unavailable. Refresh PrintPilot and try again.');
                return;
            }
            if (qrStatus) qrStatus.textContent = 'Checking camera and QR support…';
            if (!navigator.mediaDevices?.getUserMedia) {
                if (qrStatus) qrStatus.textContent = window.isSecureContext
                    ? 'Camera access is unavailable in this browser. Use Chrome or Edge on Android.'
                    : 'Camera access requires the trusted PrintPilot HTTPS address.';
                return;
            }
            if (qrPermissionHelp) qrPermissionHelp.hidden = true;
            try {
                let nativeDetector = null;
                if ('BarcodeDetector' in window) {
                    const formats = await BarcodeDetector.getSupportedFormats();
                    if (formats.includes('qr_code')) nativeDetector = new BarcodeDetector({ formats: ['qr_code'] });
                }
                if (!nativeDetector && typeof window.jsQR !== 'function') throw new Error('The QR decoder did not load. Refresh the page and try again.');
                if (qrStatus) qrStatus.textContent = 'Requesting camera access…';
                qrStream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' } }, audio: false });
                qrVideo.srcObject = qrStream;
                await qrVideo.play();
                if (qrStatus) qrStatus.textContent = nativeDetector ? 'Looking for a PrintPilot QR code…' : 'Looking for a PrintPilot QR code using compatibility mode…';
                const canvas = document.createElement('canvas');
                const context = canvas.getContext('2d', { willReadFrequently: true });
                let detecting = false;
                const scanFrame = async () => {
                    if (!qrStream) return;
                    if (!detecting && qrVideo.readyState >= 2) {
                        detecting = true;
                        try {
                            let codes = [];
                            if (nativeDetector) {
                                codes = await nativeDetector.detect(qrVideo);
                            } else if (context && qrVideo.videoWidth > 0 && qrVideo.videoHeight > 0) {
                                canvas.width = qrVideo.videoWidth;
                                canvas.height = qrVideo.videoHeight;
                                context.drawImage(qrVideo, 0, 0, canvas.width, canvas.height);
                                const image = context.getImageData(0, 0, canvas.width, canvas.height);
                                const decoded = window.jsQR(image.data, image.width, image.height, { inversionAttempts: 'attemptBoth' });
                                if (decoded?.data) codes = [{ rawValue: decoded.data }];
                            }
                            for (const code of codes) {
                                const token = extractSpoolToken(code.rawValue);
                                if (token) {
                                    closeQr();
                                    window.location.assign(spoolScanUrl(token, 'qr'));
                                    return;
                                }
                            }
                        } catch (_) {
                            // Keep scanning transient frames.
                        } finally {
                            detecting = false;
                        }
                    }
                    qrFrame = requestAnimationFrame(scanFrame);
                };
                scanFrame();
            } catch (error) {
                stopQr();
                const message = error?.name === 'NotAllowedError'
                    ? 'Camera permission was denied for this PrintPilot site. Follow the permission steps below, then try again.'
                    : (error?.message || 'Unable to start the QR scanner.');
                if (qrStatus) qrStatus.textContent = message;
                if (qrPermissionHelp) qrPermissionHelp.hidden = error?.name !== 'NotAllowedError';
                setStatus(message);
            }
        };
        scanner.querySelector('[data-scan-qr]')?.addEventListener('click', startQrScanner);
        scanner.querySelector('[data-qr-retry]')?.addEventListener('click', startQrScanner);

        scanner.querySelector('[data-scan-nfc]')?.addEventListener('click', async () => {
            if (!('NDEFReader' in window)) {
                setStatus('Web NFC is not available on this device/browser. Use the QR workflow instead.');
                return;
            }
            try {
                nfcReader = new NDEFReader();
                await nfcReader.scan();
                setStatus('NFC scanner is ready. Hold the phone near the spool tag.');
                nfcReader.addEventListener('readingerror', () => setStatus('The NFC tag could not be read. Try again.'));
                nfcReader.addEventListener('reading', (event) => {
                    let token = '';
                    for (const record of event.message?.records || []) {
                        token = extractSpoolToken(decodeNdefRecord(record));
                        if (token) break;
                    }
                    if (!token) {
                        setStatus('This NFC tag does not contain a PrintPilot spool identifier. Use “Create spool + write NFC” to assign it.');
                        return;
                    }
                    window.location.assign(spoolScanUrl(token, 'nfc', event.serialNumber || ''));
                }, { once: false });
            } catch (error) {
                setStatus(error?.message || 'NFC scanning could not be started.');
            }
        });

        scanner.querySelector('[data-new-nfc-spool]')?.addEventListener('click', () => {
            const postCreate = spoolForm?.querySelector('[data-new-spool-post-create]');
            if (postCreate) postCreate.value = 'write_nfc';
            spoolDialog?.showModal?.();
            window.setTimeout(() => spoolForm?.querySelector('input[name="name"]')?.focus(), 0);
            setStatus('Create the spool, then PrintPilot will take you to its page to write the NFC tag.');
        });
    }

    document.querySelectorAll('[data-empty-spool-preset]').forEach((select) => {
        const scope = select.closest('form') || document;
        const weight = scope.querySelector('[data-empty-spool-weight]');
        if (!weight) return;
        const preview = document.createElement('div');
        preview.className = 'empty-spool-select-preview';
        preview.hidden = true;
        preview.innerHTML = '<img alt="Selected empty spool model"><span></span>';
        select.closest('label')?.append(preview);
        const updatePreview = () => {
            const option = select.selectedOptions[0];
            const image = preview.querySelector('img');
            const caption = preview.querySelector('span');
            if (!option || option.value === '' || !image || !caption) {
                preview.hidden = true;
                return;
            }
            caption.textContent = option.textContent.trim();
            image.onload = () => { preview.hidden = false; };
            image.onerror = () => { preview.hidden = true; };
            image.src = `empty-spool-preset-image.php?weight=${encodeURIComponent(option.value)}`;
        };
        select.addEventListener('change', () => {
            if (select.value !== '') {
                weight.value = select.value;
                weight.dispatchEvent(new Event('change', { bubbles: true }));
            } else {
                weight.focus();
            }
            updatePreview();
        });
        weight.addEventListener('input', () => {
            const match = Array.from(select.options).find((option) => option.value !== '' && Math.abs(Number(option.value) - Number(weight.value)) < 0.005);
            select.value = match ? match.value : '';
            updatePreview();
        });
        updatePreview();
    });

    document.querySelectorAll('[data-filament-weight-calculator]').forEach((form) => {
        const emptySpool = form.querySelector('[data-empty-spool-weight]');
        const measuredTotal = form.querySelector('[data-measured-total-weight]');
        const remaining = form.querySelector('[data-filament-remaining]');
        const initialTotal = form.querySelector('input[name="initial_weight_g"]');
        const status = form.querySelector('[data-filament-weight-status]');
        if (!emptySpool || !measuredTotal || !remaining || !initialTotal) return;

        const savedValuesNode = document.querySelector('[data-spool-weight-values]');
        let savedValues = {};
        try {
            savedValues = savedValuesNode ? JSON.parse(savedValuesNode.textContent || '{}') : {};
        } catch (_) {
            savedValues = {};
        }

        initialTotal.name = 'initial_total_weight_g';
        initialTotal.dataset.initialTotalWeight = '';
        initialTotal.placeholder = 'New spool scale reading including spool';
        if (savedValues.initial_total !== undefined && savedValues.initial_total !== null) {
            initialTotal.value = Number(savedValues.initial_total).toFixed(2);
        }
        const initialLabel = initialTotal.closest('label');
        if (initialLabel && initialLabel.firstChild) initialLabel.firstChild.textContent = 'Initial full spool weight (g)';

        const initialFilamentLabel = document.createElement('label');
        initialFilamentLabel.textContent = 'Initial filament weight (g)';
        const initial = document.createElement('input');
        initial.name = 'initial_weight_g';
        initial.type = 'number';
        initial.min = '0';
        initial.step = '0.01';
        initial.dataset.initialFilament = '';
        if (savedValues.initial_filament !== undefined && savedValues.initial_filament !== null) {
            initial.value = Number(savedValues.initial_filament).toFixed(2);
        }
        initialFilamentLabel.appendChild(initial);
        initialLabel?.insertAdjacentElement('afterend', initialFilamentLabel);

        remaining.readOnly = false;
        remaining.removeAttribute('aria-readonly');
        const remainingLabel = remaining.closest('label');
        if (remainingLabel && remainingLabel.firstChild) remainingLabel.firstChild.textContent = 'Filament remaining (g)';

        if (savedValues.remaining_total !== undefined && savedValues.remaining_total !== null) {
            measuredTotal.value = Number(savedValues.remaining_total).toFixed(2);
        }

        const formatWeight = (value) => {
            const rounded = Math.round(value * 100) / 100;
            return Number.isInteger(rounded) ? String(rounded) : rounded.toFixed(2).replace(/0+$/, '').replace(/\.$/, '');
        };
        const setStatus = (message, invalid = false) => {
            if (!status) return;
            status.textContent = message;
            status.classList.toggle('is-invalid', invalid);
        };
        let initialSource = 'total';
        let remainingSource = 'total';
        const numericWeight = (input) => {
            const raw = input.value.trim();
            if (raw === '') return null;
            const value = Number(raw);
            return Number.isFinite(value) && value >= 0 ? value : NaN;
        };
        const updateInitialFromTotal = () => {
            initial.setCustomValidity('');
            const total = numericWeight(initialTotal);
            const empty = numericWeight(emptySpool);
            if (total === null || empty === null) return;
            if (!Number.isFinite(total) || !Number.isFinite(empty)) return;
            const calculated = total - empty;
            if (calculated < -0.005) {
                initial.value = '';
                initial.setCustomValidity('Initial full spool weight cannot be less than the empty spool weight.');
                return;
            }
            initial.value = Math.max(0, calculated).toFixed(2);
        };
        const updateInitialFromFilament = () => {
            initial.setCustomValidity('');
            const filament = numericWeight(initial);
            const empty = numericWeight(emptySpool);
            if (filament === null || empty === null) return;
            if (!Number.isFinite(filament) || !Number.isFinite(empty)) return;
            initialTotal.value = (filament + empty).toFixed(2);
        };
        const updateRemainingFromTotal = () => {
            remaining.setCustomValidity('');
            const measured = numericWeight(measuredTotal);
            if (measured === null) {
                setStatus('Enter the remaining spool weight from the scale. PrintPilot will subtract the empty spool weight.');
                return;
            }
            if (!Number.isFinite(measured) || measured < 0) {
                setStatus('Remaining spool weight must be a valid non-negative number.', true);
                return;
            }
            const empty = numericWeight(emptySpool);
            if (empty === null) {
                setStatus('Select or enter the empty spool weight to calculate remaining filament.', true);
                return;
            }
            if (!Number.isFinite(empty) || empty < 0) {
                setStatus('Empty spool weight must be a valid non-negative number.', true);
                return;
            }
            const calculated = measured - empty;
            if (calculated < -0.005) {
                setStatus('Remaining spool weight cannot be less than the empty spool weight.', true);
                return;
            }
            const safeRemaining = Math.max(0, calculated);
            remaining.value = safeRemaining.toFixed(2);
            const initialWeight = Number(initial.value);
            if (initial.value.trim() !== '' && Number.isFinite(initialWeight) && safeRemaining > initialWeight + 0.005) {
                remaining.setCustomValidity('Calculated remaining filament exceeds the initial filament weight. Check the initial weight or scale reading.');
                setStatus('Calculated remaining filament exceeds the initial filament weight. Check the initial weight or scale reading.', true);
                return;
            }
            setStatus(`${formatWeight(measured)} g remaining spool weight − ${formatWeight(empty)} g empty spool = ${formatWeight(safeRemaining)} g filament remaining.`);
        };
        const updateRemainingFromFilament = () => {
            remaining.setCustomValidity('');
            const filament = numericWeight(remaining);
            const empty = numericWeight(emptySpool);
            if (filament === null || empty === null) return;
            if (!Number.isFinite(filament) || !Number.isFinite(empty)) return;
            measuredTotal.value = (filament + empty).toFixed(2);
            const initialWeight = numericWeight(initial);
            if (Number.isFinite(initialWeight) && filament > initialWeight + 0.005) {
                remaining.setCustomValidity('Remaining filament exceeds the initial filament weight.');
                setStatus('Remaining filament exceeds the initial filament weight.', true);
                return;
            }
            setStatus(`${formatWeight(filament)} g filament + ${formatWeight(empty)} g empty spool = ${formatWeight(filament + empty)} g remaining spool weight.`);
        };
        const updateAllFromSources = () => {
            if (initialSource === 'filament') updateInitialFromFilament();
            else updateInitialFromTotal();
            if (remainingSource === 'filament') updateRemainingFromFilament();
            else updateRemainingFromTotal();
        };

        emptySpool.addEventListener('input', () => {
            // A tare change preserves scale readings and recalculates net filament.
            initialSource = 'total';
            remainingSource = 'total';
            updateAllFromSources();
        });
        emptySpool.addEventListener('change', () => {
            initialSource = 'total';
            remainingSource = 'total';
            updateAllFromSources();
        });
        initialTotal.addEventListener('input', () => { initialSource = 'total'; updateAllFromSources(); });
        initial.addEventListener('input', () => { initialSource = 'filament'; updateAllFromSources(); });
        measuredTotal.addEventListener('input', () => { remainingSource = 'total'; updateAllFromSources(); });
        remaining.addEventListener('input', () => { remainingSource = 'filament'; updateAllFromSources(); });
        [initialTotal, initial, measuredTotal, remaining].forEach((input) => input.addEventListener('change', updateAllFromSources));
        updateAllFromSources();
    });

    const labelRoot = document.querySelector('[data-m220-label]');
    const labelPreset = document.querySelector('form input[name="page"][value="spool-label"]')?.form?.querySelector('select[name="size"]');
    if (labelRoot && labelPreset) {
        let savedLabelPresets = [];
        try { savedLabelPresets = JSON.parse(document.querySelector('[data-label-size-presets]')?.textContent || '[]'); } catch (_) { savedLabelPresets = []; }
        if (savedLabelPresets.length > 0) {
            labelPreset.replaceChildren(...savedLabelPresets.map((preset) => {
                const option = document.createElement('option');
                option.value = String(preset.id);
                option.textContent = String(preset.name);
                option.dataset.widthMm = String(preset.width_mm);
                option.dataset.heightMm = String(preset.height_mm);
                option.dataset.density = String(preset.density || 6);
                const requestedPreset = new URL(window.location.href).searchParams.get('size');
                const exactRequestedPreset = savedLabelPresets.some((item) => String(item.id) === requestedPreset);
                option.selected = exactRequestedPreset
                    ? option.value === requestedPreset
                    : (Number(preset.width_mm) === Number(labelRoot.dataset.labelWidthMm) && Number(preset.height_mm) === Number(labelRoot.dataset.labelHeightMm));
                return option;
            }));
        }
        try {
            const printerSettings = JSON.parse(document.querySelector('[data-label-printer-settings]')?.textContent || '{}');
            if (Number.isFinite(Number(printerSettings.density))) labelRoot.dataset.density = String(printerSettings.density);
        } catch (_) { /* use rendered default */ }
        const form = labelPreset.form;
        const makeDimension = (name, title, value, minimum, maximum) => {
            const label = document.createElement('label');
            label.textContent = title;
            const input = document.createElement('input');
            input.name = name;
            input.type = 'hidden';
            input.min = String(minimum);
            input.max = String(maximum);
            input.step = '0.1';
            input.required = true;
            input.value = String(value);
            label.appendChild(input);
            label.hidden = true;
            label.style.display = 'none';
            return { label, input };
        };
        const width = makeDimension('width_mm', 'Width (mm)', labelRoot.dataset.labelWidthMm || '50', 10, 72);
        const height = makeDimension('height_mm', 'Height (mm)', labelRoot.dataset.labelHeightMm || '30', 10, 150);
        const selectedPresetDensity = labelPreset.selectedOptions[0]?.dataset.density || labelRoot.dataset.density || '6';
        const density = makeDimension('density', 'Print density', selectedPresetDensity, 1, 8);
        const presetLabel = labelPreset.closest('label');
        presetLabel?.insertAdjacentElement('afterend', height.label);
        presetLabel?.insertAdjacentElement('afterend', width.label);
        height.label.insertAdjacentElement('afterend', density.label);
        labelRoot.dataset.density = density.input.value;
        const copiesLabel = form.querySelector('input[name="copies"]')?.closest('label');
        if (copiesLabel) {
            copiesLabel.hidden = true;
            copiesLabel.style.display = 'none';
        }
        const applySelectedPreset = () => {
            const option = labelPreset.selectedOptions[0];
            if (!option?.dataset.widthMm || !option?.dataset.heightMm) return;
            width.input.value = option.dataset.widthMm;
            height.input.value = option.dataset.heightMm;
            density.input.value = option.dataset.density || '6';
            labelRoot.dataset.labelWidthMm = width.input.value;
            labelRoot.dataset.labelHeightMm = height.input.value;
            labelRoot.dataset.density = density.input.value;
        };
        labelPreset.addEventListener('change', applySelectedPreset);
        applySelectedPreset();
        density.input.addEventListener('input', () => { labelRoot.dataset.density = density.input.value; });
        const previewQrMm = Math.max(6, Math.min(Number(height.input.value) - 4, Number(width.input.value) * 0.46));
        document.querySelectorAll('.qr-info-label').forEach((label) => {
            label.style.width = `${width.input.value}mm`;
            label.style.height = `${height.input.value}mm`;
            const image = label.querySelector('img');
            if (image) {
                image.style.width = `${previewQrMm}mm`;
                image.style.height = `${previewQrMm}mm`;
            }
        });
    }

    const inventoryWeights = document.querySelector('[data-filament-inventory-weights]');
    if (inventoryWeights) {
        try {
            const weightsById = new Map(JSON.parse(inventoryWeights.textContent || '[]').map((item) => [String(item.id), item]));
            document.querySelectorAll('.filament-list-table tbody tr').forEach((row) => {
                const link = row.querySelector('.filament-spool-link');
                const remainingCell = row.querySelector('td:nth-child(5)');
                if (!link || !remainingCell) return;
                const id = new URL(link.href, window.location.href).searchParams.get('id');
                const item = weightsById.get(String(id));
                if (!item || !Number.isFinite(item.initial) || item.initial <= 0 || !Number.isFinite(item.remaining)) return;
                const percent = Math.min(100, Math.max(0, (item.remaining / item.initial) * 100));
                const meter = document.createElement('div');
                meter.className = 'filament-list-progress';
                meter.setAttribute('role', 'progressbar');
                meter.setAttribute('aria-label', 'Filament remaining');
                meter.setAttribute('aria-valuemin', '0');
                meter.setAttribute('aria-valuemax', '100');
                meter.setAttribute('aria-valuenow', String(Math.round(percent)));
                meter.innerHTML = `<span style="width:${percent.toFixed(1)}%"></span>`;
                const caption = document.createElement('small');
                caption.textContent = `${Math.round(percent)}% of ${item.initial.toLocaleString()} g`;
                remainingCell.append(meter, caption);
            });
        } catch (error) {
            console.warn('Unable to render filament inventory progress bars.', error);
        }
    }

    if (spoolPage) {
        const status = spoolPage.querySelector('[data-nfc-status]');
        const csrf = spoolPage.dataset.csrfToken || '';
        const spoolId = spoolPage.dataset.spoolId || '';
        const nfcUrl = spoolPage.dataset.nfcUrl || '';
        const setStatus = (message) => { if (status) status.textContent = message; };
        const postTagAction = async (action, kind, serial = '') => {
            const body = new FormData();
            body.set('csrf_token', csrf);
            body.set('action', action);
            body.set('spool_id', spoolId);
            body.set('tag_kind', kind);
            if (serial) body.set('hardware_serial', serial);
            const response = await fetch(window.location.href, { method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }, body });
            const payload = await response.json().catch(() => ({}));
            if (!response.ok || payload.status !== 'ok') throw new Error(payload.message || 'PrintPilot could not update the tag assignment.');
            return payload;
        };

        const writeButton = spoolPage.querySelector('[data-write-nfc]');
        if (spoolPage.dataset.autoWriteNfc === '1' && writeButton) {
            writeButton.textContent = 'Tap to write new NFC tag';
            setStatus('The spool is ready. Tap the button, then hold your phone near a writable NFC tag.');
        }
        writeButton?.addEventListener('click', async () => {
            if (!('NDEFReader' in window)) {
                setStatus('Web NFC is unavailable here. The QR tag remains fully supported.');
                return;
            }
            try {
                setStatus('Ready to write. Hold the phone near a writable NFC tag…');
                const writer = new NDEFReader();
                await writer.write({ records: [{ recordType: 'url', data: nfcUrl }] });
                await postTagAction('assign_spool_tag', 'nfc');
                setStatus('NFC tag written and assigned to this spool.');
                window.setTimeout(() => window.location.reload(), 800);
            } catch (error) {
                setStatus(error?.message || 'The NFC tag could not be written.');
            }
        });

        spoolPage.querySelector('[data-erase-nfc]')?.addEventListener('click', async () => {
            if (!('NDEFReader' in window)) {
                setStatus('Web NFC is unavailable here. You can leave the physical tag as-is and delete/unassign the spool in PrintPilot.');
                return;
            }
            if (!window.confirm('Erase the PrintPilot identifier from the NFC tag and unassign it from this spool?')) return;
            try {
                setStatus('Hold the phone near the NFC tag to erase it…');
                const writer = new NDEFReader();
                await writer.write({ records: [] });
                await postTagAction('unassign_spool_tag', 'nfc');
                setStatus('NFC tag erased and unassigned.');
                window.setTimeout(() => window.location.reload(), 800);
            } catch (error) {
                setStatus(error?.message || 'The NFC tag could not be erased.');
            }
        });
    }
})();
// Mobile HTTPS is a complete UI workflow. After one-time Tailscale approval in
// a new tab, returning to PrintPilot automatically queues the privileged finish
// step. Pending installation pages refresh until the approval link or URL is ready.
document.addEventListener('DOMContentLoaded', () => {
    const panel = document.querySelector('[data-mobile-https-state]');
    if (!panel) return;
    const state = panel.dataset.mobileHttpsState || '';
    const authorize = panel.querySelector('[data-mobile-https-authorize]');
    const setupForm = panel.querySelector('[data-mobile-https-setup-form]');
    const approvalKey = 'printpilotMobileHttpsApprovalPending';

    authorize?.addEventListener('click', () => {
        sessionStorage.setItem(approvalKey, '1');
    });

    const continueAfterApproval = () => {
        if (document.visibilityState !== 'visible' || !setupForm) return;
        if (sessionStorage.getItem(approvalKey) !== '1') return;
        sessionStorage.removeItem(approvalKey);
        setupForm.requestSubmit();
    };
    document.addEventListener('visibilitychange', continueAfterApproval);
    window.addEventListener('focus', continueAfterApproval);

    if (state === 'pending') {
        window.setTimeout(() => window.location.reload(), 4000);
    }
});

// Friendly label-preset editor. The textarea remains the compact server-side
// transport, while administrators work with named width/height fields.
document.addEventListener('DOMContentLoaded', () => {
    const textarea = document.querySelector('textarea[name="label_presets_text"]');
    if (!textarea) return;
    const form = textarea.form;
    const settingsPanel = form.closest('.panel');
    const layout = settingsPanel?.parentElement;
    const printerPanel = layout?.querySelector('.panel:first-child');
    const sourceLabel = textarea.closest('label');
    const editor = document.createElement('section');
    editor.className = 'label-preset-editor';
    editor.innerHTML = '<div class="label-preset-list" data-label-preset-list></div><div class="label-preset-add"><label>Label name<input type="text" maxlength="80" data-new-label-name placeholder="Small spool"></label><label>Width (mm)<input type="number" min="10" max="72" step="0.1" data-new-label-width placeholder="50"></label><label>Height (mm)<input type="number" min="10" max="150" step="0.1" data-new-label-height placeholder="30"></label><label>Print density<input type="number" min="1" max="8" step="1" value="6" data-new-label-density></label><button type="button" class="button secondary" data-add-label-preset>Add preset</button></div>';
    sourceLabel?.insertAdjacentElement('beforebegin', editor);
    if (sourceLabel) {
        sourceLabel.hidden = true;
        sourceLabel.style.display = 'none';
        sourceLabel.setAttribute('aria-hidden', 'true');
    }
    const globalDensity = form.querySelector('input[name="label_printers.m220_density"]')?.closest('label');
    globalDensity?.remove();
    if (printerPanel && settingsPanel && layout) {
        const heading = document.createElement('div');
        heading.className = 'panel-header label-preset-heading';
        heading.innerHTML = '<div><h3>Label presets</h3><p>Add and edit saved label sizes and print density.</p></div>';
        printerPanel.appendChild(heading);
        printerPanel.appendChild(form);
        settingsPanel.remove();
        layout.classList.add('label-printer-settings-unified');
    }
    const list = editor.querySelector('[data-label-preset-list]');
    const serializePresets = () => {
        textarea.value = Array.from(list.querySelectorAll('[data-label-preset-row]')).map((row) => {
            const name = row.querySelector('[data-preset-name]').value.trim().replaceAll('|', '-');
            const width = row.querySelector('[data-preset-width]').value;
            const height = row.querySelector('[data-preset-height]').value;
            const density = row.querySelector('[data-preset-density]').value;
            const isDefault = row.querySelector('[data-preset-default]').checked ? '1' : '0';
            return `${name} | ${width} | ${height} | ${density} | ${isDefault}`;
        }).join('\n');
    };
    const savePresetsImmediately = () => {
        serializePresets();
        if (!form.reportValidity()) return;
        form.requestSubmit();
    };
    const createRow = (name, width, height, density = '6', isDefault = false) => {
        const row = document.createElement('div');
        row.className = 'label-preset-row';
        row.dataset.labelPresetRow = '';
        row.innerHTML = '<label>Label name<input type="text" maxlength="80" required data-preset-name></label><label>Width (mm)<input type="number" min="10" max="72" step="0.1" required data-preset-width></label><label>Height (mm)<input type="number" min="10" max="150" step="0.1" required data-preset-height></label><label>Print density<input type="number" min="1" max="8" step="1" required data-preset-density></label><label class="checkbox-row label-preset-default"><input type="radio" name="label_preset_default_ui" data-preset-default> Default</label><button type="button" class="button danger small" data-remove-label-preset>Remove</button>';
        row.querySelector('[data-preset-name]').value = name;
        row.querySelector('[data-preset-width]').value = width;
        row.querySelector('[data-preset-height]').value = height;
        row.querySelector('[data-preset-density]').value = density;
        const defaultControl = row.querySelector('[data-preset-default]');
        defaultControl.checked = Boolean(isDefault);
        defaultControl.addEventListener('change', () => {
            if (!defaultControl.checked) return;
            savePresetsImmediately();
        });
        row.querySelector('[data-remove-label-preset]').addEventListener('click', () => {
            if (list.querySelectorAll('[data-label-preset-row]').length <= 1) {
                window.alert('At least one label preset is required.');
                return;
            }
            const removedDefault = row.querySelector('[data-preset-default]').checked;
            row.remove();
            if (removedDefault) {
                const firstDefault = list.querySelector('[data-preset-default]');
                if (firstDefault) firstDefault.checked = true;
            }
            savePresetsImmediately();
        });
        list.appendChild(row);
    };
    textarea.value.split(/\r?\n/).map((line) => line.trim()).filter(Boolean).forEach((line) => {
        const parts = line.split('|').map((part) => part.trim());
        if (parts.length >= 3 && parts.length <= 5) createRow(parts[0], parts[1], parts[2], parts[3] || '6', parts[4] === '1');
    });
    if (!list.querySelector('[data-preset-default]:checked')) {
        const firstDefault = list.querySelector('[data-preset-default]');
        if (firstDefault) firstDefault.checked = true;
    }
    const newName = editor.querySelector('[data-new-label-name]');
    const newWidth = editor.querySelector('[data-new-label-width]');
    const newHeight = editor.querySelector('[data-new-label-height]');
    const newDensity = editor.querySelector('[data-new-label-density]');
    editor.querySelector('[data-add-label-preset]').addEventListener('click', () => {
        if (!newName.value.trim() || !newWidth.checkValidity() || !newHeight.checkValidity() || !newDensity.checkValidity() || newWidth.value === '' || newHeight.value === '' || newDensity.value === '') {
            window.alert('Enter a label name, width, height, and print density.');
            return;
        }
        createRow(newName.value.trim().replaceAll('|', '-'), newWidth.value, newHeight.value, newDensity.value, false);
        newName.value = '';
        newWidth.value = '';
        newHeight.value = '';
        newDensity.value = '6';
        newName.focus();
    });
    form.addEventListener('submit', serializePresets);
    serializePresets();
});

document.addEventListener('DOMContentLoaded', () => {
    const dialog = document.createElement('dialog');
    dialog.className = 'spool-picture-lightbox';
    dialog.setAttribute('aria-label', 'Spool picture viewer');
    dialog.innerHTML = '<div class="spool-picture-lightbox-inner"><button type="button" class="icon-button" aria-label="Close spool picture">×</button><img alt=""><p></p></div>';
    document.body.appendChild(dialog);

    const fullImage = dialog.querySelector('img');
    const caption = dialog.querySelector('p');
    const close = () => { if (dialog.open) dialog.close(); };
    dialog.querySelector('button')?.addEventListener('click', close);
    dialog.addEventListener('click', (event) => { if (event.target === dialog) close(); });

    const openImage = (image) => {
        if (!fullImage || !caption || !image?.src) return;
        fullImage.src = image.src;
        fullImage.alt = image.alt || 'Spool picture';
        caption.textContent = image.alt || 'Spool picture';
        if (!dialog.open) dialog.showModal();
    };

    const makeInteractive = (image) => {
        if (!image || image.dataset.spoolPictureZoom === '1') return;
        image.dataset.spoolPictureZoom = '1';
        image.tabIndex = 0;
        image.setAttribute('role', 'button');
        image.setAttribute('aria-label', `View larger: ${image.alt || 'spool picture'}`);
    };
    document.querySelectorAll('.empty-spool-picture-preview img, .empty-spool-select-preview img').forEach(makeInteractive);

    const observer = new MutationObserver(() => {
        document.querySelectorAll('.empty-spool-picture-preview img, .empty-spool-select-preview img').forEach(makeInteractive);
    });
    observer.observe(document.body, { childList: true, subtree: true });

    document.addEventListener('click', (event) => {
        const image = event.target.closest?.('[data-spool-picture-zoom="1"]');
        if (image) openImage(image);
    });
    document.addEventListener('keydown', (event) => {
        const image = event.target.closest?.('[data-spool-picture-zoom="1"]');
        if (image && (event.key === 'Enter' || event.key === ' ')) {
            event.preventDefault();
            openImage(image);
        }
    });
});

document.addEventListener('DOMContentLoaded', () => {
    const csrfToken = document.querySelector('input[name="csrf_token"]')?.value;
    if (!csrfToken) return;

    const cloneSpool = (spoolId, sourceForm = null) => {
        if (sourceForm && !sourceForm.reportValidity()) return;
        const form = document.createElement('form');
        form.method = 'post';
        form.hidden = true;
        const fields = sourceForm ? Object.fromEntries(new FormData(sourceForm).entries()) : {};
        Object.assign(fields, { csrf_token: csrfToken, action: 'clone_spool', spool_id: String(spoolId) });
        if (sourceForm) fields.clone_with_edits = '1';
        Object.entries(fields).forEach(([name, value]) => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            input.value = value;
            form.appendChild(input);
        });
        document.body.appendChild(form);
        form.submit();
    };
    window.PrintPilotCloneSpool = cloneSpool;

    const updateForm = document.querySelector('form input[name="action"][value="update_spool"]')?.closest('form');
    const detailSpoolId = updateForm?.querySelector('input[name="spool_id"]')?.value;
    const saveButton = updateForm?.querySelector('button[type="submit"], button:not([type])');
    if (updateForm && detailSpoolId && saveButton) {
        let hasPendingEdits = false;
        const markPendingEdits = () => { hasPendingEdits = true; };
        updateForm.addEventListener('input', markPendingEdits);
        updateForm.addEventListener('change', markPendingEdits);

        document.querySelectorAll(`a[href*="page=spool-label"][href*="id=${encodeURIComponent(detailSpoolId)}"]`).forEach((labelLink) => {
            labelLink.addEventListener('click', (event) => {
                if (!hasPendingEdits) return;
                event.preventDefault();
                let postUpdate = updateForm.querySelector('input[name="post_update"]');
                if (!postUpdate) {
                    postUpdate = document.createElement('input');
                    postUpdate.type = 'hidden';
                    postUpdate.name = 'post_update';
                    updateForm.appendChild(postUpdate);
                }
                postUpdate.value = 'print_label';
                updateForm.requestSubmit(saveButton);
            });
        });

        const actions = document.createElement('div');
        actions.className = 'spool-form-actions';
        saveButton.parentNode.insertBefore(actions, saveButton);
        actions.appendChild(saveButton);
        const cloneButton = document.createElement('button');
        cloneButton.type = 'button';
        cloneButton.className = 'button secondary';
        cloneButton.textContent = 'Clone spool';
        cloneButton.addEventListener('click', () => cloneSpool(detailSpoolId, updateForm));
        actions.appendChild(cloneButton);
    }

    const table = document.querySelector('.filament-list-table');
    if (table) {
        const heading = document.createElement('th');
        heading.textContent = 'Actions';
        table.querySelector('thead tr')?.appendChild(heading);
        table.querySelectorAll('tbody tr').forEach((row) => {
            const link = row.querySelector('.filament-spool-link');
            if (!link) return;
            const spoolId = new URL(link.href, window.location.href).searchParams.get('id');
            if (!spoolId) return;
            const cell = document.createElement('td');
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'button secondary small';
            button.textContent = 'Clone';
            button.title = 'Create another full spool with the same filament details';
            button.addEventListener('click', () => cloneSpool(spoolId));
            cell.appendChild(button);
            row.appendChild(cell);
        });
    }
});

document.addEventListener('DOMContentLoaded', () => {
    const panel = document.querySelector('.filament-list-panel');
    const tableWrap = panel?.querySelector('.filament-table-wrap');
    const dataNode = document.querySelector('[data-filament-group-data]');
    if (!panel || !tableWrap || !dataNode) return;

    let spools = [];
    try {
        spools = JSON.parse(dataNode.textContent || '[]');
    } catch (_) {
        return;
    }
    const formatWeight = (value) => `${Number(value || 0).toLocaleString(undefined, { maximumFractionDigits: 2 })} g`;
    const appendProgress = (container, remaining, initial, label) => {
        const available = Number(remaining);
        const capacity = Number(initial);
        if (!Number.isFinite(available) || !Number.isFinite(capacity) || capacity <= 0) return;
        const percent = Math.min(100, Math.max(0, (available / capacity) * 100));
        const meter = document.createElement('div');
        meter.className = 'filament-list-progress';
        meter.setAttribute('role', 'progressbar');
        meter.setAttribute('aria-label', label);
        meter.setAttribute('aria-valuemin', '0');
        meter.setAttribute('aria-valuemax', '100');
        meter.setAttribute('aria-valuenow', String(Math.round(percent)));
        const fill = document.createElement('span');
        fill.style.width = `${percent.toFixed(1)}%`;
        meter.appendChild(fill);
        const caption = document.createElement('small');
        caption.textContent = `${Math.round(percent)}% of ${formatWeight(capacity)}`;
        container.append(meter, caption);
    };
    const inventoryHeader = document.querySelector('.filament-inventory-header');
    const inventoryShell = document.querySelector('[data-filament-scanner]');
    if (inventoryHeader && inventoryShell) {
        const remainingSummary = document.createElement('div');
        remainingSummary.className = 'spool-total-remaining-summary';
        const totalRemaining = Number(inventoryShell.dataset.totalRemaining || 0);
        const totalInitial = Number(inventoryShell.dataset.totalInitial || 0);
        const value = document.createElement('strong');
        value.textContent = formatWeight(totalRemaining);
        const label = document.createElement('span');
        label.textContent = 'total remaining';
        const detail = document.createElement('small');
        detail.textContent = 'across all active spools';
        remainingSummary.append(value, label, detail);
        appendProgress(remainingSummary, totalRemaining, totalInitial, 'Total filament remaining');
        inventoryHeader.appendChild(remainingSummary);
    }
    if (!Array.isArray(spools) || spools.length === 0) return;

    const normalize = (value) => String(value ?? '').trim().toLocaleLowerCase();
    const groupKey = (spool) => [spool.name, spool.manufacturer, spool.material, spool.colour, spool.diameter_mm ?? ''].map(normalize).join('\u001f');
    const groups = new Map();
    spools.forEach((spool) => {
        const key = groupKey(spool);
        if (!groups.has(key)) groups.set(key, []);
        groups.get(key).push(spool);
    });

    const groupedView = document.createElement('div');
    groupedView.className = 'filament-group-list';
    groupedView.hidden = true;
    Array.from(groups.values()).forEach((items) => {
        const representative = items[0];
        const totalRemaining = items.reduce((total, spool) => total + Number(spool.remaining_weight_g || 0), 0);
        const totalInitial = items.reduce((total, spool) => total + Number(spool.initial_weight_g || 0), 0);
        const details = document.createElement('details');
        details.className = 'filament-type-group';
        const summary = document.createElement('summary');
        const identity = document.createElement('div');
        identity.className = 'filament-type-identity';
        const title = document.createElement('strong');
        title.textContent = representative.name || 'Unnamed filament';
        const metadata = document.createElement('span');
        metadata.textContent = [representative.manufacturer, representative.material, representative.colour, representative.diameter_mm ? `${representative.diameter_mm} mm` : ''].filter(Boolean).join(' · ');
        identity.append(title, metadata);
        const totals = document.createElement('div');
        totals.className = 'filament-type-totals';
        totals.innerHTML = `<strong>${items.length}</strong><span>${items.length === 1 ? 'spool' : 'spools'}</span><small>${formatWeight(totalRemaining)} remaining</small>`;
        appendProgress(totals, totalRemaining, totalInitial, `${representative.name} filament remaining`);
        summary.append(identity, totals);
        details.appendChild(summary);

        const spoolList = document.createElement('div');
        spoolList.className = 'table-wrap filament-table-wrap filament-group-spools';
        const spoolTable = document.createElement('table');
        spoolTable.className = 'filament-list-table filament-group-table';
        spoolTable.innerHTML = '<thead><tr><th>Spool</th><th>Manufacturer</th><th>Material</th><th>Colour</th><th>Remaining</th><th>Empty spool</th><th>Location</th><th>Tags</th><th>Actions</th></tr></thead>';
        const spoolBody = document.createElement('tbody');
        items.forEach((spool, index) => {
            const item = document.createElement('tr');
            const spoolCell = document.createElement('td');
            const link = document.createElement('a');
            link.className = 'filament-spool-link';
            link.href = `?page=spool&id=${encodeURIComponent(spool.id)}`;
            const label = document.createElement('strong');
            label.textContent = spool.name;
            const physical = document.createElement('small');
            physical.textContent = `Physical spool ${index + 1} · ID ${spool.id}`;
            link.append(label, physical);
            spoolCell.appendChild(link);
            item.appendChild(spoolCell);
            [spool.manufacturer, spool.material, spool.colour].forEach((value) => {
                const cell = document.createElement('td');
                cell.textContent = value || '';
                item.appendChild(cell);
            });
            const remaining = document.createElement('td');
            const remainingValue = document.createElement('strong');
            remainingValue.textContent = formatWeight(spool.remaining_weight_g);
            remaining.appendChild(remainingValue);
            appendProgress(remaining, spool.remaining_weight_g, spool.initial_weight_g, `${spool.name} filament remaining`);
            item.appendChild(remaining);
            const empty = document.createElement('td');
            empty.textContent = spool.spool_weight_g === null ? '—' : formatWeight(spool.spool_weight_g);
            item.appendChild(empty);
            const location = document.createElement('td');
            location.textContent = spool.storage_location || '';
            item.appendChild(location);
            const tags = document.createElement('td');
            const tagRow = document.createElement('div');
            tagRow.className = 'tag-row';
            const qrBadge = document.createElement('span');
            qrBadge.className = 'badge badge-neutral';
            qrBadge.textContent = 'QR';
            const nfcBadge = document.createElement('span');
            nfcBadge.className = `badge ${spool.nfc_assigned ? 'badge-success' : 'badge-muted'}`;
            nfcBadge.textContent = spool.nfc_assigned ? 'NFC assigned' : 'NFC optional';
            tagRow.append(qrBadge, nfcBadge);
            tags.appendChild(tagRow);
            item.appendChild(tags);
            const action = document.createElement('td');
            const clone = document.createElement('button');
            clone.type = 'button';
            clone.className = 'button secondary small';
            clone.textContent = 'Clone';
            clone.addEventListener('click', () => window.PrintPilotCloneSpool?.(spool.id));
            action.appendChild(clone);
            item.appendChild(action);
            spoolBody.appendChild(item);
        });
        spoolTable.appendChild(spoolBody);
        spoolList.appendChild(spoolTable);
        details.appendChild(spoolList);
        groupedView.appendChild(details);
    });
    tableWrap.parentNode.insertBefore(groupedView, tableWrap);

    const switcher = document.createElement('div');
    switcher.className = 'filament-view-switcher';
    switcher.setAttribute('role', 'group');
    switcher.setAttribute('aria-label', 'Filament inventory view');
    const allButton = document.createElement('button');
    allButton.type = 'button';
    allButton.className = 'button secondary';
    allButton.textContent = 'All spools';
    const groupedButton = document.createElement('button');
    groupedButton.type = 'button';
    groupedButton.className = 'button secondary';
    groupedButton.textContent = `Grouped by type (${groups.size})`;
    switcher.append(allButton, groupedButton);
    panel.querySelector('.filament-list-filters')?.after(switcher);

    const applyView = (view) => {
        const grouped = view === 'grouped';
        tableWrap.hidden = grouped;
        groupedView.hidden = !grouped;
        allButton.classList.toggle('primary', !grouped);
        allButton.classList.toggle('secondary', grouped);
        groupedButton.classList.toggle('primary', grouped);
        groupedButton.classList.toggle('secondary', !grouped);
        allButton.setAttribute('aria-pressed', String(!grouped));
        groupedButton.setAttribute('aria-pressed', String(grouped));
        try { localStorage.setItem('printpilot-filament-view', grouped ? 'grouped' : 'all'); } catch (_) {}
    };
    allButton.addEventListener('click', () => applyView('all'));
    groupedButton.addEventListener('click', () => applyView('grouped'));
    let savedView = 'all';
    try { savedView = localStorage.getItem('printpilot-filament-view') || 'all'; } catch (_) {}
    applyView(savedView === 'grouped' ? 'grouped' : 'all');
});

document.querySelectorAll('[data-filament-usage-form]').forEach(form => {
    form.addEventListener('submit', async event => {
        event.preventDefault();
        const button = form.querySelector('[type="submit"]');
        const status = form.querySelector('[data-filament-save-status]');
        if (button.disabled) return;
        button.disabled = true; status.textContent = 'Saving…';
        try {
            const response = await fetch(form.action, {method:'POST', body:new FormData(form), headers:{Accept:'application/json'}});
            const result = await response.json();
            if (!response.ok || result.status !== 'ok') throw new Error(result.message || 'Unable to save estimate.');
            form.closest('.filament-usage-panel').querySelector('[data-filament-usage-label]').textContent = result.label;
            status.textContent = 'Filament estimate saved.';
        } catch (error) { status.textContent = error.message || 'Unable to save estimate.'; }
        finally { button.disabled = false; }
    });
});

// Load only visible rows, with bounded concurrency so large folders stay usable.
{
    const cells = [...document.querySelectorAll('[data-filament-cell]')];
    const queue = []; let active = 0;
    const pump = () => {
        while (active < 2 && queue.length) {
            const cell = queue.shift(); active++;
            const model = cell.dataset.filamentKind === 'model';
            const query = new URLSearchParams({[model ? 'model_id' : 'id']: cell.dataset.filamentId});
            fetch(`filament-usage.php?${query}`, {headers:{Accept:'application/json'}})
                .then(async response => {
                    const result = await response.json();
                    if (!response.ok || result.status !== 'ok') throw new Error(result.message || 'Estimate unavailable');
                    const usage = result.usage;
                    const approximate = usage.source.startsWith('Approximate');
                    cell.textContent = usage.grams !== null ? `${approximate ? '≈ ' : ''}${Number(usage.grams).toFixed(2)} g`
                        : usage.meters !== null ? `${Number(usage.meters).toFixed(2)} m` : '—';
                    cell.title = (model ? 'Primary printable file: ' : '') + result.label;
                }).catch(error => {cell.textContent='—';cell.title=error.message || 'Estimate unavailable';})
                .finally(()=>{active--;pump();});
        }
    };
    if (cells.length && 'IntersectionObserver' in window) {
        const observer = new IntersectionObserver(entries => {
            for (const entry of entries) if (entry.isIntersecting) { observer.unobserve(entry.target);queue.push(entry.target); }
            pump();
        }, {root:document.querySelector('[data-file-content]'),rootMargin:'100px'});
        cells.forEach(cell=>observer.observe(cell));
    } else {queue.push(...cells);pump();}
}

// File Manager column visibility.
{
    const toggles = [...document.querySelectorAll('[data-column-toggle]')];
    if (toggles.length) {
        const table = document.querySelector('[data-resizable-columns]');
        const key = `printpilot.fileManager.columns.v1:${document.body.dataset.userId || '0'}`;
        const defaults = Object.fromEntries(toggles.map(input => [input.dataset.columnToggle, input.checked]));
        let visible = {...defaults};
        try {
            const saved = JSON.parse(localStorage.getItem(key) || 'null');
            if (saved && typeof saved === 'object') for (const name of Object.keys(defaults)) {
                if (typeof saved[name] === 'boolean') visible[name] = saved[name];
            }
        } catch (_) {}
        const widths = {type:'var(--type-column)',size:'var(--size-column)',filament:'115px',owner:'minmax(95px,.5fr)',mode:'minmax(80px,.4fr)',modified:'minmax(105px,.6fr)'};
        const apply = () => {
            toggles.forEach(input => {input.checked = visible[input.dataset.columnToggle];});
            table?.querySelectorAll('[data-file-column]').forEach(cell => {cell.hidden = !visible[cell.dataset.fileColumn];});
            if (table) {
                table.style.setProperty('--visible-columns', ['34px','var(--name-column)',...Object.keys(widths).filter(name=>visible[name]).map(name=>widths[name])].join(' '));
                table.dataset.columnPickerReady = '1';
            }
        };
        const save = () => {
            const status = document.querySelector('[data-column-save-status]');
            try {localStorage.setItem(key, JSON.stringify(visible));if(status) status.textContent='Columns saved.';}
            catch (_) {if(status) status.textContent='Applied for this page; browser storage is unavailable.';}
        };
        toggles.forEach(input=>input.addEventListener('change',()=>{visible[input.dataset.columnToggle]=input.checked;apply();save();}));
        document.querySelector('[data-reset-columns]')?.addEventListener('click',()=>{visible={...defaults};apply();save();});
        apply();
    }
}

function formatStorageCapacity(value) {
    if (value === null || value === undefined || !Number.isFinite(Number(value)) || Number(value) < 0) return 'Unavailable';
    const bytes = Number(value);
    const units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
    const power = bytes === 0 ? 0 : Math.min(5, Math.floor(Math.log10(bytes) / 3));
    return `${(bytes / (1000 ** power)).toLocaleString(undefined, {maximumFractionDigits: power === 0 ? 0 : 2})} ${units[power]}`;
}

function renderFolderStorageProperties(result) {
    const p = result.properties;
    const root = document.createElement('div'); root.className = 'folder-storage-summary';
    const el = (tag, className, text) => {
        const node = document.createElement(tag); node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    };
    const context = el('p', 'storage-location', `${result.library} · ${result.path}`);
    root.append(context);
    if (p.partial) root.append(el('p', 'storage-partial', 'Partial folder totals — some items could not be read or the scan limit was reached.'));
    const cards = el('div', 'storage-folder-cards');
    for (const [label, value] of [['Folder size', p.size], ['Size on disk', p.allocated]]) {
        const card = el('div', 'storage-stat');
        card.append(el('span', 'storage-stat-label', label), el('strong', '', formatStorageCapacity(value)));
        if (value !== null && value !== undefined) card.title = `${Number(value).toLocaleString()} bytes`;
        cards.append(card);
    }
    const count = el('div', 'storage-file-counts');
    count.append(el('span', '', `${Number(p.files || 0).toLocaleString()} files`), el('span', '', `${Number(p.folders || 0).toLocaleString()} subfolders`));
    root.append(cards, count);
    const isLibraryRoot = !result.path || result.path === '/';
    const libraryUsage = isLibraryRoot && result.scope !== 'system';
    const directSize = Number(p.direct_size || 0);
    const nestedSize = Math.max(0, Number(p.size || 0) - directSize);
    const total = isLibraryRoot ? p.disk_total : p.size;
    const used = isLibraryRoot ? (libraryUsage ? p.size : p.disk_used) : directSize;
    const free = isLibraryRoot ? p.disk_free : nestedSize;
    const drive = el('section', 'storage-drive');
    const heading = el('div', 'storage-drive-heading');
    heading.append(el('h3', '', isLibraryRoot ? (libraryUsage ? 'Library storage' : 'Drive storage') : 'Folder contents (including all subfolders)'), el('span', '', `${formatStorageCapacity(total)} ${isLibraryRoot ? 'capacity' : 'total'}`));
    drive.append(heading);
    const available = total !== null && Number(total) >= 0 && used !== null && free !== null;
    const chart = el('div', 'storage-drive-chart');
    const chartTotal = libraryUsage ? Number(used) + Number(free) : Number(total);
    const percent = available ? Math.max(0, Math.min(100, (chartTotal > 0 ? Number(used) / chartTotal * 100 : 0))) : null;
    const donut = el('div', 'storage-donut');
    donut.style.setProperty('--used-percent', `${percent ?? 0}%`);
    donut.classList.toggle('is-unavailable', !available);
    donut.setAttribute('role', 'img');
    donut.setAttribute('aria-label', available ? `${percent.toFixed(1)} percent ${isLibraryRoot ? (libraryUsage ? 'library usage compared with available space' : 'of drive used') : 'of bytes in this folder directly'}` : 'Drive usage unavailable');
    const center = el('div', 'storage-donut-center');
    center.append(el('strong', '', available ? (percent > 0 && percent < 0.1 ? '<0.1%' : `${percent.toFixed(1)}%`) : '—'), el('span', '', available ? (isLibraryRoot ? 'used' : 'direct files') : 'unavailable'));
    donut.append(center);
    const legend = el('div', 'storage-drive-legend');
    for (const [label, value, kind] of [[isLibraryRoot ? 'Used' : `This folder · ${Number(p.direct_files || 0).toLocaleString()} files`, used, 'used'], [isLibraryRoot ? 'Free' : `Subfolders · ${Math.max(0, Number(p.files || 0) - Number(p.direct_files || 0)).toLocaleString()} files`, free, 'free']]) {
        const row = el('div', `storage-legend-row ${kind}`);
        row.append(el('span', 'storage-swatch'), el('span', '', label), el('strong', '', formatStorageCapacity(value)));
        if (value !== null && value !== undefined) row.title = `${Number(value).toLocaleString()} bytes`;
        legend.append(row);
    }
    chart.append(donut, legend); drive.append(chart);
    const bar = el('div', 'storage-usage-bar'); bar.style.setProperty('--used-percent', `${percent ?? 0}%`);
    bar.classList.toggle('is-unavailable', !available); bar.setAttribute('aria-hidden', 'true');
    bar.append(el('span', '')); drive.append(bar);
    drive.append(el('p', 'storage-drive-caption', isLibraryRoot ? (libraryUsage ? 'Used is the size of this library and all its subfolders. Free is available space on the drive. The chart compares these two values; other drive contents are excluded.' : 'Used and free space refer to the entire drive.') : 'Chart compares file sizes directly in this folder with files in all subfolders. Totals above include both.'));
    root.append(drive);
    root.append(el('p', 'storage-modified', `Modified: ${p.modified || 'Unavailable'}`));
    const details = el('details', 'storage-notes');
    details.append(el('summary', '', 'How these sizes are calculated'));
    details.append(el('p', '', 'Folder totals include hidden files and all subfolders. Size on disk includes descendant folder metadata and counts shared hard links once. Units use 1 KB = 1,000 bytes; 1 GB = 1,000 MB. Hover over a size for exact bytes.'));
    details.append(el('p', '', p.links_skipped ? `${p.links_skipped} symbolic links were excluded.` : 'Symbolic links are not followed.'));
    root.append(details);
    return root;
}

function renderSystemDashboard(system) {
    const root=document.createElement('div'); root.className='system-dashboard';
    const el=(tag,cls,text)=>{const n=document.createElement(tag);n.className=cls;if(text!==undefined)n.textContent=text;return n;};
    const metric=(label,value)=>{const n=el('div','system-metric');n.append(el('span','',label),el('strong','',value));return n;};
    const duration=seconds=>{if(seconds===null)return 'Unavailable';const days=Math.floor(seconds/86400),hours=Math.floor(seconds%86400/3600),minutes=Math.floor(seconds%3600/60);return `${days}d ${hours}h ${minutes}m`;};
    const overview=el('div','system-overview');
    overview.append(metric('PrintPilot',`v${system.version}`),metric('Database',system.database.status),metric('System uptime',duration(system.uptime_seconds)),metric('Data directory',system.data_writable?'Writable':'Not writable'));
    root.append(overview);
    const detail=el('section','panel');detail.append(el('h3','','Server information'));
    const list=el('dl','system-detail-list');
    for(const [name,value] of [
        ['Host',system.hostname],['Operating system',system.os],['Kernel / architecture',`${system.kernel} · ${system.architecture}`],
        ['Processor',system.cpu || 'Unavailable'],['Logical CPU cores',system.cores ?? 'Unavailable'],
        ['Load average (1 / 5 / 15 min)',system.load?system.load.map(v=>Number(v).toFixed(2)).join(' / '):'Unavailable'],
        ['PHP version',system.php_version],['PostgreSQL version',system.database.version || 'Unavailable'],
        ['Database size',formatStorageCapacity(system.database.size)],['Database response',system.database.latency_ms===null?'Unavailable':`${system.database.latency_ms} ms`],
    ]) {const row=el('div','');row.append(el('dt','',name),el('dd','',String(value)));list.append(row);}
    detail.append(list,el('p','muted','Load average measures queued and running work, not CPU utilization. Readings describe the server environment visible to PrintPilot.'));
    const capacity=(name,total,used,free)=>{
        const rendered=renderFolderStorageProperties({scope:'system',library:'',path:'',properties:{files:0,folders:0,size:0,allocated:0,disk_total:total,disk_used:used,disk_free:free,modified:null}});
        const card=rendered.querySelector('.storage-drive');card.querySelector('h3').textContent=name;return card;
    };
    const memory=capacity('System memory',system.memory.total,system.memory.used,system.memory.available);
    memory.querySelector('.storage-legend-row.free > span:nth-child(2)').textContent='Available';
    memory.querySelector('.storage-drive-caption').textContent='Available memory includes reclaimable cache. Swap: '+formatStorageCapacity(system.memory.swap_total)+' total · '+formatStorageCapacity(system.memory.swap_free)+' free.';
    root.append(memory);
    root.append(el('h3','system-section-heading','Storage used by PrintPilot'));
    root.append(el('p','muted','System, application data, backups, and library locations are grouped when they share a filesystem. These are whole-filesystem readings, not folder sizes.'));
    const drives=el('div','system-drive-grid');
    for(const drive of system.drives) {
        const card=capacity(drive.name,drive.total,drive.used,drive.free);
        if (drive.available && drive.breakdown) {
            const palette=['#7664e8','#3b9cdb','#e6a23c','#e36b9a','#56b870','#bd86e0','#d07b43'];
            const segments=drive.breakdown.segments.map((segment,index)=>({...segment,color:segment.label==='Other system / unmeasured usage'?'#8692a6':palette[index%palette.length]}));
            segments.push({label:'Free space',bytes:drive.free,color:'#29ad9a'});
            const legend=card.querySelector('.storage-drive-legend');legend.replaceChildren();
            let position=0;const stops=[];
            segments.forEach(segment=>{
                const end=position+(drive.total>0?segment.bytes/drive.total*100:0);
                stops.push(`${segment.color} ${position}% ${end}%`);position=end;
                const row=el('div','storage-legend-row');
                const swatch=el('span','storage-swatch');swatch.style.background=segment.color;
                row.append(swatch,el('span','',segment.label),el('strong','',formatStorageCapacity(segment.bytes)));
                row.title=`${Number(segment.bytes).toLocaleString()} bytes`;legend.append(row);
            });
            const donut=card.querySelector('.storage-donut');
            donut.style.background=`conic-gradient(${stops.join(',')})`;
            donut.setAttribute('aria-label',segments.map(s=>`${s.label}: ${formatStorageCapacity(s.bytes)}`).join('; '));
            const bar=card.querySelector('.storage-usage-bar');bar.replaceChildren();
            bar.style.background=`linear-gradient(to right,${stops.join(',')})`;
            card.querySelector('.storage-drive-caption').textContent='Categories use space allocated on disk, including nested files. Overlapping folders and hard links are counted once. Other system / unmeasured usage includes operating system files, applications, filesystem overhead and anything not measured.';
            if(drive.breakdown.partial) card.append(el('p','storage-partial','Partial breakdown: unreadable items, unavailable allocation data or the scan limit left some usage in Other system / unmeasured usage.'));
        }
        const locations=el('ul','system-drive-locations');
        for(const location of drive.locations) locations.append(el('li','',`${location.label}: ${location.path}`));
        card.append(locations);
        if(!drive.available) card.append(el('p','storage-partial','This storage location is unavailable.'));
        drives.append(card);
    }
    root.append(drives);
    if(system.counts) {
        const counts=el('div','system-overview');
        for(const [key,label] of [['libraries','Libraries'],['models','Indexed models'],['files','Indexed files']]) counts.append(metric(label,Number(system.counts[key]).toLocaleString()));
        root.append(counts);
    }
    const tasks=el('section','panel');tasks.append(el('h3','','Scheduled services'));
    const services=el('dl','system-detail-list');
    for(const [name,state] of Object.entries(system.timers)){const row=el('div','');row.append(el('dt','',name),el('dd','',state));services.append(row);}
    tasks.append(services,el('p','muted','Service readings are unavailable when the server does not expose systemd status.'));
    root.append(detail,tasks);return root;
}

{
    const target=document.querySelector('[data-system-dashboard]');
    if(target){
        const button=document.querySelector('[data-system-refresh]');
        const status=document.querySelector('[data-system-status]');
        const refresh=async()=>{
            if(button.disabled)return;
            button.disabled=true;status.textContent='Reading system information…';
            try{
                const response=await fetch('api/system-info.php',{headers:{Accept:'application/json'},cache:'no-store'});
                const result=await response.json();
                if(!response.ok || result.status!=='ok')throw new Error(result.message || 'Unable to read system information.');
                target.replaceChildren(renderSystemDashboard(result.system));
                status.textContent=`Last checked: ${new Date(result.system.checked_at).toLocaleString()}`;
            }catch(error){status.textContent=error.message || 'Unable to read system information. Please refresh or sign in again.';}
            finally{button.disabled=false;}
        };
        button.addEventListener('click',refresh);refresh();
    }
}
