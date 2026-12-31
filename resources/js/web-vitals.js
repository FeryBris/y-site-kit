// y-site-kit's Core Web Vitals from real visits (the web-vitals module):
// LCP, CLS and INP measured with PerformanceObserver - no npm package - and
// sent once, when the page is hidden, with sendBeacon. Values follow the
// web-vitals library's definitions closely enough for a p75 per page.
//
// Inline: the y-site-kit::web-vitals Blade partial prints this file and the call.
// Imported (Vite): import { reportWebVitals } from '<vendor>/ferybris/y-site-kit/resources/js/web-vitals.js'
//   reportWebVitals({ endpoint: '/web-vitals', page: () => currentPageKey, sample: 0.5 })

/**
 * @param {{ endpoint: string, page: string | (() => string), sample?: number }} options
 */
export function reportWebVitals(options) {
    if (typeof window === 'undefined' || typeof PerformanceObserver === 'undefined' || !options || !options.endpoint) {
        return;
    }
    if (Math.random() >= (options.sample ?? 1)) {
        return;
    }

    const supported = PerformanceObserver.supportedEntryTypes || [];
    const metrics = {};
    let sent = false;

    const observe = (type, callback, extra) => {
        if (!supported.includes(type)) {
            return null;
        }
        const observer = new PerformanceObserver((list) => callback(list.getEntries()));
        observer.observe({ type, buffered: true, ...extra });
        return observer;
    };

    // LCP: the last candidate before the first input or the page being hidden.
    let lcpDone = false;
    const lcp = observe('largest-contentful-paint', (entries) => {
        const last = entries[entries.length - 1];
        if (last && !lcpDone) {
            metrics.LCP = Math.round(last.startTime);
        }
    });
    const stopLcp = () => {
        if (lcp) {
            lcp.takeRecords().forEach((entry) => { if (!lcpDone) metrics.LCP = Math.round(entry.startTime); });
            lcp.disconnect();
        }
        lcpDone = true;
    };
    ['keydown', 'pointerdown'].forEach((type) => addEventListener(type, stopLcp, { once: true, capture: true }));

    // CLS: the largest session window (shifts under 1 s apart, at most 5 s) without recent input.
    let session = 0;
    let sessionStart = 0;
    let sessionLast = 0;
    let cls = 0;
    const onShifts = (entries) => {
        for (const entry of entries) {
            if (entry.hadRecentInput) {
                continue;
            }
            if (session && entry.startTime - sessionLast < 1000 && entry.startTime - sessionStart < 5000) {
                session += entry.value;
            } else {
                session = entry.value;
                sessionStart = entry.startTime;
            }
            sessionLast = entry.startTime;
            cls = Math.max(cls, session);
            metrics.CLS = Math.round(cls * 1000) / 1000;
        }
    };
    const shifts = observe('layout-shift', onShifts);

    // INP: the longest interaction, one left out per 50 (a high percentile, not the worst outlier).
    const interactions = new Map();
    const onEvents = (entries) => {
        for (const entry of entries) {
            if (!entry.interactionId) {
                continue;
            }
            interactions.set(entry.interactionId, Math.max(interactions.get(entry.interactionId) || 0, entry.duration));
        }
        if (interactions.size) {
            const durations = [...interactions.values()].sort((a, b) => b - a);
            metrics.INP = Math.round(durations[Math.min(durations.length - 1, Math.floor(interactions.size / 50))]);
        }
    };
    const events = observe('event', onEvents, { durationThreshold: 40 });
    observe('first-input', onEvents);

    const send = () => {
        if (sent) {
            return;
        }
        stopLcp();
        shifts && onShifts(shifts.takeRecords());
        events && onEvents(events.takeRecords());
        if (!Object.keys(metrics).length) {
            return;
        }
        sent = true;
        const page = typeof options.page === 'function' ? options.page() : options.page;
        const body = JSON.stringify({ page, metrics });
        const blob = new Blob([body], { type: 'application/json' });
        if (!(navigator.sendBeacon && navigator.sendBeacon(options.endpoint, blob))) {
            fetch(options.endpoint, { method: 'POST', body, headers: { 'Content-Type': 'application/json' }, keepalive: true, credentials: 'omit' }).catch(() => {});
        }
    };

    addEventListener('visibilitychange', () => { if (document.visibilityState === 'hidden') send(); }, { capture: true });
    addEventListener('pagehide', send, { capture: true });
}
