/** The staff login last remembered on this browser ("Ingat saya"). */
const KEY = 'pustagra.staf.login';

type PasswordCredentialLike = Credential & { password?: string };
type CredentialWindow = Window & { PasswordCredential?: new (init: { id: string; password: string; name?: string }) => Credential };

export function rememberedStaffLogin(): string {
    try {
        return localStorage.getItem(KEY) ?? '';
    } catch {
        return '';
    }
}

/** The password the browser's password manager holds for this login, if it gives it. */
export async function savedStaffPassword(login: string): Promise<string | null> {
    if (!(window as CredentialWindow).PasswordCredential || !navigator.credentials) return null;
    try {
        const saved = (await navigator.credentials.get({
            password: true,
            mediation: 'optional',
        } as CredentialRequestOptions)) as PasswordCredentialLike | null;

        return saved?.id === login ? (saved.password ?? null) : null;
    } catch {
        return null;
    }
}

/**
 * With "Ingat saya", the NIP is kept on this browser and the password goes to
 * the browser's own password manager (not to the page), so after signing out
 * the form fills itself again. Without it, the NIP is forgotten.
 */
export function keepStaffLogin(remember: boolean, login: string, password: string) {
    try {
        if (remember) localStorage.setItem(KEY, login);
        else localStorage.removeItem(KEY);
    } catch {
        // Private mode or blocked storage: nothing to remember.
    }

    const Credential = (window as CredentialWindow).PasswordCredential;
    if (remember && Credential && navigator.credentials) {
        navigator.credentials.store(new Credential({ id: login, password, name: login })).catch(() => {});
    }
}
