import { Controller } from '@hotwired/stimulus';
import { getComponent } from '@symfony/ux-live-component';

/**
 * Keyboard navigation (ArrowDown / ArrowUp / Enter / Escape) + ARIA activedescendant
 * for EntityPickerComponent's search dropdown.
 */
export default class extends Controller {
    static targets = ['input', 'option'];

    connect() {
        this.activeIndex = -1;
        this._syncQueued = false;
        const handler = () => {
            this.activeIndex = -1;
            if (
                this.hasInputTarget
                && this.inputTarget.getAttribute('aria-expanded') === 'false'
                && this._justSelected
            ) {
                this._justSelected = false;
                this.inputTarget.value = '';
            }
            this.scheduleSyncHighlight();
        };
        this._onOutsidePointerDown = (event) => {
            if (event.target instanceof Node && !this.element.contains(event.target)) {
                this._dismissDropdown();
            }
        };
        document.addEventListener('pointerdown', this._onOutsidePointerDown, { passive: true });
        this._onRenderFinished = handler;
        getComponent(this.element).then((component) => {
            if (this._onRenderFinished !== handler || !this.element.isConnected || typeof component?.on !== 'function') {
                return;
            }
            this._liveComponent = component;
            component.on('render:finished', handler);
        }).catch(() => {});
    }

    disconnect() {
        if (this._onOutsidePointerDown) {
            document.removeEventListener('pointerdown', this._onOutsidePointerDown);
            this._onOutsidePointerDown = null;
        }
        if (this._liveComponent && typeof this._liveComponent.off === 'function' && this._onRenderFinished) {
            this._liveComponent.off('render:finished', this._onRenderFinished);
        }
        this._onRenderFinished = null;
        this._liveComponent = null;
    }

    optionTargetConnected() {
        this.scheduleSyncHighlight();
    }

    optionTargetDisconnected() {
        this.activeIndex = -1;
        this.scheduleSyncHighlight();
    }

    scheduleSyncHighlight() {
        if (this._syncQueued) {
            return;
        }
        this._syncQueued = true;
        queueMicrotask(() => {
            this._syncQueued = false;
            if (this.element.isConnected) {
                this.syncHighlight();
            }
        });
    }

    onInput() {
        if (this.activeIndex !== -1) {
            this.activeIndex = -1;
            this.syncHighlight();
        }
    }

    onKeydown(event) {
        if (event.isComposing || event.keyCode === 229) {
            return;
        }
        const options = this.optionTargets;
        if (event.key === 'Escape') {
            this.activeIndex = -1;
            this.syncHighlight();
            if (this.hasInputTarget && this.inputTarget.value !== '') {
                event.preventDefault();
                this.inputTarget.value = '';
                this.inputTarget.dispatchEvent(new Event('input', { bubbles: true }));
            }
            return;
        }

        if (options.length === 0) {
            return;
        }

        if (event.key === 'ArrowDown') {
            event.preventDefault();
            this.activeIndex = (this.activeIndex + 1) % options.length;
            this.syncHighlight(true);
            return;
        }

        if (event.key === 'ArrowUp') {
            event.preventDefault();
            this.activeIndex = this.activeIndex <= 0 ? options.length - 1 : this.activeIndex - 1;
            this.syncHighlight(true);
            return;
        }

        if (event.key === 'Enter' && this.activeIndex >= 0 && this.activeIndex < options.length) {
            event.preventDefault();
            const chosen = options[this.activeIndex];
            this.activeIndex = -1;
            this._justSelected = true;
            if (this.hasInputTarget) {
                this.inputTarget.value = '';
            }
            this.syncHighlight();
            chosen.click();
        }
    }

    onFocusOut(event) {
        // Only dismiss on keyboard focus transfers to an element outside the picker;
        // Safari button clicks & scrollbar drags report relatedTarget === null and are handled by _onOutsidePointerDown.
        if (event.relatedTarget instanceof Node && !this.element.contains(event.relatedTarget)) {
            this._dismissDropdown();
        }
    }

    _dismissDropdown() {
        this.activeIndex = -1;
        this.syncHighlight();
        if (this.hasInputTarget && this.inputTarget.getAttribute('aria-expanded') === 'true' && this.inputTarget.value !== '') {
            this.inputTarget.value = '';
            this.inputTarget.dispatchEvent(new Event('input', { bubbles: true }));
        }
    }

    onOptionPointerDown(event) {
        // Keep focus inside inputTarget across mouse/touch clicks and avoid premature focusout
        event.preventDefault();
    }

    onOptionClick() {
        this.activeIndex = -1;
        this._justSelected = true;
        if (this.hasInputTarget) {
            this.inputTarget.value = '';
        }
        this.syncHighlight();
    }

    onHoverOption(event) {
        const idx = this.optionTargets.indexOf(event.currentTarget);
        if (idx >= 0 && idx !== this.activeIndex) {
            this.activeIndex = idx;
            this.syncHighlight(false);
        }
    }

    syncHighlight(scrollIntoView = false) {
        const options = this.optionTargets;
        if (this.activeIndex >= options.length) {
            this.activeIndex = options.length - 1;
        }

        let activeId = '';
        options.forEach((opt, idx) => {
            const isActive = idx === this.activeIndex;
            opt.classList.toggle('pb-picker-option-active', isActive);
            opt.setAttribute('aria-selected', isActive ? 'true' : 'false');
            if (isActive) {
                activeId = opt.id || '';
                if (scrollIntoView) {
                    opt.scrollIntoView({ block: 'nearest' });
                }
            }
        });

        if (this.hasInputTarget) {
            if (activeId !== '') {
                this.inputTarget.setAttribute('aria-activedescendant', activeId);
            } else {
                this.inputTarget.removeAttribute('aria-activedescendant');
            }
        }
    }
}
