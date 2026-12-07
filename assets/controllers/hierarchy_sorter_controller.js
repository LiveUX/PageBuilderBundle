import { Controller } from '@hotwired/stimulus';
import { getComponent } from '@symfony/ux-live-component';

export default class extends Controller {
    static targets = ['grid', 'card', 'bulkShow', 'bulkHide'];

    connect() {
        this.draggedId = null;
        this.selectedIds = new Set();
        this._pendingAction = Promise.resolve();
    }

    _callAction(name, params = {}) {
        const run = async () => {
            if (this.hasBulkShowTarget) this.bulkShowTarget.disabled = true;
            if (this.hasBulkHideTarget) this.bulkHideTarget.disabled = true;
            try {
                const component = await getComponent(this.element);
                await component.action(name, params);
            } catch (_) {
                // LiveComponent handles error state
            } finally {
                if (this.hasBulkShowTarget) this.bulkShowTarget.disabled = false;
                if (this.hasBulkHideTarget) this.bulkHideTarget.disabled = false;
            }
        };

        this._pendingAction = (this._pendingAction || Promise.resolve()).then(run, run);

        return this._pendingAction;
    }

    cardTargetDisconnected(el) {
        const id = el.dataset.nodeId;
        if (id && this.selectedIds.delete(id)) {
            this.syncBulkButtons();
        }
    }

    syncBulkButtons() {
        const hasSelection = this.selectedIds.size > 0;
        if (this.hasBulkShowTarget) this.bulkShowTarget.hidden = !hasSelection;
        if (this.hasBulkHideTarget) this.bulkHideTarget.hidden = !hasSelection;
    }

    onDragStart(event) {
        const card = event.currentTarget;
        if (card.dataset.canDrag === '0' || (event.target instanceof Element && event.target.closest('input, button, a, label'))) {
            event.preventDefault();
            return;
        }
        this.draggedId = card.dataset.nodeId;
        event.dataTransfer.effectAllowed = 'move';
        event.dataTransfer.setData('text/plain', this.draggedId || '');
        card.classList.add('pb-dragging');
    }

    onDragOver(event) {
        event.preventDefault();
        event.currentTarget.classList.add('pb-drag-over');
    }

    onDragLeave(event) {
        event.currentTarget.classList.remove('pb-drag-over');
    }

    async onDrop(event) {
        event.preventDefault();
        const targetCard = event.currentTarget;
        targetCard.classList.remove('pb-drag-over');
        const targetId = targetCard.dataset.nodeId;

        if (!this.draggedId || !targetId || this.draggedId === targetId) {
            return;
        }

        const ids = this.cardTargets.map((el) => el.dataset.nodeId);
        const fromIdx = ids.indexOf(this.draggedId);
        const toIdx = ids.indexOf(targetId);
        if (fromIdx < 0 || toIdx < 0) {
            return;
        }

        const [moved] = ids.splice(fromIdx, 1);
        ids.splice(toIdx, 0, moved);

        await this._callAction('reorder', { orderedIds: ids });
    }

    onDragEnd(event) {
        event.currentTarget.classList.remove('pb-dragging');
        this.draggedId = null;
    }

    onSelectChange(event) {
        const id = event.currentTarget.dataset.nodeId;
        if (!id) return;
        if (event.currentTarget.checked) {
            this.selectedIds.add(id);
        } else {
            this.selectedIds.delete(id);
        }
        this.syncBulkButtons();
    }

    async bulkShow() {
        if (this.selectedIds.size === 0) return;
        const ids = Array.from(this.selectedIds);
        await this._callAction('bulkToggleVisibility', { nodeIds: ids, visible: true });
        this.clearSelection();
    }

    async bulkHide() {
        if (this.selectedIds.size === 0) return;
        const ids = Array.from(this.selectedIds);
        await this._callAction('bulkToggleVisibility', { nodeIds: ids, visible: false });
        this.clearSelection();
    }

    clearSelection() {
        this.selectedIds.clear();
        this.element.querySelectorAll('.pb-vcat-select').forEach((cb) => {
            cb.checked = false;
        });
        if (this.hasBulkShowTarget) this.bulkShowTarget.hidden = true;
        if (this.hasBulkHideTarget) this.bulkHideTarget.hidden = true;
    }

    async editCover(event) {
        event.stopPropagation();
        const nodeId = event.currentTarget.dataset.nodeId;
        if (!nodeId) return;

        const applyPicked = async (file) => {
            const picked = Array.isArray(file) ? file[0] : file;
            const path = picked?.url || picked?.relativePath || picked?.path || '';
            if (!path) {
                return;
            }
            await this._callAction('updateCoverImage', { nodeId, imagePath: path });
        };

        // If LiveUX FileManager dialog bridge is present on window, use it (supports both Promise & onSelect); otherwise fallback to prompt
        const openFn = window.LiveUXFileManager?.open || window.LiveUXFileManager?.openPicker;
        if (typeof openFn === 'function') {
            let handledByCallback = false;
            try {
                const result = await openFn({
                    mode: 'modal',
                    multiple: false,
                    onSelect: async (file) => {
                        handledByCallback = true;
                        try {
                            await applyPicked(file);
                        } catch (_) {
                            // Handled inside applyPicked
                        }
                    },
                });
                if (!handledByCallback && result) {
                    await applyPicked(result);
                }
            } catch (_) {
                // User cancelled modal
            }
            return;
        }

        const promptLabel = this.element.dataset.promptCover || 'Cover image URL or path:';
        const path = window.prompt(promptLabel);
        if (path !== null) {
            await this._callAction('updateCoverImage', { nodeId, imagePath: path.trim() || null });
        }
    }
}
