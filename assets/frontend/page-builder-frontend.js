/* LiveUX PageBuilder Bundle — CSP-Safe Zero-Dependency Frontend Runtime */
(() => {
    if (typeof window === 'undefined' || typeof document === 'undefined' || window.__liveuxPageBuilderFrontendBound) {
        return;
    }
    window.__liveuxPageBuilderFrontendBound = true;

    const stepHero = (hero, dir, announce = false) => {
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
            counter.setAttribute('aria-live', announce ? 'polite' : 'off');
            counter.textContent = `${next + 1} / ${slides.length}`;
        }
    };

    const activateTab = (tabBtn, moveFocus) => {
        const container = tabBtn.closest('[data-pb-tabs]');
        if (!container) {
            return;
        }
        const targetKey = tabBtn.dataset.pbTabBtn;
        Array.from(container.querySelectorAll('[data-pb-tab-btn]'))
            .filter((btn) => btn.closest('[data-pb-tabs]') === container)
            .forEach((btn) => {
                const active = btn.dataset.pbTabBtn === targetKey;
                btn.setAttribute('aria-selected', active ? 'true' : 'false');
                btn.setAttribute('tabindex', active ? '0' : '-1');
                btn.dataset.pbTabActive = active ? '1' : '0';
            });
        Array.from(container.querySelectorAll('[data-pb-tab-panel]'))
            .filter((panel) => panel.closest('[data-pb-tabs]') === container)
            .forEach((panel) => {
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
        const tabs = Array.from(container.querySelectorAll('[data-pb-tab-btn][role="tab"]'))
            .filter((btn) => (
                btn.closest('[data-pb-tabs]') === container
                && !btn.hidden
                && !btn.matches(':disabled')
                && btn.getAttribute('aria-disabled') !== 'true'
            ));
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
                        window.sessionStorage.setItem(announcementStorageKey(banner, blockId), '1');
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
                stepHero(hero, navBtn.dataset.pbHeroNav === 'prev' ? -1 : 1, true);
            }
            return;
        }

        const tabBtn = event.target.closest('[data-pb-tab-btn]');
        if (tabBtn) {
            if (tabBtn instanceof HTMLAnchorElement) {
                event.preventDefault();
            }
            if (!tabBtn.hidden && !tabBtn.matches(':disabled') && tabBtn.getAttribute('aria-disabled') !== 'true') {
                activateTab(tabBtn, false);
            }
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
        while (cursor && cursor !== document.documentElement) {
            let prev = cursor.previousElementSibling;
            while (prev) {
                if (prev.hasAttribute('data-pb-page-config')) {
                    return prev;
                }
                prev = prev.previousElementSibling;
            }
            cursor = cursor.parentElement;
        }
        return null;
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
            label: ((target.textContent || '').trim() || (target.getAttribute('aria-label') || '').trim()).slice(0, 120),
        };
        if (!detail.blockId || !detail.blockType) {
            return;
        }

        window.dispatchEvent(new CustomEvent('liveux:pb:click', { detail }));

        const endpoint = cfg?.dataset.pbTrackEndpoint || '';
        if (!endpoint) {
            return;
        }
        let safeEndpoint = '';
        try {
            const parsedEndpoint = new URL(endpoint, window.location.origin);
            if (parsedEndpoint.origin === window.location.origin) {
                safeEndpoint = parsedEndpoint.pathname + parsedEndpoint.search;
            }
        } catch (_) {
            safeEndpoint = '';
        }
        if (!safeEndpoint) {
            return;
        }
        const body = JSON.stringify(detail);
        try {
            if (navigator.sendBeacon) {
                navigator.sendBeacon(safeEndpoint, new Blob([body], { type: 'application/json' }));
            } else {
                fetch(safeEndpoint, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body, keepalive: true }).catch(() => {});
            }
        } catch (_) {
            // Never block navigation if beacon fails
        }
    };

    const formGetAttr = (el, name) => Element.prototype.getAttribute.call(el, name);
    const formSetAttr = (el, name, val) => Element.prototype.setAttribute.call(el, name, val);
    const formRemoveAttr = (el, name) => Element.prototype.removeAttribute.call(el, name);
    const formClosest = (el, sel) => Element.prototype.closest.call(el, sel);
    const formQuery = (el, sel) => Element.prototype.querySelector.call(el, sel);

    document.addEventListener('submit', async (event) => {
        if (event.defaultPrevented) {
            return;
        }
        const form = event.target instanceof HTMLFormElement ? event.target : null;
        if (!form || formGetAttr(form, 'data-pb-form') !== '1' || formClosest(form, '.pb-editor-root')) {
            return;
        }
        const action = formGetAttr(form, 'action') || '';
        event.preventDefault();
        if (formGetAttr(form, 'data-pb-submitting') === '1') {
            return;
        }
        const statusEl = formQuery(form, '[data-pb-form-status]');
        const fallbackErr = formGetAttr(form, 'data-pb-error-fallback') || 'Could not submit the form.';
        if (!action || action === '#') {
            if (statusEl) {
                statusEl.textContent = fallbackErr;
                statusEl.classList.remove('pb-form-ok');
                statusEl.classList.add('pb-form-err');
                statusEl.hidden = false;
            }
            return;
        }

        formSetAttr(form, 'data-pb-submitting', '1');
        const submitBtn = formQuery(form, 'button[type="submit"]');
        if (submitBtn) {
            submitBtn.disabled = true;
        }
        if (statusEl) {
            statusEl.hidden = true;
            statusEl.classList.remove('pb-form-ok', 'pb-form-err');
        }

        let submitUrl = '';
        try {
            const targetUrl = new URL(action, window.location.origin);
            if (targetUrl.origin === window.location.origin) {
                if (window.location.search) {
                    const pageParams = new URLSearchParams(window.location.search);
                    let forwarded = 0;
                    pageParams.forEach((val, key) => {
                        if (forwarded >= 16 || key.startsWith('_pb_') || key.length > 48 || val.length > 200) {
                            return;
                        }
                        if (!targetUrl.searchParams.has(key)) {
                            targetUrl.searchParams.set(key, val);
                            forwarded += 1;
                        }
                    });
                }
                submitUrl = targetUrl.pathname + targetUrl.search;
            }
        } catch (_) {
            submitUrl = '';
        }
        if (!submitUrl) {
            formRemoveAttr(form, 'data-pb-submitting');
            if (submitBtn) {
                submitBtn.disabled = false;
            }
            if (statusEl) {
                statusEl.textContent = fallbackErr;
                statusEl.classList.remove('pb-form-ok');
                statusEl.classList.add('pb-form-err');
                statusEl.hidden = false;
            }
            return;
        }

        const abortController = typeof AbortController === 'function' ? new AbortController() : null;
        const timeoutId = abortController ? window.setTimeout(() => abortController.abort(), 30000) : null;

        let submittedOk = false;
        try {
            const response = await fetch(submitUrl, {
                method: 'POST',
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: new FormData(form),
                signal: abortController ? abortController.signal : undefined,
            });
            const raw = await response.json().catch(() => null);
            const data = raw && typeof raw === 'object' ? raw : {};
            const ok = response.ok && data.ok === true;
            const errList = data.errors && typeof data.errors === 'object' ? Object.values(data.errors) : [];
            const message = errList.length > 0
                ? errList.join(' ')
                : (data.message || (ok ? 'Submitted.' : fallbackErr));

            if (statusEl) {
                statusEl.textContent = message;
                statusEl.classList.remove(ok ? 'pb-form-err' : 'pb-form-ok');
                statusEl.classList.add(ok ? 'pb-form-ok' : 'pb-form-err');
                statusEl.hidden = false;
            }
            submittedOk = ok;
        } catch (_) {
            if (statusEl) {
                statusEl.textContent = fallbackErr;
                statusEl.classList.remove('pb-form-ok');
                statusEl.classList.add('pb-form-err');
                statusEl.hidden = false;
            }
        } finally {
            if (timeoutId !== null) {
                window.clearTimeout(timeoutId);
            }
            formRemoveAttr(form, 'data-pb-submitting');
            if (submitBtn) {
                submitBtn.disabled = false;
            }
        }

        if (submittedOk) {
            HTMLFormElement.prototype.reset.call(form);
            window.dispatchEvent(new CustomEvent('liveux:pb:form-submitted', {
                detail: { formName: formGetAttr(form, 'data-pb-form-name') || '' },
            }));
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
        iframe.setAttribute('sandbox', 'allow-scripts allow-same-origin allow-presentation allow-popups');
        iframe.allowFullscreen = true;
        iframe.referrerPolicy = 'strict-origin-when-cross-origin';
        iframe.dataset.pbVideoIframe = '1';
        iframe.__pbFacade = facade;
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
        let hasActiveTimer = false;
        items.forEach((el) => {
            const inEditor = el.closest('.pb-editor-root') !== null;
            const end = Date.parse(el.dataset.pbCountdownEnd || '');
            if (Number.isNaN(end)) {
                return;
            }
            const diff = Math.max(0, Math.floor((end - now) / 1000));
            const units = el.querySelector('.pb-core-countdown-units');
            const msg = el.querySelector('[data-pb-cd-expired]');
            if (diff === 0) {
                if (inEditor) {
                    hasActiveTimer = true;
                }
                if (el.dataset.pbCountdownDone === '1') {
                    return;
                }
                el.dataset.pbCountdownDone = '1';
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
            hasActiveTimer = true;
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
        if (!hasActiveTimer && window.__liveuxPbCountdownTimer) {
            window.clearInterval(window.__liveuxPbCountdownTimer);
            window.__liveuxPbCountdownTimer = null;
        }
    };

    const announcementStorageKey = (banner, blockId) => {
        const pageScope = findPageConfig(banner)?.dataset.pbPage || window.location.pathname || 'default';

        return `pb_ann_dismissed_${pageScope}_${blockId}`;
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
                if (window.sessionStorage.getItem(announcementStorageKey(banner, blockId)) === '1') {
                    banner.remove();
                }
            } catch (_) {
                // Storage unavailable
            }
        });
    };

    const initHeroes = () => {
        document.querySelectorAll('.pb-core-hero').forEach((hero) => {
            const slides = hero.querySelectorAll('.pb-core-hero-slide');
            if (slides.length === 0) {
                delete hero.dataset.pbHeroIndex;
                return;
            }
            const rawIdx = Number.parseInt(hero.dataset.pbHeroIndex || '0', 10);
            const activeIdx = Number.isFinite(rawIdx)
                ? Math.min(slides.length - 1, Math.max(0, rawIdx))
                : 0;
            hero.dataset.pbHeroIndex = String(activeIdx);
            slides.forEach((slide, idx) => {
                slide.classList.toggle('pb-slide-active', idx === activeIdx);
            });
            const counter = hero.querySelector('[data-pb-hero-counter]');
            if (counter) {
                counter.textContent = `${activeIdx + 1} / ${slides.length}`;
            }
        });
    };

    const initCountdowns = () => {
        if (!document.querySelector('[data-pb-countdown-end]')) {
            if (window.__liveuxPbCountdownTimer) {
                window.clearInterval(window.__liveuxPbCountdownTimer);
                window.__liveuxPbCountdownTimer = null;
            }
            return;
        }
        tickCountdowns();
        if (!window.__liveuxPbCountdownTimer) {
            window.__liveuxPbCountdownTimer = window.setInterval(tickCountdowns, 1000);
        }
    };

    const initAutoplay = () => {
        const reducedMotion = Boolean(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
        document.querySelectorAll('.pb-core-hero').forEach((hero) => {
            const slides = hero.querySelectorAll('.pb-core-hero-slide');
            const wantsAutoplay = !reducedMotion && hero.dataset.pbHeroAutoplay === '1' && slides.length >= 2;
            const rawMs = Number.parseInt(hero.dataset.pbHeroInterval || '5000', 10);
            const intervalMs = Number.isFinite(rawMs) ? Math.min(15000, Math.max(2000, rawMs)) : 5000;

            if (!wantsAutoplay) {
                if (typeof hero.__pbCleanup === 'function') {
                    hero.__pbCleanup();
                }
                return;
            }
            if (typeof hero.__pbCleanup === 'function') {
                if (hero.__pbIntervalMs === intervalMs) {
                    return;
                }
                hero.__pbCleanup();
            }

            let hovered = false;
            let focused = false;
            const onMouseEnter = () => { hovered = true; };
            const onMouseLeave = () => { hovered = false; };
            const onFocusIn = () => { focused = true; };
            const onFocusOut = (event) => {
                if (!(event.relatedTarget instanceof Node) || !hero.contains(event.relatedTarget)) {
                    focused = false;
                }
            };
            hero.addEventListener('mouseenter', onMouseEnter);
            hero.addEventListener('mouseleave', onMouseLeave);
            hero.addEventListener('focusin', onFocusIn);
            hero.addEventListener('focusout', onFocusOut);
            const timer = window.setInterval(() => {
                if (!hero.isConnected || hero.dataset.pbHeroAutoplay !== '1' || hero.querySelectorAll('.pb-core-hero-slide').length < 2) {
                    if (typeof hero.__pbCleanup === 'function') {
                        hero.__pbCleanup();
                    }
                    return;
                }
                if (!hovered && !focused && document.visibilityState === 'visible') {
                    stepHero(hero, 1, false);
                }
            }, intervalMs);
            hero.__pbIntervalMs = intervalMs;
            hero.__pbCleanup = () => {
                window.clearInterval(timer);
                hero.removeEventListener('mouseenter', onMouseEnter);
                hero.removeEventListener('mouseleave', onMouseLeave);
                hero.removeEventListener('focusin', onFocusIn);
                hero.removeEventListener('focusout', onFocusOut);
                delete hero.__pbCleanup;
                delete hero.__pbIntervalMs;
            };
        });
    };

    const initAll = () => {
        initAnnouncements();
        initHeroes();
        initAutoplay();
        initCountdowns();
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initAll, { once: true });
    } else {
        initAll();
    }
    document.addEventListener('turbo:load', initAll);
    document.addEventListener('turbo:frame-load', initAll);
    document.addEventListener('live:connect', (event) => {
        const component = event.detail?.component;
        if (component && typeof component.on === 'function' && !component.__pbFrontendHooked) {
            component.__pbFrontendHooked = true;
            component.on('render:finished', initAll);
        }
        initAll();
    });
    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible' && document.querySelector('[data-pb-countdown-end]')) {
            tickCountdowns();
        }
    });
    const cleanupTimers = () => {
        document.querySelectorAll('.pb-core-hero').forEach((hero) => {
            if (typeof hero.__pbCleanup === 'function') {
                hero.__pbCleanup();
            }
        });
        if (window.__liveuxPbCountdownTimer) {
            window.clearInterval(window.__liveuxPbCountdownTimer);
            window.__liveuxPbCountdownTimer = null;
        }
    };
    document.addEventListener('turbo:before-render', cleanupTimers);
    document.addEventListener('turbo:before-cache', () => {
        cleanupTimers();
        document.querySelectorAll('iframe[data-pb-video-iframe="1"]').forEach((iframe) => {
            if (iframe.__pbFacade instanceof Element) {
                iframe.replaceWith(iframe.__pbFacade);
            }
        });
        document.querySelectorAll('form[data-pb-form="1"]').forEach((form) => {
            formRemoveAttr(form, 'data-pb-submitting');
            const submitBtn = formQuery(form, 'button[type="submit"]');
            if (submitBtn) {
                submitBtn.disabled = false;
            }
            const statusEl = formQuery(form, '[data-pb-form-status]');
            if (statusEl) {
                statusEl.hidden = true;
                statusEl.textContent = '';
                statusEl.classList.remove('pb-form-ok', 'pb-form-err');
            }
        });
    });
})();
