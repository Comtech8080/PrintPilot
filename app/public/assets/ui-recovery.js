'use strict';

(() => {
    const root = document.documentElement;
    const safe = (label, callback) => {
        try {
            callback();
        } catch (error) {
            console.error(`PrintPilot UI recovery: ${label}`, error);
            const alert = document.querySelector('[data-file-manager-ui-alert]');
            if (alert) alert.classList.add('is-visible');
        }
    };

    const initializeApplicationShell = () => {
        const shell = document.querySelector('[data-app-shell]');
        if (!shell || root.dataset.printpilotAppShellReady === '1') return;
        const key = `printpilot.appSidebar.collapsed.v1:${shell.dataset.userId || '0'}`;
        let collapsed = false;
        try { collapsed = localStorage.getItem(key) === '1'; } catch (_) {}
        const apply = () => {
            shell.classList.toggle('app-sidebar-collapsed', collapsed);
            shell.querySelectorAll('[data-toggle-app-sidebar]').forEach((button) => {
                button.setAttribute('aria-label', collapsed ? 'Show navigation sidebar' : 'Hide navigation sidebar');
                button.setAttribute('title', collapsed ? 'Show navigation' : 'Hide navigation');
                if (button.classList.contains('sidebar-collapse-button')) button.textContent = collapsed ? '›' : '‹';
            });
        };
        shell.querySelectorAll('[data-toggle-app-sidebar]').forEach((button) => {
            if (button.dataset.recoveryBound === '1') return;
            button.dataset.recoveryBound = '1';
            button.addEventListener('click', (event) => {
                event.preventDefault();
                collapsed = !collapsed;
                try { localStorage.setItem(key, collapsed ? '1' : '0'); } catch (_) {}
                apply();
            });
        });
        apply();
        root.dataset.printpilotAppShellReady = 'recovered';
    };

    const initializeFileManagerRecovery = () => {
        const fileManager = document.querySelector('[data-file-manager]');
        const shell = fileManager?.closest('[data-file-manager-shell]');
        if (!fileManager || !shell || root.dataset.printpilotFileManagerReady === '1') return;

        const key = `printpilot.fileManager.layout.v2:${document.body.dataset.userId || '0'}`;
        const defaults = { leftWidth: 248, rightWidth: 360, folderCollapsed: false, inspectorCollapsed: false };
        let state = { ...defaults };
        try {
            const parsed = JSON.parse(localStorage.getItem(key) || 'null');
            if (parsed && typeof parsed === 'object') state = { ...state, ...parsed };
        } catch (_) {}

        const normalize = () => {
            const viewport = Math.max(700, window.innerWidth || 1200);
            const clamp = (value, min, max, fallback) => {
                const number = Number(value);
                return Number.isFinite(number) ? Math.max(min, Math.min(max, number)) : fallback;
            };
            state.leftWidth = clamp(state.leftWidth, 180, Math.min(460, viewport * .34), defaults.leftWidth);
            state.rightWidth = clamp(state.rightWidth, 280, Math.min(520, viewport * .38), defaults.rightWidth);
            state.folderCollapsed = state.folderCollapsed === true;
            state.inspectorCollapsed = state.inspectorCollapsed === true;
            const width = shell.getBoundingClientRect().width || viewport;
            const minimumFileWidth = Math.min(520, Math.max(330, width * .42));
            const occupied = (state.folderCollapsed ? 0 : state.leftWidth) + (state.inspectorCollapsed ? 0 : state.rightWidth) + 10;
            if (width - occupied < minimumFileWidth) state.inspectorCollapsed = true;
        };
        const save = () => {
            normalize();
            try { localStorage.setItem(key, JSON.stringify(state)); } catch (_) {}
        };
        const apply = () => {
            normalize();
            shell.style.setProperty('--folder-pane-width', `${Math.round(state.leftWidth)}px`);
            shell.style.setProperty('--inspector-width', `${Math.round(state.rightWidth)}px`);
            shell.classList.toggle('folder-pane-collapsed', state.folderCollapsed);
            shell.classList.toggle('inspector-collapsed', state.inspectorCollapsed);
            shell.querySelectorAll('[data-toggle-folder-pane]').forEach((button) => {
                button.setAttribute('aria-label', state.folderCollapsed ? 'Show folder pane' : 'Hide folder pane');
                button.setAttribute('title', state.folderCollapsed ? 'Show folders' : 'Hide folders');
            });
            shell.querySelectorAll('[data-toggle-inspector]').forEach((button) => {
                button.setAttribute('aria-label', state.inspectorCollapsed ? 'Show preview and properties pane' : 'Hide preview and properties pane');
                button.setAttribute('title', state.inspectorCollapsed ? 'Show preview and properties' : 'Hide preview and properties');
            });
        };
        const reset = () => {
            state = { ...defaults };
            try {
                localStorage.removeItem(key);
                localStorage.removeItem('printpilot.fileManager.layout.v1');
            } catch (_) {}
            apply();
            save();
        };

        const bind = (selector, handler) => {
            shell.querySelectorAll(selector).forEach((button) => {
                if (button.dataset.recoveryBound === '1') return;
                button.dataset.recoveryBound = '1';
                button.addEventListener('click', handler);
            });
        };
        bind('[data-toggle-folder-pane]', (event) => {
            event.preventDefault();
            state.folderCollapsed = !state.folderCollapsed;
            apply();
            save();
        });
        bind('[data-toggle-inspector]', (event) => {
            event.preventDefault();
            state.inspectorCollapsed = !state.inspectorCollapsed;
            apply();
            save();
        });
        bind('[data-reset-file-manager-layout]', (event) => {
            event.preventDefault();
            reset();
            event.currentTarget.closest('details')?.removeAttribute('open');
        });
        bind('[data-browser-back]', (event) => { event.preventDefault(); history.back(); });
        bind('[data-browser-forward]', (event) => { event.preventDefault(); history.forward(); });

        shell.querySelectorAll('[data-pane-resizer]').forEach((resizer) => {
            if (resizer.dataset.recoveryBound === '1') return;
            resizer.dataset.recoveryBound = '1';
            resizer.addEventListener('pointerdown', (event) => {
                event.preventDefault();
                const side = resizer.dataset.paneResizer;
                const startX = event.clientX;
                const startWidth = side === 'left'
                    ? shell.querySelector('[data-folder-pane]')?.getBoundingClientRect().width || state.leftWidth
                    : shell.querySelector('[data-file-inspector]')?.getBoundingClientRect().width || state.rightWidth;
                resizer.setPointerCapture?.(event.pointerId);
                const move = (moveEvent) => {
                    const delta = moveEvent.clientX - startX;
                    if (side === 'left') state.leftWidth = startWidth + delta;
                    else state.rightWidth = startWidth - delta;
                    apply();
                };
                const end = () => {
                    resizer.removeEventListener('pointermove', move);
                    resizer.removeEventListener('pointerup', end);
                    resizer.removeEventListener('pointercancel', end);
                    save();
                };
                resizer.addEventListener('pointermove', move);
                resizer.addEventListener('pointerup', end);
                resizer.addEventListener('pointercancel', end);
            });
        });

        document.querySelectorAll('.desktop-menu').forEach((menu) => {
            menu.addEventListener('toggle', () => {
                if (!menu.open) return;
                document.querySelectorAll('.desktop-menu[open]').forEach((other) => {
                    if (other !== menu) other.removeAttribute('open');
                });
            });
        });

        apply();
        root.dataset.printpilotFileManagerReady = 'recovered';
        const alert = document.querySelector('[data-file-manager-ui-alert]');
        if (alert) alert.classList.add('is-visible');
    };

    const initializeMobileHttpsStatus = () => {
        let panel = document.querySelector('[data-mobile-https-state]');
        if (!panel || root.dataset.printpilotMobileHttpsReady === '1') return;
        root.dataset.printpilotMobileHttpsReady = '1';
        const state = panel.dataset.mobileHttpsState || '';
        if (state !== 'pending') return;

        let refreshes = 0;
        const refresh = async () => {
            if (document.hidden) return;
            try {
                const response = await fetch(window.location.href, {
                    credentials: 'same-origin',
                    cache: 'no-store',
                    headers: { 'X-PrintPilot-Status-Poll': '1' },
                });
                if (!response.ok) throw new Error(`HTTP ${response.status}`);
                const html = await response.text();
                const parsed = new DOMParser().parseFromString(html, 'text/html');
                const replacement = parsed.querySelector('[data-mobile-https-state]');
                if (!replacement) throw new Error('Status panel was not returned.');
                const nextState = replacement.dataset.mobileHttpsState || '';
                panel.replaceWith(replacement);
                panel = replacement;
                if (nextState !== 'pending') {
                    window.location.reload();
                    return;
                }
                refreshes += 1;
                if (refreshes < 60) window.setTimeout(refresh, 3000);
            } catch (error) {
                console.error('PrintPilot Mobile HTTPS status refresh failed', error);
                refreshes += 1;
                if (refreshes < 60) window.setTimeout(refresh, 5000);
            }
        };
        window.setTimeout(refresh, 1500);
        document.addEventListener('visibilitychange', () => {
            if (!document.hidden && document.querySelector('[data-mobile-https-state="pending"]')) refresh();
        });
    };

    window.addEventListener('error', (event) => {
        if (!document.querySelector('[data-file-manager]')) return;
        console.error('PrintPilot interface error', event.error || event.message);
        const alert = document.querySelector('[data-file-manager-ui-alert]');
        if (alert) alert.classList.add('is-visible');
    });

    safe('application shell', initializeApplicationShell);
    safe('File Manager', initializeFileManagerRecovery);
    safe('Mobile HTTPS status', initializeMobileHttpsStatus);
})();
