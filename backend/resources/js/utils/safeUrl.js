/**
 * Returns the URL only if it is an absolute http(s) address, otherwise null.
 * The API already validates links; this keeps javascript:/data: links out of the page
 * even if something unexpected ever reaches the browser.
 */
export function safeHttpUrl(value) {
    if (typeof value !== 'string') return null;
    try {
        const url = new URL(value.trim());
        return url.protocol === 'http:' || url.protocol === 'https:' ? url.href : null;
    } catch {
        return null;
    }
}
