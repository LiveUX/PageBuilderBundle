import { Controller } from '@hotwired/stimulus';
import { getComponent } from '@symfony/ux-live-component';

let lastActiveEditor = null;

export default class extends Controller {
    static targets = ['block', 'menuModal'];

    initialize() {
        this._prevFocusEl = null;
        this._prevBodyOverflow = null;
    }

    connect() {
        this.draggedBlockId = null;
        this._pendingAction = Promise.resolve();
        this._copyOriginalLabel = '';
        this._beforeUnloadHandler = (event) => {
            if (!this.element.isConnected) {
                return;
            }
            if (this.element.dataset.hasUnsaved === '1') {
                event.preventDefault();
                event.returnValue = '';
            }
        };
        this._turboBeforeVisitHandler = (event) => {
            if (event.defaultPrevented || !this.element.isConnected || this.element.dataset.hasUnsaved !== '1') {
                return;
            }
            const msg = this.element.dataset.confirmUnsaved || 'You have unsaved changes. Leave this page anyway?';
            if (!window.confirm(msg)) {
                event.preventDefault();
            }
        };
        this._activateHandler = () => {
            lastActiveEditor = this.element;
        };
        this._keyHandler = (event) => this.onKeydown(event);
        this.element.addEventListener('focusin', this._activateHandler);
        this.element.addEventListener('pointerdown', this._activateHandler);
        window.addEventListener('beforeunload', this._beforeUnloadHandler);
        document.addEventListener('turbo:before-visit', this._turboBeforeVisitHandler);
        window.addEventListener('keydown', this._keyHandler);
    }

    disconnect() {
        if (this._activateHandler) {
            this.element.removeEventListener('focusin', this._activateHandler);
            this.element.removeEventListener('pointerdown', this._activateHandler);
        }
        if (lastActiveEditor === this.element) {
            lastActiveEditor = null;
        }
        if (this._beforeUnloadHandler) {
            window.removeEventListener('beforeunload', this._beforeUnloadHandler);
        }
        if (this._turboBeforeVisitHandler) {
            document.removeEventListener('turbo:before-visit', this._turboBeforeVisitHandler);
        }
        if (this._keyHandler) {
            window.removeEventListener('keydown', this._keyHandler);
        }
        if (this._copyTimer) {
            window.clearTimeout(this._copyTimer);
            this._copyTimer = null;
        }
        if (this._copyBtn) {
            if (this._copyBtn.isConnected && (this._copyBtn.textContent || '').startsWith('✓') && this._copyOriginalLabel) {
                this._copyBtn.textContent = this._copyOriginalLabel;
            }
            this._copyBtn = null;
            this._copyOriginalLabel = '';
        }
        if (this._prevBodyOverflow !== null) {
            document.body.style.overflow = this._prevBodyOverflow;
            this._prevBodyOverflow = null;
        }
        this._prevFocusEl = null;
    }

    _byId(id) {
        if (!id) {
            return null;
        }
        const escaped = typeof CSS !== 'undefined' && typeof CSS.escape === 'function'
            ? CSS.escape(id)
            : id.replace(/([^\w-])/g, '\\$1');

        return this.element.querySelector(`#${escaped}`);
    }

