import { Controller } from '@hotwired/stimulus';
import { getComponent } from '@symfony/ux-live-component';

export default class extends Controller {
    static targets = ['card', 'bulkShow', 'bulkHide'];

    connect() {
        this.draggedId = null;
        this.selectedIds = new Set();
        this._pendingAction = Promise.resolve();
        this.syncSelectionDom();
        const handler = () => this.syncSelectionDom();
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
        this.clearSelection();
        if (this._liveComponent && typeof this._liveComponent.off === 'function' && this._onRenderFinished) {
            this._liveComponent.off('render:finished', this._onRenderFinished);
        }
        this._onRenderFinished = null;
        this._liveComponent = null;
    }

    _callAction(name, params = {}) {
        const run = async () => {
            if (this.hasBulkShowTarget) this.bulkShowTarget.disabled = true;
            if (this.hasBulkHideTarget) this.bulkHideTarget.disabled = true;
            try {
                const component = await getComponent(this.element);
                await component.action(name, params);
                return true;
            } catch (_) {
                // LiveComponent handles error state
                return false;
            } finally {
                if (this.hasBulkShowTarget) this.bulkShowTarget.disabled = false;
                if (this.hasBulkHideTarget) this.bulkHideTarget.disabled = false;
            }
        };

        this._pendingAction = (this._pendingAction || Promise.resolve()).then(run, run);

        return this._pendingAction;
    }

    syncSelectionDom() {
        const presentIds = new Set();
        this.element.querySelectorAll('.pb-vcat-select').forEach((cb) => {
            const id = cb.dataset.nodeId;
            if (!id) {
                return;
            }
            presentIds.add(id);
            cb.checked = this.selectedIds.has(id);
        });
        Array.from(this.selectedIds).forEach((id) => {
            if (!presentIds.has(id)) {
                this.selectedIds.delete(id);
            }
        });
        this.syncBulkButtons();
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
        const card = event.currentTarget;
        if (!this.draggedId || this.draggedId === card.dataset.nodeId || card.dataset.canDrag === '0') {
            return;
        }
        event.preventDefault();
        card.classList.add('pb-drag-over');
    }

    onDragLeave(event) {
        if (event.relatedTarget instanceof Node && event.currentTarget.contains(event.relatedTarget)) {
            return;
        }
        event.currentTarget.classList.remove('pb-drag-over');
    }

    async onDrop(event) {
        event.preventDefault();
        const targetCard = event.currentTarget;
        targetCard.classList.remove('pb-drag-over');
        const draggedId = this.draggedId;
        this.draggedId = null;
        this.cardTargets.forEach((el) => el.classList.remove('pb-dragging', 'pb-drag-over'));
        const targetId = targetCard.dataset.nodeId;

        if (!draggedId || !targetId || draggedId === targetId || targetCard.dataset.canDrag === '0') {
            return;
        }

        const ids = this.cardTargets.map((el) => el.dataset.nodeId);
        const fromIdx = ids.indexOf(draggedId);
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
        this.cardTargets.forEach((el) => el.classList.remove('pb-dragging', 'pb-drag-over'));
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
        const ok = await this._callAction('bulkToggleVisibility', { nodeIds: ids, visible: true });
        if (ok) {
            this.clearSelection();
        }
    }

    async bulkHide() {
        if (this.selectedIds.size === 0) return;
        const ids = Array.from(this.selectedIds);
        const ok = await this._callAction('bulkToggleVisibility', { nodeIds: ids, visible: false });
        if (ok) {
            this.clearSelection();
        }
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
        const btn = event.currentTarget;
        const nodeId = btn.dataset.nodeId;
        if (!nodeId) return;
        const currentCover = btn.dataset.currentCover || '';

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
            const profile = this.element.dataset.pickerProfile || undefined;
            try {
                const result = await openFn({
                    mode: 'modal',
                    multiple: false,
                    ...(profile ? { profile } : {}),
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
        const path = window.prompt(promptLabel, currentCover);
        if (path !== null) {
            await this._callAction('updateCoverImage', { nodeId, imagePath: path.trim() || null });
        }
    }
}
