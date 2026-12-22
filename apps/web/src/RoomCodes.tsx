import { useCallback, useEffect, useState } from "react";
import { api, ApiError } from "./api/client";
import type { RoomItem } from "./api/types";

const fullDayLabel = (date: string) => new Date(`${date}T12:00:00`).toLocaleDateString("en-GB", { weekday: "long", day: "numeric", month: "long" });
const clock = (iso: string, timeZone: string) => new Date(iso).toLocaleTimeString("en-GB", { hour: "numeric", minute: "2-digit", timeZone });
const errorText = (error: unknown) => (error instanceof ApiError ? error.message : "Something went wrong. Please try again.");
const allDayNote = (item: RoomItem) => `Same code for all ${item.games.length} game${item.games.length === 1 ? "" : "s"} today — including the Blackout game after midnight. It does not reset at 12:00 AM.`;

function RoomCard({ token, item, onChanged }: { token: string; item: RoomItem; onChanged: () => void }) {
  const [code, setCode] = useState(item.room?.code ?? "");
  const [password, setPassword] = useState(item.room?.password ?? "");
  const [note, setNote] = useState(item.room?.note ?? "");
  const [everyCaptain, setEveryCaptain] = useState(false);
  const [busy, setBusy] = useState(false);
  const [message, setMessage] = useState("");
  const [error, setError] = useState("");
  const dirty = code !== (item.room?.code ?? "") || password !== (item.room?.password ?? "") || note !== (item.room?.note ?? "");
  const status = item.room?.sent_at ? "Sent" : item.room?.code ? "Draft" : "Not set";

  useEffect(() => {
    if (dirty) return;
    setCode(item.room?.code ?? "");
    setPassword(item.room?.password ?? "");
    setNote(item.room?.note ?? "");
  }, [item.room?.code, item.room?.password, item.room?.note, dirty]);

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
    const text = `Room code ${item.room?.code}${item.room?.password ? `\nPassword ${item.room.password}` : ""}${item.room?.note ? `\n${item.room.note}` : ""}\n${fullDayLabel(item.date)} · ${item.event}\n${allDayNote(item)}`;
    try { await navigator.clipboard.writeText(text); setMessage("Copied."); } catch { setMessage(text); }
  }

  const schedule = (
    <ol className="rc-games" aria-label="Games covered by this room code">
      {item.games.map((game) => <li key={game.index}><b>G{game.index}</b><span>{game.map}</span><small>{clock(game.starts_at, item.timezone)}</small></li>)}
    </ol>
  );

  return (
    <article className="rc-card">
      <header className="rc-card-head">
        <div>
          <span className="rc-kicker">EVENT DAY</span>
          <h3>{fullDayLabel(item.date)}</h3>
          <p>{item.event}</p>
        </div>
        <span className={`rc-status${item.room?.sent_at ? " is-sent" : item.room?.code ? " is-draft" : ""}`}>{status}</span>
      </header>
      {item.games.length > 0 && schedule}
      <p className="rc-night"><span aria-hidden="true">☾</span><span><b>One code all night.</b> {allDayNote(item)}</span></p>

      {!item.can_edit ? <>
        <div className="rc-code-panel">
          <div>
            <span className="rc-code-label">Room code</span>
            <strong className="rc-code">{item.room?.code ?? "—"}</strong>
          </div>
          <button type="button" className="rc-inline-copy" onClick={() => void copy()}>Copy</button>
        </div>
        {item.room?.password && <div className="rc-password-row"><span>Password</span><b>{item.room.password}</b></div>}
        {item.room?.note && <p className="rc-note-box">{item.room.note}</p>}
        <button type="button" className="rc-copy-full" onClick={() => void copy()}>Copy code & details for your team</button>
        {item.room?.sent_at && <p className="rc-meta">Sent at {new Date(item.room.sent_at).toLocaleTimeString("en-GB", { hour: "numeric", minute: "2-digit", hour12: true })} · {item.room.sent_to} device{item.room.sent_to === 1 ? "" : "s"}</p>}
        {message && <p className="rc-ok" role="status">{message}</p>}
      </> : <>
        <div className="rc-fields">
          <label className="rc-code-field">Room code<input value={code} onChange={(e) => setCode(e.target.value)} inputMode="text" autoCapitalize="off" autoComplete="off" maxLength={64} placeholder="Enter room code" /></label>
          <label>Password <small>optional</small><input value={password} onChange={(e) => setPassword(e.target.value)} autoCapitalize="off" autoComplete="off" maxLength={120} placeholder="Room password" /></label>
          <label className="rc-wide">Note for captains <small>optional</small><input value={note} onChange={(e) => setNote(e.target.value)} maxLength={160} placeholder="e.g. join before 11:00 PM" /></label>
        </div>
        <label className="rc-check">
          <input type="checkbox" checked={everyCaptain} onChange={(e) => setEveryCaptain(e.target.checked)} />
          <span><b>Send to every captain</b><small>Include captains whose team is not registered for this day.</small></span>
        </label>
        <div className="rc-actions">
          <button type="button" className="rc-send" disabled={busy || !code.trim()} onClick={() => void save(true)}>{busy ? "Sending…" : item.room?.sent_at && !dirty ? "Send again" : "Save & send alerts"}</button>
          <button type="button" className="rc-ghost" disabled={busy || !code.trim() || !dirty} onClick={() => void save(false)}>Save only</button>
          {item.room && <button type="button" className="rc-ghost rc-del" disabled={busy} onClick={() => void remove()}>Remove</button>}
        </div>
        {item.room?.sent_at && <p className="rc-meta">Last sent {new Date(item.room.sent_at).toLocaleTimeString("en-GB", { hour: "numeric", minute: "2-digit", hour12: true })} to {item.room.sent_to} device{item.room.sent_to === 1 ? "" : "s"}.</p>}
        {message && <p className="rc-ok" role="status">{message}</p>}
        {error && <p className="rc-err" role="alert">{error}</p>}
      </>}
    </article>
  );
}

