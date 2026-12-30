export function classifyVisionFailure(error) {
    if (error?.limit?.limit_type === 'spending' || error?.kind === 'budget') return 'budget';
    if (['per_minute', 'per_document_24h', 'normal_request_budget'].includes(error?.limit?.limit_type)) return 'request_limit';
    if (error?.status === 409) return 'duplicate';
    if ([401,403,419,422].includes(error?.status) || error?.kind === 'consent') return 'authorization';
    if (error?.kind === 'network' || error?.status === 504) return 'network';
    if (error?.kind === 'provider' || error?.status != null) return 'provider';
    return 'unknown';
}

export function describeVisionFailure(error, reviewing = false) {
    const kind = classifyVisionFailure(error);
    const heading = {
        budget: 'AI spending limit reached.',
        request_limit: 'AI request limit reached.',
        duplicate: 'This invoice cannot be submitted again.',
        authorization: 'AI authorization is unavailable.',
        network: 'The scan could not be confirmed.',
        provider: 'AI extraction could not be completed.',
        unknown: 'Invoice scan could not be completed.',
    }[kind];
    const requestNotSubmitted = error?.limit?.external_request_submitted === false
        || error?.external_request_submitted === false
        || /No external request was submitted/i.test(error?.message || '');
    const requestStatus = requestNotSubmitted ? 'No external request was submitted.'
        : kind === 'network' ? 'The request status is unknown.' : '';
    const preserved = reviewing ? 'Your current review is preserved.' : 'Your uploaded invoice is still available.';
    const localOption = 'You can use Scan locally instead.';
    return [heading, requestStatus, preserved, localOption].filter(Boolean).join(' ');
}
