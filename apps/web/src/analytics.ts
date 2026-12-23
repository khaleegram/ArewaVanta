import { trackView } from "./api/client";
import { getStoredToken } from "./authStorage";

const VISITOR_KEY = "arewavanta-visitor-id";
const EXCLUDED = ["/manage", "/sign-in", "/create-account", "/forgot-password", "/reset-password", "/captain-invite", "/competition-organizer-invite", "/assistant"];
let memoryVisitor: string | null = null;
let lastTracked = "";

function visitorId(): string {
  if (memoryVisitor) return memoryVisitor;
  try {
    const stored = window.localStorage.getItem(VISITOR_KEY);
    if (stored && stored.length >= 8) { memoryVisitor = stored; return stored; }
  } catch { /* storage may be blocked or full */ }
  try {
    const stored = window.sessionStorage.getItem(VISITOR_KEY);
    if (stored && stored.length >= 8) { memoryVisitor = stored; return stored; }
  } catch { /* storage may be blocked or full */ }
  const id = typeof crypto !== "undefined" && "randomUUID" in crypto
    ? crypto.randomUUID()
    : `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 14)}`;
  memoryVisitor = id;
  try { window.localStorage.setItem(VISITOR_KEY, id); }
  catch { try { window.sessionStorage.setItem(VISITOR_KEY, id); } catch { /* memory-only visitor id */ } }
  return id;
}

/** Record a public page view without blocking navigation or surfacing analytics errors. */
export function trackPageView(): void {
  const path = window.location.pathname.replace(/\/+$/, "") || "/";
  if (EXCLUDED.some((prefix) => path === prefix || path.startsWith(`${prefix}/`))) return;
  const key = `${path}${window.location.search}`;
  if (key === lastTracked) return;
  lastTracked = key;
  trackView({
    path,
    referrer: document.referrer || null,
    visitor_id: visitorId(),
  }, getStoredToken());
}
