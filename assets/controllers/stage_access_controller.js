import { Controller } from '@hotwired/stimulus';
import { getComponent } from '@symfony/ux-live-component';

const compact = value => value?.replace(/\s+/g, ' ').trim() || '';

export function stageUpdate(root) {
    const heading = root.querySelector('#lots-scene-title');
    const notice = root.querySelector('.lots-notice');
    const firstParagraph = root.querySelector('.lots-scene-body .lotgd-stage-paragraph');
    const round = Array.from(root.querySelectorAll('[data-lots-round]')).at(-1);
    const combat = [];
    for (let entry = round?.nextElementSibling; entry?.tagName === 'DD'; entry = entry.nextElementSibling) {
        combat.push(compact(entry.textContent));
    }

    return {
        heading,
        scene: compact(heading?.textContent),
        detail: [compact(notice?.textContent || firstParagraph?.textContent), compact(round?.textContent), ...combat]
            .filter(Boolean).join(' ').slice(0, 420),
    };
}

export default class extends Controller {
    async connect() {
        if (this.ready) return;
        this.ready = true;
        const component = await getComponent(this.element);
        let last = stageUpdate(this.element);
        let focusBefore = null;
        this.element.addEventListener('click', event => {
            const button = event.target.closest?.('button[data-live-action-param="takeAction"]');
            if (button && document.activeElement === button) focusBefore = button;
        }, true);
        component.on('render:started', () => {
            if (this.element.contains(document.activeElement)) focusBefore = document.activeElement;
        });
        component.on('render:finished', () => {
            const current = stageUpdate(this.element);
            const changedScene = current.scene !== last.scene;
            if (changedScene) {
                const body = this.element.querySelector('.lots-scene-body');
                if (body) body.scrollTop = 0;
            }

            const moved = focusBefore && (changedScene || !focusBefore.isConnected || focusBefore.getClientRects().length === 0)
                && (document.activeElement === focusBefore || document.activeElement === document.body);
            if (moved) {
                current.heading?.focus({preventScroll: true});
            } else if (focusBefore?.isConnected && document.activeElement === document.body) {
                const button = focusBefore;
                requestAnimationFrame(() => {
                    if (document.activeElement === document.body && button.isConnected && !button.disabled) {
                        button.focus({preventScroll: true});
                    }
                });
            }

            const status = this.element.querySelector('[data-lots-stage-status]');
            if (status && (changedScene || current.detail !== last.detail)) {
                // Let focusing the new heading announce its title once.
                status.textContent = [changedScene && !moved ? current.scene : '', current.detail].filter(Boolean).join('. ');
            }
            last = current;
            focusBefore = null;
        });
    }
}
