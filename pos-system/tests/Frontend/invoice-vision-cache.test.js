import { describe, expect, it } from 'vitest';
import { reusableVisionResult } from '../../resources/js/invoice-vision-cache.js';

const identity = {
    fingerprint: 'document-sha256',
    provider: 'openai',
    model: 'gpt-6.3-astra',
    promptVersion: 'astra-extraction-v5',
    schemaVersion: 'supplier-document-v2',
    rotation: 0,
};

const result = {
    diagnostics: {
        provider: 'openai',
        model: 'gpt-6.3-astra',
        prompt_version: 'astra-extraction-v5',
        schema_version: 'supplier-document-v2',
    },
    items: [{ code: 'MOCK-1' }],
    unreadablePages: [],
};

describe('in-memory Astra result reuse', () => {
    it('reuses only a validated result for the same fingerprint and extraction versions', () => {
        expect(reusableVisionResult({ identity, result }, identity)).toBe(result);
        for (const [field, value] of Object.entries({
            fingerprint: 'other-document',
            model: 'other-model',
            promptVersion: 'other-prompt',
            schemaVersion: 'other-schema',
        })) {
            expect(reusableVisionResult({ identity, result }, { ...identity, [field]: value })).toBeNull();
        }
    });

    it('does not reuse incomplete or unreadable results', () => {
        expect(reusableVisionResult({ identity, result: { ...result, diagnostics: null } }, identity)).toBeNull();
        expect(reusableVisionResult({ identity, result: { ...result, items: [] } }, identity)).toBeNull();
        expect(reusableVisionResult({ identity, result: { ...result, unreadablePages: [1] } }, identity)).toBeNull();
    });

    it('does not reuse a result extracted with the previous prompt version', () => {
        const previous = {
            identity: { ...identity, promptVersion: 'astra-extraction-v3' },
            result: {
                ...result,
                diagnostics: { ...result.diagnostics, prompt_version: 'astra-extraction-v3' },
            },
        };
        expect(reusableVisionResult(previous, identity)).toBeNull();
    });
});
