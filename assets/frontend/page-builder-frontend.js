/* LiveUX PageBuilder Bundle — CSP-Safe Zero-Dependency Frontend Runtime */
(() => {
    if (window.__liveuxPageBuilderFrontendBound) {
        return;
    }
    window.__liveuxPageBuilderFrontendBound = true;

    const stepHero = (hero, dir) => {
        const slides = hero.querySelectorAll('.pb-core-hero-slide');
        if (slides.length < 2) {
            return;
        }
        const current = Number.parseInt(hero.dataset.pbHeroIndex || '0', 10) || 0;
        const next = (((current + dir) % slides.length) + slides.length) % slides.length;
        hero.dataset.pbHeroIndex = String(next);
        slides.forEach((slide, idx) => {
            slide.classList.toggle('pb-slide-active', idx === next);
        });
        const counter = hero.querySelector('[data-pb-hero-counter]');
        if (counter) {
            counter.textContent = `${next + 1} / ${slides.length}`;
        }
    };

    const activateTab = (tabBtn, moveFocus) => {
        const container = tabBtn.closest('[data-pb-tabs]');
        if (!container) {
            return;
        }
        const targetKey = tabBtn.dataset.pbTabBtn;
        container.querySelectorAll('[data-pb-tab-btn]').forEach((btn) => {
            const active = btn.dataset.pbTabBtn === targetKey;
            btn.setAttribute('aria-selected', active ? 'true' : 'false');
            btn.setAttribute('tabindex', active ? '0' : '-1');
            btn.dataset.pbTabActive = active ? '1' : '0';
        });
        container.querySelectorAll('[data-pb-tab-panel]').forEach((panel) => {
            panel.hidden = panel.dataset.pbTabPanel !== targetKey;
        });
        if (moveFocus) {
            tabBtn.focus();
        }
    };

    document.addEventListener('keydown', (event) => {
        if (!(event.target instanceof Element)) {
            return;
        }
        const tabBtn = event.target.closest('[data-pb-tab-btn][role="tab"]');
        if (!tabBtn) {
            return;
        }
        const container = tabBtn.closest('[data-pb-tabs]');
        if (!container) {
            return;
        }
        const tabs = Array.from(container.querySelectorAll('[data-pb-tab-btn][role="tab"]'));
        const idx = tabs.indexOf(tabBtn);
        if (idx === -1 || tabs.length < 2) {
            return;
        }
        const isRtl = window.getComputedStyle(tabBtn).direction === 'rtl';
        let nextIdx = -1;
        if (event.key === 'ArrowRight') {
            nextIdx = isRtl ? (idx - 1 + tabs.length) % tabs.length : (idx + 1) % tabs.length;
        } else if (event.key === 'ArrowLeft') {
            nextIdx = isRtl ? (idx + 1) % tabs.length : (idx - 1 + tabs.length) % tabs.length;
        } else if (event.key === 'Home') {
            nextIdx = 0;
        } else if (event.key === 'End') {
            nextIdx = tabs.length - 1;
        }
        if (nextIdx >= 0) {
            event.preventDefault();
            activateTab(tabs[nextIdx], true);
        }
    });

    document.addEventListener('click', (event) => {
        if (!(event.target instanceof Element)) {
            return;
        }
        const dismissBtn = event.target.closest('[data-pb-dismiss]');
        if (dismissBtn) {
            const banner = dismissBtn.closest('.pb-core-announcement');
            if (banner) {
                const blockId = banner.dataset.pbBlockId;
                if (blockId && banner.closest('.pb-editor-root') === null) {
                    try {
                        window.sessionStorage.setItem(`pb_ann_dismissed_${blockId}`, '1');
                    } catch (_) {
                        // Storage may be unavailable in private contexts
                    }
                }
                banner.remove();
            }
            return;
        }

        const navBtn = event.target.closest('[data-pb-hero-nav]');
        if (navBtn) {
            const hero = navBtn.closest('.pb-core-hero');
            if (hero) {
                stepHero(hero, navBtn.dataset.pbHeroNav === 'prev' ? -1 : 1);
            }
            return;
        }

        const tabBtn = event.target.closest('[data-pb-tab-btn]');
        if (tabBtn) {
            activateTab(tabBtn, false);
            return;
        }

        const inertLink = event.target.closest('[data-pb-editor-inert="1"]');
        if (inertLink) {
            event.preventDefault();
            return;
        }

        const videoFacade = event.target.closest('[data-pb-video-embed]');
        if (videoFacade) {
            loadVideoFacade(videoFacade);
            return;
        }

        const interactive = event.target.closest('a, button');
        if (interactive && !interactive.closest('.pb-editor-root')) {
            trackBlockClick(interactive);
        }
    });

    const findPageConfig = (node) => {
        let cursor = node;
        while (cursor && cursor !== document.body) {
            let prev = cursor.previousElementSibling;
            while (prev) {
                if (prev.hasAttribute('data-pb-page-config')) {
                    return prev;
                }
                prev = prev.previousElementSibling;
            }
            cursor = cursor.parentElement;
        }
        return document.querySelector('[data-pb-page-config]');
    };

    const trackBlockClick = (target) => {
        const blockEl = target.closest('[data-pb-block-id]');
        if (!blockEl) {
            return;
        }
        const cfg = findPageConfig(blockEl);
        const expEl = target.closest('[data-pb-exp]');
        const detail = {
            pageKey: cfg?.dataset.pbPage || '',
            blockId: blockEl.dataset.pbBlockId || '',
            blockType: blockEl.dataset.pbBlockType || '',
            action: 'click',
            experiment: expEl?.dataset.pbExp || '',
            variant: expEl?.dataset.pbVariant || '',
            href: target instanceof HTMLAnchorElement ? (target.getAttribute('href') || '').slice(0, 300) : '',
            label: (target.textContent || target.getAttribute('aria-label') || '').trim().slice(0, 120),
        };
        if (!detail.blockId || !detail.blockType) {
            return;
        }

        window.dispatchEvent(new CustomEvent('liveux:pb:click', { detail }));

        const endpoint = cfg?.dataset.pbTrackEndpoint || '';
        if (!endpoint) {
            return;
        }
        const body = JSON.stringify(detail);
        try {
            if (navigator.sendBeacon) {
                navigator.sendBeacon(endpoint, new Blob([body], { type: 'application/json' }));
            } else {
                fetch(endpoint, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body, keepalive: true }).catch(() => {});
            }
        } catch (_) {
            // Never block navigation if beacon fails
        }
    };

    document.addEventListener('submit', async (event) => {
        const form = event.target instanceof HTMLFormElement ? event.target : null;
        if (!form || form.dataset.pbForm !== '1' || form.closest('.pb-editor-root')) {
            return;
        }
        const action = form.getAttribute('action') || '';
        if (!action || action === '#') {
            return;
        }
        event.preventDefault();

        const submitBtn = form.querySelector('button[type="submit"]');
        const statusEl = form.querySelector('[data-pb-form-status]');
        if (submitBtn) {
            submitBtn.disabled = true;
        }
        if (statusEl) {
            statusEl.hidden = true;
            statusEl.classList.remove('pb-form-ok', 'pb-form-err');
        }

        let submitUrl = action;
        if (window.location.search) {
            try {
                const targetUrl = new URL(action, window.location.origin);
                if (targetUrl.origin === window.location.origin) {
                    const pageParams = new URLSearchParams(window.location.search);
                    pageParams.forEach((val, key) => {
                        if (!targetUrl.searchParams.has(key)) {
                            targetUrl.searchParams.set(key, val);
                        }
                    });
                    submitUrl = targetUrl.pathname + targetUrl.search;
                }
            } catch (_) {
                submitUrl = action;
            }
        }

        try {
            const response = await fetch(submitUrl, {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: new FormData(form),
            });
            const data = await response.json().catch(() => ({}));
            const ok = response.ok && data.ok === true;
            const errList = data.errors && typeof data.errors === 'object' ? Object.values(data.errors) : [];
            const message = errList.length > 0
                ? errList.join(' ')
                : (data.message || (ok ? 'Submitted.' : (form.dataset.pbErrorFallback || 'Could not submit the form.')));

            if (statusEl) {
                statusEl.textContent = message;
                statusEl.classList.add(ok ? 'pb-form-ok' : 'pb-form-err');
                statusEl.hidden = false;
            }
            if (ok) {
                form.reset();
                window.dispatchEvent(new CustomEvent('liveux:pb:form-submitted', {
                    detail: { formName: form.dataset.pbFormName || '' },
                }));
            }
        } catch (_) {
            if (statusEl) {
                statusEl.textContent = form.dataset.pbErrorFallback || 'Could not submit the form.';
                statusEl.classList.add('pb-form-err');
                statusEl.hidden = false;
            }
        } finally {
            if (submitBtn) {
                submitBtn.disabled = false;
            }
        }
    });

    const ALLOWED_EMBED = /^https:\/\/(www\.youtube-nocookie\.com\/embed\/[A-Za-z0-9_-]{11}|player\.vimeo\.com\/video\/\d{6,12})(\?|$)/;

    const loadVideoFacade = (facade) => {
        // Never load third-party players inside the Studio editor canvas
        if (facade.closest('.pb-editor-root')) {
            return;
        }
        const src = facade.dataset.pbVideoEmbed || '';
        if (!ALLOWED_EMBED.test(src)) {
            return;
        }
        const iframe = document.createElement('iframe');
        iframe.src = src;
        iframe.title = facade.dataset.pbVideoTitle || 'Video';
        iframe.allow = 'autoplay; encrypted-media; picture-in-picture; fullscreen';
        iframe.allowFullscreen = true;
        iframe.referrerPolicy = 'strict-origin-when-cross-origin';
        iframe.tabIndex = -1;
        facade.replaceWith(iframe);
        iframe.focus();
    };

    const pad2 = (n) => String(n).padStart(2, '0');

    const tickCountdowns = () => {
        if (document.visibilityState === 'hidden') {
            return;
        }
        const items = document.querySelectorAll('[data-pb-countdown-end]');
        if (items.length === 0) {
            if (window.__liveuxPbCountdownTimer) {
                window.clearInterval(window.__liveuxPbCountdownTimer);
                window.__liveuxPbCountdownTimer = null;
            }
            return;
        }
        const now = Date.now();
        items.forEach((el) => {
            const end = Date.parse(el.dataset.pbCountdownEnd || '');
            if (Number.isNaN(end)) {
                return;
            }
            const diff = Math.max(0, Math.floor((end - now) / 1000));
            const units = el.querySelector('.pb-core-countdown-units');
            const msg = el.querySelector('[data-pb-cd-expired]');
            if (diff === 0) {
                if (el.dataset.pbCountdownDone === '1') {
                    return;
                }
                el.dataset.pbCountdownDone = '1';
                const inEditor = el.closest('.pb-editor-root') !== null;
                if (el.dataset.pbCountdownHide === '1' && !inEditor) {
                    el.hidden = true;
                    return;
                }
                if (units) {
                    units.hidden = true;
                }
                if (msg) {
                    msg.hidden = false;
                }
                return;
            }
            if (el.dataset.pbCountdownDone === '1') {
                delete el.dataset.pbCountdownDone;
                el.hidden = false;
                if (units) {
                    units.hidden = false;
                }
                if (msg) {
                    msg.hidden = true;
                }
            }
            const parts = { d: Math.floor(diff / 86400), h: Math.floor((diff % 86400) / 3600), m: Math.floor((diff % 3600) / 60), s: diff % 60 };
            Object.keys(parts).forEach((key) => {
                const node = el.querySelector(`[data-pb-cd="${key}"]`);
                const text = pad2(parts[key]);
                if (node && node.textContent !== text) {
                    node.textContent = text;
                }
            });
        });
    };

    const initAnnouncements = () => {
        document.querySelectorAll('.pb-core-announcement[data-pb-block-id]').forEach((banner) => {
            if (banner.closest('.pb-editor-root') !== null) {
                return;
            }
            const blockId = banner.dataset.pbBlockId;
            if (!blockId) {
                return;
            }
            try {
                if (window.sessionStorage.getItem(`pb_ann_dismissed_${blockId}`) === '1') {
                    banner.remove();
                }
            } catch (_) {
                // Storage unavailable
            }
        });
    };

    const initCountdowns = () => {
        if (!document.querySelector('[data-pb-countdown-end]')) {
            return;
        }
        tickCountdowns();
        if (!window.__liveuxPbCountdownTimer) {
            window.__liveuxPbCountdownTimer = window.setInterval(tickCountdowns, 1000);
        }
    };

    const initAutoplay = () => {
        if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            return;
        }
        document.querySelectorAll('.pb-core-hero[data-pb-hero-autoplay="1"]').forEach((hero) => {
            if (hero.dataset.pbAutoplayInit === '1') {
                return;
            }
            const slides = hero.querySelectorAll('.pb-core-hero-slide');
            if (slides.length < 2) {
                return;
            }
            hero.dataset.pbAutoplayInit = '1';
            const rawMs = Number.parseInt(hero.dataset.pbHeroInterval || '5000', 10);
            const intervalMs = Number.isFinite(rawMs) ? Math.min(15000, Math.max(2000, rawMs)) : 5000;
            let paused = false;
            const onPause = () => { paused = true; };
            const onResume = () => { paused = false; };
            hero.addEventListener('mouseenter', onPause);
            hero.addEventListener('mouseleave', onResume);
            hero.addEventListener('focusin', onPause);
            hero.addEventListener('focusout', onResume);
            const timer = window.setInterval(() => {
                if (!hero.isConnected) {
                    if (typeof hero.__pbCleanup === 'function') {
                        hero.__pbCleanup();
                    }
                    return;
                }
                if (!paused && document.visibilityState === 'visible') {
                    stepHero(hero, 1);
                }
            }, intervalMs);
            hero.__pbCleanup = () => {
                window.clearInterval(timer);
                hero.removeEventListener('mouseenter', onPause);
                hero.removeEventListener('mouseleave', onResume);
                hero.removeEventListener('focusin', onPause);
                hero.removeEventListener('focusout', onResume);
                delete hero.dataset.pbAutoplayInit;
                delete hero.__pbCleanup;
            };
        });
    };

    const initAll = () => {
        initAnnouncements();
        initAutoplay();
        initCountdowns();
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initAll, { once: true });
    } else {
        initAll();
    }
    document.addEventListener('turbo:load', initAll);
    document.addEventListener('live:render', initAll);
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible' && document.querySelector('[data-pb-countdown-end]')) {
            tickCountdowns();
        }
    });
    document.addEventListener('turbo:before-cache', () => {
        document.querySelectorAll('.pb-core-hero[data-pb-autoplay-init="1"]').forEach((hero) => {
            if (typeof hero.__pbCleanup === 'function') {
                hero.__pbCleanup();
            } else {
                delete hero.dataset.pbAutoplayInit;
            }
        });
        if (window.__liveuxPbCountdownTimer) {
            window.clearInterval(window.__liveuxPbCountdownTimer);
            window.__liveuxPbCountdownTimer = null;
        }
    });
})();
