import { useCallback, useEffect, useMemo, useState } from "react";
import { api, ApiError } from "./api/client";
import type { RegistrationData, RegistrationDay, RegistrationTeam } from "./registrationTypes";
import { Shell, SignIn, type Session } from "./CompetitionManager";
import RoomCodes from "./RoomCodes";
import { clearStoredToken, getStoredToken } from "./authStorage";
import { disableAdminPush } from "./AdminAlerts";
import "./day-registration.css";

const explain = (error: unknown) => error instanceof ApiError ? error.message : "Something went wrong. Try again.";
const STARTERS = 4;
const dayName = (date: string) => new Date(`${date}T12:00:00`).toLocaleDateString(undefined, { weekday: "short", day: "numeric", month: "short" });
const clock = (iso: string, timeZone: string) => new Date(iso).toLocaleTimeString(undefined, { hour: "numeric", minute: "2-digit", timeZone });
function countdown(iso: string, now: number): string {
  const ms = new Date(iso).getTime() - now;
  if (ms <= 0) return "Closed";
  const minutes = Math.floor(ms / 60000), days = Math.floor(minutes / 1440), hours = Math.floor((minutes % 1440) / 60);
  return days > 0 ? `${days}d ${hours}h left` : hours > 0 ? `${hours}h ${minutes % 60}m left` : `${minutes}m left`;
}

