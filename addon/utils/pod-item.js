/** Folder names the export writes, and what a document in each holds. */
const RECORD_FOLDERS = {
    vehicles: 'Vehicle record',
    drivers: 'Driver record',
    contacts: 'Contact record',
    orders: 'Order record',
};

const CONTENT_TYPES = {
    'text/turtle': 'Turtle (linked data)',
    'application/ld+json': 'JSON-LD (linked data)',
    'application/n-triples': 'N-Triples (linked data)',
    'text/n3': 'N3 (linked data)',
    'text/markdown': 'Markdown',
    'text/plain': 'Text',
    'text/html': 'HTML',
    'application/json': 'JSON',
    'application/pdf': 'PDF',
};

/**
 * What an item in the pod is, in words: "Folder", "Driver record", "Markdown", "Image"...
 * A Turtle document inside an export folder (`drivers/`, `vehicles/`...) is named after the
 * record it holds.
 */
export function kindLabel(item) {
    if (!item) {
        return '';
    }
    if (item.type === 'folder') {
        return 'Folder';
    }

    const contentType = (item.content_type ?? '').split(';')[0].trim().toLowerCase();
    const folder = (item.path ?? '').split('/').slice(-2, -1)[0];
    if (contentType === 'text/turtle' && RECORD_FOLDERS[folder]) {
        return RECORD_FOLDERS[folder];
    }
    if (CONTENT_TYPES[contentType]) {
        return CONTENT_TYPES[contentType];
    }
    if (contentType.startsWith('image/')) {
        return 'Image';
    }

    return contentType || 'File';
}

/** Whether an item is linked data that the preview highlights as Turtle. */
export function isTurtle(item) {
    return (item?.content_type ?? '').toLowerCase().startsWith('text/turtle');
}

export function formatBytes(bytes) {
    if (typeof bytes !== 'number') {
        return '—';
    }
    if (bytes < 1024) {
        return `${bytes} B`;
    }
    const units = ['KB', 'MB', 'GB'];
    let value = bytes / 1024;
    let unit = 0;
    while (value >= 1024 && unit < units.length - 1) {
        value /= 1024;
        unit++;
    }
    return `${value.toFixed(value < 10 ? 1 : 0)} ${units[unit]}`;
}

/** "Today, 12:40", "Yesterday, 09:15" or "12 Dec 2026, 18:02". */
export function formatModified(value) {
    if (!value) {
        return '—';
    }
    const date = new Date(value);
    if (Number.isNaN(date.getTime())) {
        return '—';
    }

    const time = date.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' });
    const today = new Date();
    const yesterday = new Date(today);
    yesterday.setDate(today.getDate() - 1);

    if (date.toDateString() === today.toDateString()) {
        return `Today, ${time}`;
    }
    if (date.toDateString() === yesterday.toDateString()) {
        return `Yesterday, ${time}`;
    }

    return `${date.toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' })}, ${time}`;
}

/**
 * A pod-relative path for people: "Pod / audit test / drivers". Paths from the API are
 * already decoded, unlike folder URLs, which show "audit%20test".
 */
export function displayPath(path) {
    const trimmed = (path ?? '').replace(/\/+$/, '');

    return trimmed ? `Pod / ${trimmed.split('/').join(' / ')}` : 'Pod';
}
