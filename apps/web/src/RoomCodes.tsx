import { useCallback, useEffect, useState } from "react";
import { api, ApiError } from "./api/client";
import type { RoomItem } from "./api/types";

const dayLabel = (date: string) => new Date(`${date}T12:00:00`).toLocaleDateString("en-GB", { weekday: "short", day: "numeric", month: "short" });
const clock = (iso: string, timeZone: string) => new Date(iso).toLocaleTimeString("en-GB", { hour: "numeric", minute: "2-digit", timeZone });
const errorText = (error: unknown) => (error instanceof ApiError ? error.message : "Something went wrong. Please try again.");
const gamesLabel = (item: RoomItem) => {
  if (item.games.length === 0) return "Room";
  const first = item.games[0].index, last = item.games[item.games.length - 1].index;
  return first === last ? `G${first}` : `G${first}–G${last}`;
};
const allDayNote = (item: RoomItem) => `One code for all ${item.games.length} game${item.games.length === 1 ? "" : "s"} today, including the late game after midnight — it does not reset at 12:00 AM.`;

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
      const response = await api.roomSave(token, item.day_id, { code: code.trim(), password, note, notify, every_captain: everyCaptain });
      const sent = response.data.sent;
      setMessage(sent ? `Sent to ${sent.captains} captain device${sent.captains === 1 ? "" : "s"} and reminded ${sent.others} other device${sent.others === 1 ? "" : "s"}.${sent.captain_devices === 0 ? " No captain has alerts on yet, so send the code on WhatsApp too." : ""}` : "Saved. Nobody was alerted.");
      onChanged();
    } catch (e) { setError(errorText(e)); } finally { setBusy(false); }
  }
  async function remove() {
    setBusy(true); setError("");
    try { await api.roomDelete(token, item.day_id); setCode(""); setPassword(""); setNote(""); setMessage("Room code removed."); onChanged(); }
    catch (e) { setError(errorText(e)); } finally { setBusy(false); }
  }
  async function copy() {
    const text = `Room code ${item.room?.code}${item.room?.password ? `\nPassword ${item.room.password}` : ""}${item.room?.note ? `\n${item.room.note}` : ""}\n${dayLabel(item.date)} · ${item.event}\n${allDayNote(item)}`;
    try { await navigator.clipboard.writeText(text); setMessage("Copied."); } catch { setMessage(text); }
  }

  const schedule = item.games.length > 0 && (
    <ul className="rc-games" aria-label="Games using this room code">
      {item.games.map((game) => <li key={game.index}><b>G{game.index}</b><span>{game.map}</span><small>{clock(game.starts_at, item.timezone)}</small></li>)}
    </ul>
  );

  if (!item.can_edit) {
    return (
      <article className="rc-card">
        <header><b>{gamesLabel(item)}</b><span>{dayLabel(item.date)} · {item.event}</span></header>
        {schedule}
        <p className="rc-code">{item.room?.code}</p>
        {item.room?.password && <p className="rc-pass">Password <b>{item.room.password}</b></p>}
        {item.room?.note && <p className="rc-note">{item.room.note}</p>}
        <p className="rc-night">{allDayNote(item)}</p>
        <button type="button" className="rc-copy" onClick={() => void copy()}>Copy to share with your team</button>
        {message && <p className="rc-ok" role="status">{message}</p>}
      </article>
    );
  }
  return (
    <article className="rc-card">
      <header><b>{gamesLabel(item)}</b><span>{dayLabel(item.date)} · {item.event}</span>{item.room?.sent_at && <em>sent</em>}</header>
      {schedule}
      <p className="rc-night">{allDayNote(item)}</p>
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

/** One room code per event day, shown inside the selected day's registration screen. */
export default function RoomCodes({ token, dayId }: { token: string; dayId: string | null }) {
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
  if (!dayId || !items) return null;
  const item = items.find((entry) => entry.day_id === dayId);
  if (!item) return null;
  const organizer = item.can_edit;
  return (
    <section className="rc" id="room" aria-label="Room code">
      <h2>{organizer ? "Room code for this day" : "Your room code"}</h2>
      <p className="rc-help">{organizer ? "One code per day for every game. Captains get it as a push alert; everyone else is told the code has dropped and that their captain will send it." : "Same code for all of today's games. Share it with your four; only you and organizers can see it."}</p>
      <div className="rc-list"><RoomCard key={`${item.day_id}:${item.room?.code ?? ""}:${item.room?.sent_at ?? ""}`} token={token} item={item} onChanged={() => load()} /></div>
    </section>
  );
}
