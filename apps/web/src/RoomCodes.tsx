import { useCallback, useEffect, useState } from "react";
import { api, ApiError } from "./api/client";
import type { RoomItem } from "./api/types";

const dayLabel = (date: string) => new Date(`${date}T12:00:00`).toLocaleDateString("en-GB", { weekday: "short", day: "numeric", month: "short" });
const errorText = (error: unknown) => (error instanceof ApiError ? error.message : "Something went wrong. Please try again.");

function RoomCard({ token, item, onChanged }: { token: string; item: RoomItem; onChanged: () => void }) {
  const [code, setCode] = useState(item.room?.code ?? "");
  const [password, setPassword] = useState(item.room?.password ?? "");
  const [note, setNote] = useState(item.room?.note ?? "");
  const [everyCaptain, setEveryCaptain] = useState(false);
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState("");
  const [error, setError] = useState("");
  const dirty = code !== (item.room?.code ?? "") || password !== (item.room?.password ?? "") || note !== (item.room?.note ?? "");

  async function save(notify: boolean) {
    if (!code.trim()) { setError("Enter the room code first."); return; }
    setBusy(true); setError(""); setMessage("");
    try {
      const response = await api.roomSave(token, item.match_id, { code: code.trim(), password, note, notify, every_captain: everyCaptain });
      const sent = response.data.sent;
      setMessage(sent ? `Sent to ${sent.captains} captain device${sent.captains === 1 ? "" : "s"} and reminded ${sent.others} other device${sent.others === 1 ? "" : "s"}.${sent.captain_devices === 0 ? " No captain has alerts on yet, so send the code on WhatsApp too." : ""}` : "Saved. Nobody was alerted.");
      onChanged();
    } catch (e) { setError(errorText(e)); } finally { setBusy(false); }
  }
  async function remove() {
    setBusy(true); setError("");
    try { await api.roomDelete(token, item.match_id); setCode(""); setPassword(""); setNote(""); setMessage("Room code removed."); onChanged(); }
    catch (e) { setError(errorText(e)); } finally { setBusy(false); }
  }
  async function copy() {
    const text = `Room code ${item.room?.code}${item.room?.password ? `\nPassword ${item.room.password}` : ""}`;
    try { await navigator.clipboard.writeText(text); setMessage("Copied."); } catch { setMessage(text); }
  }

  if (!item.can_edit) {
    return (
      <article className="rc-card">
        <header><b>G{item.game}</b><span>{item.map} · {dayLabel(item.date)}</span></header>
        <p className="rc-code">{item.room?.code}</p>
        {item.room?.password && <p className="rc-pass">Password <b>{item.room.password}</b></p>}
        {item.room?.note && <p className="rc-note">{item.room.note}</p>}
        <button type="button" className="rc-copy" onClick={() => void copy()}>Copy to share with your team</button>
        {message && <p className="rc-ok" role="status">{message}</p>}
      </article>
    );
  }
  return (
    <article className="rc-card">
      <header><b>G{item.game}</b><span>{item.map} · {dayLabel(item.date)}</span>{item.room?.sent_at && <em>sent</em>}</header>
      <div className="rc-fields">
        <label>Room code<input value={code} onChange={(e) => setCode(e.target.value)} inputMode="text" autoCapitalize="off" autoComplete="off" maxLength={64} /></label>
        <label>Password<input value={password} onChange={(e) => setPassword(e.target.value)} autoCapitalize="off" autoComplete="off" maxLength={120} /></label>
        <label className="rc-wide">Note for captains <small>(optional)</small><input value={note} onChange={(e) => setNote(e.target.value)} maxLength={160} placeholder="e.g. join before 11:00 PM" /></label>
      </div>
      <label className="rc-check"><input type="checkbox" checked={everyCaptain} onChange={(e) => setEveryCaptain(e.target.checked)} /> Send to every captain, not only registered teams</label>
      <div className="rc-actions">
        <button type="button" className="rc-send" disabled={busy || !code.trim()} onClick={() => void save(true)}>{busy ? "Sending…" : item.room?.sent_at && !dirty ? "Send again" : "Save & send alerts"}</button>
        <button type="button" className="rc-ghost" disabled={busy || !code.trim() || !dirty} onClick={() => void save(false)}>Save only</button>
        {item.room && <button type="button" className="rc-ghost rc-del" disabled={busy} onClick={() => void remove()}>Remove</button>}
      </div>
      {item.room?.sent_at && <p className="rc-note">Last sent {new Date(item.room.sent_at).toLocaleTimeString("en-GB", { hour: "numeric", minute: "2-digit", hour12: true })} to {item.room.sent_to} device{item.room.sent_to === 1 ? "" : "s"}.</p>}
      {message && <p className="rc-ok" role="status">{message}</p>}
      {error && <p className="rc-err" role="alert">{error}</p>}
    </article>
  );
}

/** Room codes: organizers set them per game and send them as alerts; captains see the ones sent to them. */
export default function RoomCodes({ token }: { token: string }) {
  const [items, setItems] = useState<RoomItem[] | null>(null);
  const load = useCallback((signal?: AbortSignal) => {
    api.rooms(token, signal).then((r) => setItems(r.data)).catch(() => { if (!signal?.aborted) setItems((current) => current ?? []); });
  }, [token]);
  useEffect(() => {
    const controller = new AbortController();
    load(controller.signal);
    const timer = window.setInterval(() => load(), 30000);
    return () => { controller.abort(); window.clearInterval(timer); };
  }, [load]);
  if (!items || items.length === 0) return null;
  const organizer = items.some((i) => i.can_edit);
  return (
    <section className="rc" id="room" aria-label="Room codes">
      <h2>{organizer ? "Room codes" : "Your room code"}</h2>
      <p className="rc-help">{organizer ? "Set the code for each game. Captains get the code and password as a push alert. Everyone else is told the code has dropped and that their captain will send it." : "Share this with your four. Only you and organizers can see it."}</p>
      <div className="rc-list">{items.map((item) => <RoomCard key={`${item.match_id}:${item.room?.code ?? ""}:${item.room?.sent_at ?? ""}`} token={token} item={item} onChanged={() => load()} />)}</div>
    </section>
  );
}
