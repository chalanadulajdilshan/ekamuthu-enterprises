const CACHE_IDENTITY_FIELDS = ['fingerprint', 'provider', 'model', 'promptVersion', 'schemaVersion', 'rotation', 'processing'];

export function reusableVisionResult(entry, identity) {
    const result = entry?.result;
    if (!result?.diagnostics || !Array.isArray(result.items) || !result.items.length
        || result.unreadablePages?.length) return null;
    if (!CACHE_IDENTITY_FIELDS.every((field) => entry.identity?.[field] === identity[field])) return null;
    const diagnostics = result.diagnostics;
    if (diagnostics.provider !== identity.provider || diagnostics.model !== identity.model
        || (identity.promptVersion && diagnostics.prompt_version !== identity.promptVersion)
        || (identity.schemaVersion && diagnostics.schema_version !== identity.schemaVersion)) return null;
    return result;
}