    _visibleFocusables(root) {
        return Array.from(root.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'))
            .filter((el) => el instanceof HTMLElement && el.offsetParent !== null);
    }

    _isVisibleModal(modal) {
        if (!(modal instanceof Element)) {
            return false;
        }
        if (modal.closest('[hidden], [aria-hidden="true"], [inert]') !== null) {
            return false;
        }
        const style = window.getComputedStyle(modal);
        if (style.display === 'none' || style.visibility === 'hidden' || style.visibility === 'collapse') {
            return false;
        }
        if (style.display === 'contents') {
            return Array.from(modal.children).some((child) => this._isVisibleModal(child));
        }
        return modal.getClientRects().length > 0;
    }

    menuModalTargetConnected(el) {
        if (this._prevFocusEl === null && document.activeElement instanceof HTMLElement) {
            this._prevFocusEl = document.activeElement;
        }
        if (this._prevBodyOverflow === null) {
            this._prevBodyOverflow = document.body.style.overflow;
            document.body.style.overflow = 'hidden';
        }
        window.requestAnimationFrame(() => {
            if (!el.isConnected) {
                return;
            }
            const focusables = this._visibleFocusables(el);
            if (focusables.length > 0) {
                focusables[0].focus();
            } else {
                el.focus();
            }
        });
    }

    menuModalTargetDisconnected() {
        if (this._prevBodyOverflow !== null) {
            document.body.style.overflow = this._prevBodyOverflow;
            this._prevBodyOverflow = null;
        }
        if (this._prevFocusEl && this._prevFocusEl.isConnected) {
            this._prevFocusEl.focus();
        }
        this._prevFocusEl = null;
    }

    _callAction(name, params = {}) {
        const run = async () => {
            try {
                const component = await getComponent(this.element);
                await component.action(name, params);
            } catch (_) {
                // LiveComponent displays server-side error/permission state
            }
        };

        this._pendingAction = (this._pendingAction || Promise.resolve()).then(run, run);

        return this._pendingAction;
    }

    /**
     * Ctrl/Cmd+S = Save Draft (commits the focused field first), Ctrl/Cmd+Z = Undo, Esc = close settings drawer.
     */
    async onKeydown(event) {
        if (event.defaultPrevented || !this.element.isConnected) {
            return;
        }
        const key = (event.key || '').toLowerCase();
        const mod = event.ctrlKey || event.metaKey;
        const target = event.target;
        const isTyping = target instanceof HTMLElement && (target.isContentEditable || target.closest('input, textarea, select') !== null);
        const modalBackdrop = this.element.querySelector('.pb-menu-modal-backdrop');

        // Do not hijack shortcuts, Escape, or Tab while another visible modal (e.g. SweetAlert, FileManager, Bootstrap, or another editor's modal) is open
        const hasOtherModal = Array.from(document.querySelectorAll('[aria-modal="true"], dialog[open]'))
            .some((modal) => modal !== modalBackdrop && !modal.contains(this.element) && this._isVisibleModal(modal));
        if (hasOtherModal) {
            return;
        }

        if (modalBackdrop) {
            if (key === 'escape') {
                event.preventDefault();
                await this._callAction('closeMenuEditor');
                return;
            }
            if (key === 'tab') {
                const focusables = this._visibleFocusables(modalBackdrop);
                if (focusables.length === 0) {
                    event.preventDefault();
                    modalBackdrop.focus();
                    return;
                }
                const first = focusables[0];
                const last = focusables[focusables.length - 1];
                if (event.shiftKey && (document.activeElement === first || !modalBackdrop.contains(document.activeElement))) {
                    event.preventDefault();
                    last.focus();
                } else if (!event.shiftKey && (document.activeElement === last || !modalBackdrop.contains(document.activeElement))) {
                    event.preventDefault();
                    first.focus();
                }
            }
            return;
        }

        // Ignore shortcuts when focus/target belongs to another mounted PageEditor instance
        const activeNode = target instanceof Element ? target : (document.activeElement instanceof Element ? document.activeElement : null);
        const owningEditor = activeNode?.closest('.pb-editor-root');
        if (owningEditor && owningEditor !== this.element) {
            return;
        }
        if (!owningEditor && document.querySelectorAll('.pb-editor-root').length > 1 && lastActiveEditor !== this.element) {
            return;
        }

        if (mod && key === 's') {
            event.preventDefault();
            if (isTyping && document.activeElement instanceof HTMLElement) {
                document.activeElement.blur();
                await new Promise((resolve) => setTimeout(resolve, 0));
            }
            await this._callAction('saveDraft');
            return;
        }

        if (mod && key === 'z' && !event.shiftKey && !isTyping) {
            event.preventDefault();
            await this._callAction('undo');
            return;
        }

        if (key === 'escape' && !isTyping && this.element.querySelector('.pb-drawer-panel')) {
            event.preventDefault();
            await this._callAction('selectBlock', { blockId: '' });
        }
    }

    onDragStart(event) {
        const el = event.currentTarget;
        if (el.getAttribute('draggable') === 'false' || (event.target instanceof Element && event.target.closest('input, textarea, select, button, a'))) {
            event.preventDefault();
            return;
        }
        this.draggedBlockId = el.dataset.blockId;
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', this.draggedBlockId || '');
        el.classList.add('pb-dragging');
    }

    onDragOver(event) {
        const el = event.currentTarget;
        if (!this.draggedBlockId || this.draggedBlockId === el.dataset.blockId || el.getAttribute('draggable') === 'false') {
            return;
        }
        event.preventDefault();
        el.classList.add('pb-drag-over');
    }

    onDragLeave(event) {
        if (event.relatedTarget instanceof Node && event.currentTarget.contains(event.relatedTarget)) {
            return;
        }
        event.currentTarget.classList.remove('pb-drag-over');
    }

    async onDrop(event) {
        event.preventDefault();
        const target = event.currentTarget;
        target.classList.remove('pb-drag-over');
        const draggedId = this.draggedBlockId;
        this.draggedBlockId = null;
        this.blockTargets.forEach((b) => b.classList.remove('pb-dragging', 'pb-drag-over'));
        const targetId = target.dataset.blockId;

        if (!draggedId || !targetId || draggedId === targetId || target.getAttribute('draggable') === 'false') {
            return;
        }

        const ids = this.blockTargets.map((b) => b.dataset.blockId);
        const fromIdx = ids.indexOf(draggedId);
        const toIdx = ids.indexOf(targetId);
        if (fromIdx < 0 || toIdx < 0) {
            return;
        }

        const [moved] = ids.splice(fromIdx, 1);
        ids.splice(toIdx, 0, moved);

        await this._callAction('reorderBlocks', { orderedIds: ids });
    }

    onDragEnd(event) {
        event.currentTarget.classList.remove('pb-dragging');
        this.blockTargets.forEach((b) => b.classList.remove('pb-dragging', 'pb-drag-over'));
        this.draggedBlockId = null;
    }

    async onFieldChange(event) {
        const input = event.currentTarget;
        const blockId = input.dataset.blockId;
        const field = input.dataset.fieldName;
        const type = input.dataset.fieldType || 'text';
        if (!blockId || !field) {
            return;
        }

        const value = input.type === 'checkbox'
            ? (input.checked ? '1' : '0')
            : String(input.value ?? '');

        await this._callAction('updateField', {
            blockId,
            field,
            value,
            type,
        });
    }

    async onRepeaterFieldChange(event) {
        const input = event.currentTarget;
        const blockId = input.dataset.blockId;
        const field = input.dataset.fieldName;
        const index = Number.parseInt(input.dataset.itemIndex ?? '', 10);
        const subField = input.dataset.subField;
        const type = input.dataset.fieldType || 'text';
        if (!blockId || !field || Number.isNaN(index) || !subField) {
            return;
        }

        const value = input.type === 'checkbox'
            ? (input.checked ? '1' : '0')
            : String(input.value ?? '');

        await this._callAction('updateRepeaterItemField', {
            blockId,
            field,
            index,
            subField,
            value,
            type,
        });
    }

    async onMetaChange(event) {
        const input = event.currentTarget;
        const blockId = input.dataset.blockId;
        const section = input.dataset.metaSection;
        const key = input.dataset.metaKey || '';
        if (!blockId || !section) {
            return;
        }

        const value = input.type === 'checkbox'
            ? (input.checked ? '1' : '0')
            : String(input.value ?? '');

        await this._callAction('updateMeta', {
            blockId,
            section,
            key,
            value,
        });
    }

    async onImportJson(event) {
        const btn = event.currentTarget;
        const targetId = btn.dataset.sourceId;
        const textarea = this._byId(targetId);
        if (!textarea) {
            return;
        }

        await this._callAction('importJson', {
            json: String(textarea.value ?? ''),
        });
    }

    async onSlotAddBlock(event) {
        const select = event.currentTarget;
        const type = String(select.value ?? '').trim();
        const parentBlockId = select.dataset.parentId;
        const slotName = select.dataset.slotName;
        if (!type || !parentBlockId || !slotName) {
            return;
        }

        select.value = '';
        await this._callAction('addBlockToSlot', {
            parentBlockId,
            slotName,
            type,
        });
    }

    onScrollToBlock(event) {
        const blockId = event.currentTarget.dataset.scrollBlockId;
        if (!blockId) {
            return;
        }
        const target = this.element.querySelector(`[data-block-id="${CSS.escape(blockId)}"], [data-pb-child-id="${CSS.escape(blockId)}"]`);
        if (target) {
            const reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            target.scrollIntoView({ behavior: reduced ? 'auto' : 'smooth', block: 'center' });
        }
    }

    async onSelectBlock(event) {
        if (event.target instanceof Element && event.target.closest('button, input, select, textarea, .pb-slot-child')) {
            return;
        }
        if (event.target instanceof Element && event.target.closest('a')) {
            event.preventDefault();
        }
        const blockId = event.currentTarget.dataset.blockId;
        if (!blockId) {
            return;
        }

        await this._callAction('selectBlock', { blockId });
    }

    async onPickMedia(event) {
        event.preventDefault();
        const btn = event.currentTarget;
        const input = btn.closest('.pb-media-input-row')?.querySelector('input');
        if (!input) {
            return;
        }

        const applyPicked = (file) => {
            const picked = Array.isArray(file) ? file[0] : file;
            const path = picked?.url || picked?.relativePath || picked?.path || '';
            if (!path) {
                return;
            }
            input.value = path;
            input.dispatchEvent(new Event('change', { bubbles: true }));
        };

        const openFn = window.LiveUXFileManager?.open || window.LiveUXFileManager?.openPicker;
        if (typeof openFn === 'function') {
            let handledByCallback = false;
            const profile = this.element.dataset.pickerProfile || undefined;
            try {
                const result = await openFn({
                    mode: 'modal',
                    multiple: false,
                    ...(profile ? { profile } : {}),
                    onSelect: (file) => {
                        handledByCallback = true;
                        applyPicked(file);
                    },
                });
                if (!handledByCallback && result) {
                    applyPicked(result);
                }
            } catch (_) {
                // User cancelled modal
            }
            return;
        }

        const promptLabel = this.element.dataset.promptImage || 'Image URL or path:';
        const url = window.prompt(promptLabel, input.value || '');
        if (url !== null) {
            input.value = url.trim();
            input.dispatchEvent(new Event('change', { bubbles: true }));
        }
    }

    async onSelectChild(event) {
        if (event.target instanceof Element && event.target.closest('button, input, select, textarea')) {
            return;
        }
        if (event.target instanceof Element && event.target.closest('a')) {
            event.preventDefault();
        }
        event.stopPropagation();
        const blockId = event.currentTarget.dataset.blockId;
        if (!blockId) {
            return;
        }

        await this._callAction('selectBlock', { blockId });
    }

    async onPageMetaChange(event) {
        const input = event.currentTarget;
        const key = input.dataset.pageMetaKey;
        if (!key) {
            return;
        }

        const value = input.type === 'checkbox'
            ? (input.checked ? '1' : '0')
            : String(input.value ?? '');

        await this._callAction('updatePageMeta', { key, value });
    }

    async onSchedulePublish(event) {
        const sourceId = event.currentTarget.dataset.sourceId;
        const input = this._byId(sourceId);
        if (!input) {
            return;
        }

        await this._callAction('schedulePublish', { publishAt: String(input.value ?? '') });
    }

    async onCopyPage(event) {
        const btn = event.currentTarget;
        const codeEl = this._byId(btn.dataset.codeId);
        const localeEl = this._byId(btn.dataset.localeId);
        const themeEl = this._byId(btn.dataset.themeId);

        await this._callAction('copyPage', {
            targetCode: String(codeEl?.value ?? ''),
            targetLocale: String(localeEl?.value ?? ''),
            targetTheme: String(themeEl?.value ?? ''),
        });
    }

    async onSaveSection(event) {
        event.stopPropagation();
        const btn = event.currentTarget;
        const blockId = btn.dataset.blockId;
        if (!blockId) {
            return;
        }
        const promptLabel = btn.dataset.promptLabel || 'Section name:';
        const defaultName = btn.dataset.defaultName || '';
        const name = window.prompt(promptLabel, defaultName);
        if (name === null) {
            return;
        }

        await this._callAction('saveBlockAsSection', { blockId, name: name.trim() });
    }

    async onCopyText(event) {
        const btn = event.currentTarget;
        const sourceId = btn.dataset.copySource;
        const input = this._byId(sourceId);
        if (!input) {
            return;
        }
        const text = String(input.value ?? '');
        try {
            if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
                await navigator.clipboard.writeText(text);
            } else {
                input.select();
                document.execCommand('copy');
            }
            if (this._copyTimer) {
                window.clearTimeout(this._copyTimer);
                if (this._copyBtn && this._copyBtn !== btn && this._copyBtn.isConnected && (this._copyBtn.textContent || '').startsWith('✓') && this._copyOriginalLabel) {
                    this._copyBtn.textContent = this._copyOriginalLabel;
                }
            }
            const originalLabel = (this._copyBtn === btn && this._copyOriginalLabel)
                ? this._copyOriginalLabel
                : (btn.textContent || '');
            this._copyOriginalLabel = originalLabel;
            btn.textContent = `✓ ${btn.dataset.copiedLabel || 'Copied!'}`;
            this._copyBtn = btn;
            this._copyTimer = window.setTimeout(() => {
                if (btn.isConnected && (btn.textContent || '').startsWith('✓') && originalLabel) {
                    btn.textContent = originalLabel;
                }
                if (this._copyBtn === btn) {
                    this._copyBtn = null;
                    this._copyOriginalLabel = '';
                }
                this._copyTimer = null;
            }, 1600);
        } catch (_) {
            input.select();
        }
    }

    async onCreateMenu(event) {
        event.preventDefault();
        const el = event.currentTarget;
        const blockId = el.dataset.blockId;
        const inputId = el.dataset.inputId;
        const input = this._byId(inputId);
        const name = String(input?.value ?? '').trim();
        if (!blockId || !name) {
            input?.focus();
            return;
        }
        if (this._creatingMenu) {
            return;
        }

        this._creatingMenu = true;
        if (el instanceof HTMLButtonElement) {
            el.disabled = true;
        }
        try {
            await this._callAction('createMenu', { blockId, name });
        } finally {
            this._creatingMenu = false;
            if (el instanceof HTMLButtonElement) {
                el.disabled = false;
            }
        }
    }

    async onMenuBuilderSaved(event) {
        if (event.detail?.asDraft === true) {
            return;
        }
        const code = String(event.detail?.code ?? '');
        await this._callAction('onMenuSaved', { code });
    }
}