function RoomState({ organizer, title, copy, action }: { organizer: boolean; title: string; copy: string; action?: React.ReactNode }) {
  return (
    <section className="rc" id="room" aria-label="Room code">
      <header className="rc-head">
        <div>
          <span className="rc-eyebrow">ROOM ACCESS</span>
          <h2>{organizer ? "Day room code" : "Your room code"}</h2>
        </div>
      </header>
      <div className="rc-empty">
        <span className="rc-empty-icon" aria-hidden="true">☾</span>
        <h3>{title}</h3>
        <p>{copy}</p>
        {action}
      </div>
    </section>
  );
}

/** One room code per event day, shown in its own tab of the registration desk. */
export default function RoomCodes({ token, dayId, organizer = false }: { token: string; dayId: string | null; organizer?: boolean }) {
  const [items, setItems] = useState<RoomItem[] | null>(null);
  const [loadError, setLoadError] = useState("");
  const load = useCallback((signal?: AbortSignal) => {
    api.rooms(token, signal)
      .then((r) => { setItems(r.data); setLoadError(""); })
      .catch((e) => { if (!signal?.aborted) { setItems((current) => current ?? []); setLoadError(errorText(e)); } });
  }, [token]);
  useEffect(() => {
    const controller = new AbortController();
    load(controller.signal);
    const timer = window.setInterval(() => load(), 30000);
    return () => { controller.abort(); window.clearInterval(timer); };
  }, [load]);

  if (!dayId) return <RoomState organizer={organizer} title="Pick an event day" copy="Choose a day above to see its room code." />;
  if (!items) return <RoomState organizer={organizer} title="Loading room code…" copy="Checking the code for the selected day." />;
  if (loadError) return <RoomState organizer={organizer} title="Couldn’t load the room code" copy={loadError} action={<button type="button" className="rc-retry" onClick={() => load()}>Try again</button>} />;

  const item = items.find((entry) => entry.day_id === dayId);
  if (!item) return <RoomState organizer={organizer} title={organizer ? "This day has no games to set a room for" : "No room code for this day yet"} copy={organizer ? "Pick another event day or check the event schedule if this day should have games." : "No room code has been shared with your account for this day. If you’re on a team, your captain will send it to you."} />;

  return (
    <section className="rc" id="room" aria-label="Room code">
      <header className="rc-head">
        <div>
          <span className="rc-eyebrow">ROOM ACCESS</span>
          <h2>{item.can_edit ? "Day room code" : "Your room code"}</h2>
        </div>
        <p>{item.can_edit ? "Set one code for the whole day. Captains get it as a push alert; everyone else is told the code has dropped." : "Share this with your four. Only you and organizers can see it."}</p>
      </header>
      <RoomCard key={item.day_id} token={token} item={item} onChanged={() => load()} />
    </section>
  );
}
