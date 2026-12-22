export const tokenKey = "arewavanta-organizer-token";
let memoryToken: string | null = null;

function readStorage(kind: "local" | "session"): string | null {
  try {
    return (kind === "local" ? window.localStorage : window.sessionStorage).getItem(tokenKey);
  } catch {
    return null;
  }
}

export function getStoredToken(): string | null {
  // Session storage holds the newest token when local storage is full (or from
  // the older session-only build). Prefer it and keep a successful migration.
  const sessionToken = readStorage("session");
  if (sessionToken) {
    try {
      window.localStorage.setItem(tokenKey, sessionToken);
      window.sessionStorage.removeItem(tokenKey);
    } catch {
      // Keep the session copy when local storage is unavailable or full.
    }
    return sessionToken;
  }
  return readStorage("local") ?? memoryToken;
}

export function storeToken(token: string): void {
  memoryToken = token;
  try {
    window.localStorage.setItem(tokenKey, token);
    try { window.sessionStorage.removeItem(tokenKey); } catch { /* session copy is optional */ }
    return;
  } catch {
    // Firefox reports QuotaExceededError as "The quota has been exceeded." when local
    // storage is full. Keep the login alive in session storage for this tab instead.
  }
  try {
    window.sessionStorage.setItem(tokenKey, token);
  } catch {
    throw new Error("Your browser storage is full. Free some space or allow site storage, then try again.");
  }
}

export function clearStoredToken(): void {
  memoryToken = null;
  try { window.localStorage.removeItem(tokenKey); } catch { /* storage may be blocked */ }
  try { window.sessionStorage.removeItem(tokenKey); } catch { /* storage may be blocked */ }
}
