'use strict';

// Initialize separately so an unrelated feature error cannot disable navigation menus.
(() => {
    const menus = [...document.querySelectorAll('.desktop-menu')];
    const picker = document.querySelector('.file-column-picker');
    const header = document.querySelector('.file-details-header');
    const headerMenu = document.createElement('div');
    headerMenu.className = 'desktop-menu-popover column-header-menu';
    headerMenu.hidden = true;
    headerMenu.setAttribute('aria-label', 'Show or hide columns');
    document.body.append(headerMenu);
    let placeholder = null;
    const closeHeader = () => {
        if (placeholder && picker) {placeholder.replaceWith(picker);placeholder = null;}
        headerMenu.hidden = true;
    };
    if (picker && header) header.addEventListener('contextmenu', event => {
        event.preventDefault();
        closeHeader();
        for (const menu of menus) menu.open = false;
        placeholder = document.createComment('column-controls');
        picker.replaceWith(placeholder);headerMenu.append(picker);headerMenu.hidden = false;
        headerMenu.style.maxWidth = `${Math.max(0,window.innerWidth-16)}px`;
        headerMenu.style.maxHeight = `${Math.max(0,window.innerHeight-16)}px`;
        headerMenu.style.overflowY = 'auto';
        headerMenu.style.left = `${Math.max(8,Math.min(event.clientX,window.innerWidth-headerMenu.offsetWidth-8))}px`;
        headerMenu.style.top = `${Math.max(8,Math.min(event.clientY,window.innerHeight-headerMenu.offsetHeight-8))}px`;
        picker.querySelector('input:not([disabled])')?.focus({preventScroll:true});
    });
    const place = menu => {
        if (!menu.open) return;
        const panel = menu.querySelector('.desktop-menu-popover');
        const summary = menu.querySelector('summary');
        if (!panel || !summary) return;
        const rect = summary.getBoundingClientRect();
        const margin = 8;
        panel.style.maxWidth = `${Math.max(0, window.innerWidth - margin * 2)}px`;
        panel.style.maxHeight = `${Math.max(0, window.innerHeight - margin * 2)}px`;
        panel.style.overflowY = 'auto';
        const below = window.innerHeight - rect.bottom - margin - 4;
        const above = rect.top - margin - 4;
        const upward = below < 160 && above > below;
        panel.style.maxHeight = `${Math.max(0, upward ? above : below)}px`;
        panel.style.top = `${upward ? Math.max(margin, rect.top - panel.offsetHeight - 4) : rect.bottom + 4}px`;
        panel.style.left = `${Math.max(margin, Math.min(rect.left, window.innerWidth - panel.offsetWidth - margin))}px`;
    };
    for (const menu of menus) {
        menu.addEventListener('toggle', () => {
            if (!menu.open) return;
            closeHeader();
            for (const other of menus) if (other !== menu) other.open = false;
            place(menu);
        });
        menu.addEventListener('click', event => {
            if (!(event.target instanceof Element)) return;
            const action = event.target.closest('a, button');
            if (action && !action.matches('[data-reset-columns]') && !action.disabled) menu.open = false;
        });
    }
    document.addEventListener('pointerdown', event => {
        if (!headerMenu.contains(event.target)) closeHeader();
        if (!(event.target instanceof Element) || event.target.closest('.desktop-menu')) return;
        for (const menu of menus) menu.open = false;
    });
    document.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        closeHeader();
        for (const menu of menus) if (menu.open) {menu.open = false;menu.querySelector('summary')?.focus();}
    });
    window.addEventListener('resize', () => {closeHeader();menus.forEach(place);});
    window.addEventListener('scroll', event => {
        if (event.target instanceof Element && event.target.closest('.desktop-menu-popover')) return;
        menus.forEach(place);
    }, true);
})();
