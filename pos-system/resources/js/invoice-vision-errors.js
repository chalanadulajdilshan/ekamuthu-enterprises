export function classifyVisionFailure(error) {
    if (error?.limit?.limit_type === 'spending' || error?.kind === 'budget') return 'budget';
    if (['per_minute', 'per_document_24h'].includes(error?.limit?.limit_type)) return 'request_limit';
    if (error?.status === 409) return 'duplicate';
    if ([401,403,419,422].includes(error?.status) || error?.kind === 'consent') return 'authorization';
    if (error?.kind === 'network' || error?.status === 504) return 'network';
    if (error?.kind === 'provider' || error?.status != null) return 'provider';
    return 'unknown';
}

export function describeVisionFailure(error, reviewing = false) {
    const kind = classifyVisionFailure(error);
    const heading = {
        budget: 'Astra budget restriction',
        request_limit: 'Astra request limit',
        duplicate: 'Request blocked',
        authorization: 'Check consent and scanner configuration',
        network: 'Connection failure or timeout',
        provider: 'External extraction failed',
        unknown: 'Invoice processing failed',
    }[kind];
    const advice = {
        duplicate: 'Do not resubmit. Use offline replay if a saved response is available.',
        budget: 'Ask an administrator to reconcile the spending ledger before any further submission.',
        network: 'Submission or usage may be unknown. Check the ledger before taking further action.',
        authorization: 'Verify your session and permission for this invoice.',
    }[kind] || '';
    return [heading + (error?.status ? ' (HTTP ' + error.status + ')' : '') + '.',
        error?.message || 'No result received.', advice,
        reviewing ? 'The current review and selected invoice are preserved.'
            : 'The selected invoice is still loaded. Choose Scan locally to run OCR without sending the image.']
        .filter(Boolean).join(' ');
}
