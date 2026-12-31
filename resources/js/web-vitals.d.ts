export interface WebVitalsOptions {
    /** The kit's endpoint (route web-vitals), e.g. '/web-vitals'. */
    endpoint: string;
    /** The page's key (the page views' one); a function for a page changed without a reload (Inertia). */
    page: string | (() => string);
    /** The share of page views that send their values, 0-1 (default 1). */
    sample?: number;
}

export function reportWebVitals(options: WebVitalsOptions): void;
