// Build-time only. Never take signing capabilities from preferences, IPC or launch arguments.
export const automaticCollectionEnabled = false;

// A later build must require fresh consent, even when opening a pre-suspension database.
export const unattendedGrantFormat = 'sscpay-unattended-v2';

export function isAutomaticCollection(kind: unknown): boolean {
    return typeof kind === 'string' && kind.startsWith('auto');
}

// Revocation grants are independent of collection policies.
export function allowsSigningRequest(request: object): boolean {
    return automaticCollectionEnabled || (!('policy' in request) &&
        !('kind' in request && isAutomaticCollection(request.kind)));
}
