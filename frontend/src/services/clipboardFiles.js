// Files pasted into the transaction form (Ctrl/Cmd+V): a screenshot, an image copied from a page,
// or files copied in a file manager. Shared by the create and edit forms.

import { extensionOf } from './fileRules.js'

const MIME_EXTENSIONS = {
    'image/jpeg': 'jpg',
    'image/png': 'png',
    'image/webp': 'webp',
    'image/heic': 'heic',
    'image/heif': 'heif',
    'application/pdf': 'pdf',
}

/**
 * Files carried by a paste event. `clipboardData.files` and the file entries of `clipboardData.items`
 * usually list the same files, so `files` wins and `items` is only a fallback (no duplicates).
 * Text-only pastes return [] so the browser pastes the text as usual.
 */
export const clipboardFiles = (clipboardData) => {
    if (!clipboardData) return []
    const listed = Array.from(clipboardData.files ?? []).filter(Boolean)
    if (listed.length) return listed
    return Array.from(clipboardData.items ?? [])
        .filter((item) => item.kind === 'file')
        .map((item) => item.getAsFile())
        .filter(Boolean)
}

/**
 * Clipboard images often arrive without a usable name ("" or a generic "image.png" is fine, but an
 * empty name or one without an extension breaks the extension fallback and the stored name).
 * Give such files a name derived from their type; named files pass through unchanged.
 */
export const nameClipboardFile = (file, index = 0) => {
    if (file.name && extensionOf(file.name)) return file
    const ext = MIME_EXTENSIONS[file.type]
    const base = String(file.name || '').trim() || `pasted-file${index ? `-${index + 1}` : ''}`
    if (!ext && file.name) return file
    return new File([file], ext ? `${base}.${ext}` : base, { type: file.type, lastModified: file.lastModified })
}