function Desk({ token }: { token: string }) {
  const [data, setData] = useState<RegistrationData | null>(null);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [dayId, setDayId] = useState<string | null>(null);
  const [teamId, setTeamId] = useState<string | null>(() => localStorage.getItem("register-team"));
  const [slot, setSlot] = useState<number | null>(null);
  const [starters, setStarters] = useState<string[]>([]);
  const [busy, setBusy] = useState(false);
  const [now, setNow] = useState(() => Date.now());

  const load = useCallback(async (signal?: AbortSignal) => {
    try { const { data: next } = await api.registration(token, signal); setData(next); setError(""); }
    catch (e) { if (!signal?.aborted) setError(explain(e)); }
  }, [token]);
  useEffect(() => { const c = new AbortController(); void load(c.signal); return () => c.abort(); }, [load]);
  useEffect(() => { const t = setInterval(() => setNow(Date.now()), 30000); return () => clearInterval(t); }, []);

  const days = data?.days ?? [];
  const day: RegistrationDay | undefined = days.find((d) => d.day.id === dayId) ?? days.find((d) => new Date(d.closes_at).getTime() > now) ?? days[0];
  const team: RegistrationTeam | undefined = data?.teams.find((t) => t.id === teamId) ?? data?.teams[0];
  const mine = day?.mine.find((m) => m.squad_id === team?.id);
  const locked = day ? !day.open || new Date(day.closes_at).getTime() <= now : false;
  const canEdit = !!day && !!team && (!locked || day.can_override);

  useEffect(() => { setSlot(mine?.slot ?? null); setStarters(mine?.player_ids ?? []); setNotice(""); }, [day?.day.id, team?.id, mine?.slot, mine?.player_ids.join(",")]);

  async function save() {
    if (!day || !team || slot === null || busy) return;
    setBusy(true); setError(""); setNotice("");
    try { await api.registrationSave(token, day.day.id, { squad_id: team.id, slot_number: slot, player_ids: starters }); await load(); setNotice(`${team.name} is registered in slot ${slot} for ${dayName(day.day.date)}.`); }
    catch (e) { setError(explain(e)); void load(); }
    finally { setBusy(false); }
  }
  async function shareLineup() {
    if (!day) return;
    const date = new Date(`${day.day.date}T12:00:00`).toLocaleDateString("en-GB", { weekday: "long", day: "numeric", month: "short" });
    const lines = day.slots.filter((s) => s.registration).map((s) => `${s.slot}. ${s.registration!.team}${s.registration!.starters?.length ? ` — ${s.registration!.starters.map((p) => p.ign).join(", ")}` : ""}`);
    const text = `*${date} · ${day.day.event}*\n${day.registered} teams registered\n\n${lines.join("\n")}\n\nRegister at arewavanta.com/register`;
    try {
      if (navigator.share) await navigator.share({ text });
      else { await navigator.clipboard.writeText(text); setNotice("Lineup copied. Paste it in WhatsApp."); }
    } catch { /* share cancelled */ }
  }
  async function cancel() {
    if (!day || !team || busy) return;
    setBusy(true); setError(""); setNotice("");
    try { await api.registrationCancel(token, day.day.id, team.id); await load(); setSlot(null); setStarters([]); setNotice("Registration cancelled. Your slot is free again."); }
    catch (e) { setError(explain(e)); }
    finally { setBusy(false); }
  }
  const registeredIn = useMemo(() => new Map(days.map((d) => [d.day.id, new Set(d.mine.map((m) => m.squad_id))])), [days]);

  if (!data) return <div className="dr-page">{error ? <p className="dr-banner is-error" role="alert">{error}</p> : <p className="manage-notice">Loading registration…</p>}</div>;
  if (data.teams.length === 0) return <div className="dr-page"><h1>Register for the day</h1><p className="manage-notice">You do not run a team yet. Ask an organizer to make you the captain of yours.</p></div>;
  if (!day) return <div className="dr-page"><h1>Register for the day</h1><p className="manage-notice">No days are open for registration yet. Registration opens as soon as the week’s games are scheduled.</p></div>;

  const tz = day.day.timezone;
  const taken = new Map(day.slots.filter((s) => s.registration).map((s) => [s.slot, s.registration!]));
  const toggle = (id: string) => setStarters((cur) => cur.includes(id) ? cur.filter((x) => x !== id) : cur.length >= STARTERS ? cur : [...cur, id]);
  const changed = slot !== (mine?.slot ?? null) || starters.slice().sort().join() !== (mine?.player_ids ?? []).slice().sort().join();

  return <div className="dr-page">
    <header><h1>Register for the day</h1><p>Pick your slot and your starters. Slots are first come, first served and reset every week.</p></header>
    <RoomCodes token={token} />
    <nav className="dr-days" aria-label="Day">{days.map((d) => {
      const closed = !d.open || new Date(d.closes_at).getTime() <= now;
      const done = team ? registeredIn.get(d.day.id)?.has(team.id) : false;
      return <button type="button" key={d.day.id} className={`${d.day.id === day.day.id ? "is-current" : ""}${closed ? " is-closed" : ""}`} onClick={() => setDayId(d.day.id)}>
        <b>{dayName(d.day.date)}</b><small>{done ? "✓ Registered" : closed ? "Closed" : countdown(d.closes_at, now)}</small></button>;
    })}</nav>
    <p className={`dr-lock${locked ? " is-closed" : ""}`}>{locked ? `Registration closed at ${clock(day.closes_at, tz)}.${day.can_override ? " You can still add or move teams as an organizer." : " Ask an organizer to add you."}` : `Closes at ${clock(day.closes_at, tz)} · ${countdown(day.closes_at, now)}`} · {day.registered} of {day.capacity} slots taken</p>
    {error && <p className="dr-banner is-error" role="alert">{error}<button type="button" onClick={() => setError("")} aria-label="Dismiss">×</button></p>}
    {notice && <p className="dr-banner" role="status">{notice}</p>}

    {data.teams.length > 1 && <label className="dr-field">Team
      <select value={team?.id} onChange={(e) => { setTeamId(e.target.value); localStorage.setItem("register-team", e.target.value); }}>
        {data.teams.map((t) => <option key={t.id} value={t.id}>{t.name}{day.mine.some((m) => m.squad_id === t.id) ? " ✓" : ""}</option>)}</select></label>}
    {data.teams.length === 1 && <p className="dr-team">{team?.name}</p>}

    <h2>1 · Your slot {slot !== null && <span>— slot {slot}</span>}</h2>
    <div className="dr-grid" role="group" aria-label="Slots">{day.slots.map((s) => {
      const other = s.registration && s.registration.squad_id !== team?.id;
      const own = s.registration && s.registration.squad_id === team?.id;
      return <button type="button" key={s.slot} disabled={!canEdit || !!other} aria-pressed={slot === s.slot}
        className={`${slot === s.slot ? "is-picked" : ""}${own ? " is-mine" : ""}${other ? " is-taken" : ""}`} onClick={() => setSlot(s.slot)}>
        <b>{s.slot}</b><small>{other ? s.registration!.team : own ? "You" : "Free"}</small></button>;
    })}</div>

    <h2>2 · Your starters <span>— {starters.length} of {STARTERS}</span></h2>
    {team && team.pool.length === 0 ? <p className="dr-note">Your pool has no players yet. Add players in Clans &amp; players first. You can still register a slot.</p>
      : <><p className="dr-note">Everyone else in your pool counts as a sub, with nothing to fill in.</p>
        <ul className="dr-pool">{team?.pool.map((p) => { const on = starters.includes(p.id); return <li key={p.id}><button type="button" aria-pressed={on} disabled={!canEdit || (!on && starters.length >= STARTERS)} className={on ? "is-on" : ""} onClick={() => toggle(p.id)}><span>{on ? "✓" : ""}</span>{p.ign}</button></li>; })}</ul></>}

    {day.can_override && day.unregistered && <details className="dr-board"><summary>Organizer board · {day.registered} registered · {day.unregistered.length} not yet</summary>
      <h3>Registered</h3><ul>{day.slots.filter((s) => s.registration).map((s) => <li key={s.slot}><b>{s.slot}</b> {s.registration!.team}<small>{s.registration!.starters?.length ? s.registration!.starters.map((p) => p.ign).join(", ") : "no starters named"}</small></li>)}</ul>
      <h3>Not registered</h3><ul>{day.unregistered.map((t) => <li key={t.id}><button type="button" className="dr-linkish" onClick={() => { setTeamId(t.id); localStorage.setItem("register-team", t.id); window.scrollTo({ top: 0, behavior: "smooth" }); }}>{t.name}</button><small>{t.owner ?? "no owner"}</small></li>)}</ul>
      <button type="button" className="dr-share" onClick={() => void shareLineup()}>Share lineup for WhatsApp</button>
      <p className="dr-note">To register a team for someone, pick it in the Team box above (admins see every team).</p></details>}

    <div className="dr-bar">
      <div><strong>{team?.name}</strong><small>{slot === null ? "Pick a slot" : `Slot ${slot} · ${starters.length} starter${starters.length === 1 ? "" : "s"}`}</small></div>
      {mine && canEdit && <button type="button" className="dr-cancel" disabled={busy} onClick={() => void cancel()}>Cancel</button>}
      <button type="button" className="dr-go" disabled={!canEdit || busy || slot === null || (!!mine && !changed)} onClick={() => void save()}>{busy ? "…" : mine ? "Update" : "Register"}</button>
    </div>
  </div>;
}

export default function DayRegistration() {
  const [session, setSession] = useState<Session | null>(null);
  const [checking, setChecking] = useState(true);
  const [error, setError] = useState("");
  useEffect(() => {
    const token = getStoredToken();
    if (!token) { setChecking(false); return; }
    const controller = new AbortController();
    api.me(token, controller.signal).then(({ data }) => setSession({ token, user: data }))
      .catch((e) => { if (!controller.signal.aborted) { if (e instanceof ApiError && e.status === 401) clearStoredToken(); setError(explain(e)); } })
      .finally(() => { if (!controller.signal.aborted) setChecking(false); });
    return () => controller.abort();
  }, []);
  async function logout() {
    if (session) { await disableAdminPush(session.token).catch(() => {}); await api.logout(session.token).catch(() => {}); }
    clearStoredToken(); setSession(null);
  }
  return <Shell session={session} onLogout={logout} section="register">
    {checking ? <p className="manage-notice">Checking your session…</p>
      : !session ? <><SignIn onSuccess={setSession} />{error && <p className="manage-error">{error}</p>}</>
      : <Desk token={session.token} />}
  </Shell>;
}
