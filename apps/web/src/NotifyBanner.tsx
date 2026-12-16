import { useCallback, useEffect, useRef, useState } from "react";
import { api } from "./api/client";
import { appWorker } from "./AppUpdates";
import { getStoredToken } from "./authStorage";
import "./notify-banner.css";

type InstallPromptEvent = Event & { prompt: () => Promise<void>; userChoice: Promise<{ outcome: string }> };
type State = "checking" | "done" | "ios-install" | "enable" | "blocked" | "unsupported";

function isStandalone() {
  return window.matchMedia("(display-mode: standalone)").matches
    || window.matchMedia("(display-mode: fullscreen)").matches
    || (navigator as Navigator & { standalone?: boolean }).standalone === true;
}
function isAppleMobile() {
  return /iPhone|iPad|iPod/i.test(navigator.userAgent) || (navigator.platform === "MacIntel" && navigator.maxTouchPoints > 1);
}
function keyBytes(value: string) {
  const raw = atob((value + "=".repeat((4 - (value.length % 4)) % 4)).replace(/-/g, "+").replace(/_/g, "/"));
  return Uint8Array.from(raw, (c) => c.charCodeAt(0));
}

/**
 * Asks everyone to turn on alerts (room codes, results). It shows on every page load until the device is
 * subscribed. The × only hides it until the next reload. On iPhone, push only works from the home-screen app,
 * so the banner first walks through Add to Home Screen.
 */
export default function NotifyBanner() {
  const [state, setState] = useState<State>("checking");
  const [hidden, setHidden] = useState(false);
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState("");
  const installEvent = useRef<InstallPromptEvent | null>(null);
  const [canInstall, setCanInstall] = useState(false);

  const evaluate = useCallback(async () => {
    if (!("serviceWorker" in navigator) || !("Notification" in window)) {
      // iPhone Safari outside the home-screen app hides push entirely; the install steps are the way forward.
      setState(isAppleMobile() && !isStandalone() ? "ios-install" : "unsupported");
      return;
    }
    if (isAppleMobile() && !isStandalone()) { setState("ios-install"); return; }
    if (!("PushManager" in window)) { setState("unsupported"); return; }
    if (Notification.permission === "denied") { setState("blocked"); return; }
    try {
      const registration = await appWorker();
      const subscription = await registration.pushManager.getSubscription();
      if (subscription && Notification.permission === "granted") {
        // Tell the server whose device this is once someone signs in, so captains get their codes.
        const token = getStoredToken();
        if (token) void api.pushSubscribe(subscription.toJSON(), token).catch(() => {});
        setState("done");
        return;
      }
    } catch { /* fall through to asking */ }
    setState("enable");
  }, []);

  useEffect(() => {
    void evaluate();
    const onBefore = (event: Event) => { event.preventDefault(); installEvent.current = event as InstallPromptEvent; setCanInstall(true); };
    const onInstalled = () => { installEvent.current = null; setCanInstall(false); void evaluate(); };
    window.addEventListener("beforeinstallprompt", onBefore);
    window.addEventListener("appinstalled", onInstalled);
    return () => { window.removeEventListener("beforeinstallprompt", onBefore); window.removeEventListener("appinstalled", onInstalled); };
  }, [evaluate]);

  async function enable() {
    setBusy(true);
    setMessage("");
    try {
      const config = await api.pushConfig();
      const publicKey = config.data.public_key;
      if (!publicKey) throw new Error("Alerts aren't switched on for this site yet.");
      const permission = await Notification.requestPermission();
      if (permission !== "granted") {
        setState(permission === "denied" ? "blocked" : "enable");
        throw new Error("Alerts were not allowed. Tap Turn on alerts and choose Allow.");
      }
      const registration = await appWorker();
      const subscription = (await registration.pushManager.getSubscription())
        ?? await registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: keyBytes(publicKey) as BufferSource });
      await api.pushSubscribe(subscription.toJSON(), getStoredToken());
      setState("done");
    } catch (error) {
      setMessage(error instanceof Error ? error.message : "We couldn't turn on alerts. Please try again.");
    } finally {
      setBusy(false);
    }
  }

  async function install() {
    const event = installEvent.current;
    if (!event) return;
    try { await event.prompt(); await event.userChoice; } catch { /* closed */ }
    installEvent.current = null;
    setCanInstall(false);
  }

  if (state === "checking" || state === "done" || state === "unsupported" || hidden) return null;

  return (
    <aside className={`nb nb-${state}`} aria-label="Turn on alerts" aria-live="polite">
      <button className="nb-x" type="button" aria-label="Hide for now" onClick={() => setHidden(true)}>×</button>
      <div className="nb-head">
        <span className="nb-bell" aria-hidden="true">🔔</span>
        <div>
          <strong>{state === "ios-install" ? "Get room codes on your iPhone" : state === "blocked" ? "Alerts are blocked" : "Never miss a room code"}</strong>
          <p>
            {state === "ios-install" ? "iPhone only allows alerts from the home-screen app. Add arewavanta first."
              : state === "blocked" ? "Allow notifications for arewavanta in your phone or browser settings, then reload."
              : "Get a push the moment the room code drops, plus results as they go live."}
          </p>
        </div>
      </div>
      {state === "ios-install" && (
        <ol className="nb-steps">
          <li><span>1</span>In <b>Safari</b>, tap <b>Share</b> <svg viewBox="0 0 20 20" aria-label="Share"><path d="M10 12V2m-4 4 4-4 4 4" /><path d="M4 9v8h12V9" /></svg></li>
          <li><span>2</span>Choose <b>Add to Home Screen</b></li>
          <li><span>3</span>Tap <b>Add</b>, then open arewavanta from your home screen</li>
        </ol>
      )}
      {state === "enable" && (
        <div className="nb-actions">
          <button className="nb-go" type="button" disabled={busy} onClick={() => void enable()}>{busy ? "Turning on…" : "Turn on alerts"}</button>
          {canInstall && <button className="nb-alt" type="button" onClick={() => void install()}>Install app</button>}
        </div>
      )}
      {state === "blocked" && <button className="nb-alt" type="button" onClick={() => void evaluate()}>I've allowed it</button>}
      {message && <p className="nb-error" role="alert">{message}</p>}
    </aside>
  );
}
