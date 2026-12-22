import { useCallback, useEffect, useState } from "react";
import { api, ApiError } from "./api/client";
import type { RegistrationData, RegistrationDay, RegistrationTeam } from "./registrationTypes";
import { Shell, type Session } from "./CompetitionManager";
import RoomCodes from "./RoomCodes";
import DayTeamSheet from "./DayTeamSheet";
import { clearStoredToken, getStoredToken } from "./authStorage";
import { disableAdminPush } from "./AdminAlerts";
import { Icon } from "./ui";
import "./day-registration.css";

const explain = (error: unknown) => error instanceof ApiError ? error.message : "Something went wrong. Try again.";
const STARTERS = 4;
const savedTeamId = () => { try { return localStorage.getItem("register-team"); } catch { return null; } };
const rememberTeam = (id: string) => { try { localStorage.setItem("register-team", id); } catch { /* the selected team still works for this visit */ } };
const dayName = (date: string) => new Date(`${date}T12:00:00`).toLocaleDateString(undefined, { weekday: "short", day: "numeric", month: "short" });
const clock = (iso: string, timeZone: string) => new Date(iso).toLocaleTimeString(undefined, { hour: "numeric", minute: "2-digit", timeZone });
function countdown(iso: string, now: number): string {
  const ms = new Date(iso).getTime() - now;
  if (ms <= 0) return "Closed";
  const minutes = Math.floor(ms / 60000), days = Math.floor(minutes / 1440), hours = Math.floor((minutes % 1440) / 60);
  return days > 0 ? `${days}d ${hours}h left` : hours > 0 ? `${hours}h ${minutes % 60}m left` : `${minutes}m left`;
}

type DeskTab = "registration" | "room";
const readDeskTab = (): DeskTab => window.location.hash === "#room" || new URLSearchParams(window.location.search).get("tab") === "room" ? "room" : "registration";

function DayTabs({ days, currentId, onPick, now, done }: {
  days: RegistrationDay[]; currentId: string; onPick: (id: string) => void; now: number; done?: Set<string>;
}) {
  return <div className="dr-daybar">
    <span className="dr-daybar-label">Event day</span>
    <nav className="dr-days" aria-label="Select event day">{days.map((d) => {
      const closed = !d.open || new Date(d.closes_at).getTime() <= now;
      const active = d.day.id === currentId;
      return <button type="button" key={d.day.id} className={`${active ? "is-current" : ""}${closed ? " is-closed" : ""}`} aria-pressed={active} onClick={() => onPick(d.day.id)}>
        <b>{dayName(d.day.date)}</b><small>{done?.has(d.day.id) ? "✓ Registered" : closed ? "Closed" : countdown(d.closes_at, now)}</small></button>;
    })}</nav>
  </div>;
}

function CreateTeamForm({ onCreate, canCancel, onCancel }: {
  onCreate: (name: string) => Promise<void>; canCancel?: boolean; onCancel?: () => void;
}) {
  const [name, setName] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  async function submit(e: React.FormEvent) {
    e.preventDefault();
    if (busy || name.trim().length < 2) return;
    setBusy(true); setError("");
    try { await onCreate(name.trim()); setName(""); }
    catch (err) { setError(explain(err)); }
    finally { setBusy(false); }
  }
  return <form className="dr-team-create" onSubmit={(e) => void submit(e)}>
    <p className="dr-note">New teams share your account player pool, so players can play for any team under this account.</p>
    <label className="dr-field">Team name<input autoFocus value={name} onChange={(e) => setName(e.target.value)} required minLength={2} maxLength={60} autoComplete="organization" placeholder="e.g. Kano Reapers" /></label>
    {error && <p className="dr-banner is-error" role="alert">{error}</p>}
    <div className="dr-team-actions">
      {canCancel && <button type="button" className="dr-team-cancel" disabled={busy} onClick={onCancel}>Cancel</button>}
      <button type="submit" className="dr-auth-go" disabled={busy || name.trim().length < 2}>{busy ? "Creating team…" : "Create team"}</button>
    </div>
  </form>;
}

function Desk({ token, onRefreshSession }: { token: string; onRefreshSession: () => Promise<void> }) {
  const [data, setData] = useState<RegistrationData | null>(null);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [dayId, setDayId] = useState<string | null>(null);
  const [teamId, setTeamId] = useState<string | null>(() => savedTeamId());
  const [slot, setSlot] = useState<number | null>(null);
  const [starters, setStarters] = useState<string[]>([]);
  const [newPlayerName, setNewPlayerName] = useState("");
  const [newNames, setNewNames] = useState<string[]>([]);
  const [creatingTeam, setCreatingTeam] = useState(false);
  const [busy, setBusy] = useState(false);
  const [now, setNow] = useState(() => Date.now());
  const [tab, setTab] = useState<DeskTab>(readDeskTab);

  const load = useCallback(async (signal?: AbortSignal) => {
    try { const { data: next } = await api.registration(token, signal); setData(next); setError(""); }
    catch (e) { if (!signal?.aborted) setError(explain(e)); }
  }, [token]);
  useEffect(() => { const c = new AbortController(); void load(c.signal); return () => c.abort(); }, [load]);
  useEffect(() => { const t = setInterval(() => setNow(Date.now()), 30000); return () => clearInterval(t); }, []);
  useEffect(() => {
    const sync = () => setTab(readDeskTab());
    window.addEventListener("hashchange", sync);
    return () => window.removeEventListener("hashchange", sync);
  }, []);

  const days = data?.days ?? [];
  const day: RegistrationDay | undefined = days.find((d) => d.day.id === dayId) ?? days.find((d) => new Date(d.closes_at).getTime() > now) ?? days[0];
  const team: RegistrationTeam | undefined = data?.teams.find((t) => t.id === teamId) ?? data?.teams[0];
  const mine = day?.mine.find((m) => m.squad_id === team?.id);
  const locked = day ? !day.open || new Date(day.closes_at).getTime() <= now : false;
  const canEdit = !!day && !!team && (!locked || day.can_override);
  const selectedCount = starters.length + newNames.length;
  const showTeamForm = creatingTeam || (data?.teams.length ?? 0) === 0;

  useEffect(() => {
    setSlot(mine?.slot ?? null);
    setStarters(mine?.player_ids ?? []);
    setNewNames([]);
    setNewPlayerName("");
  }, [day?.day.id, team?.id, mine?.slot, mine?.player_ids.join(",")]);
  useEffect(() => { setNotice(""); }, [day?.day.id, team?.id]);

  async function createTeam(name: string) {
    const { data: created } = await api.registrationCreateTeam(token, name);
    rememberTeam(created.id);
    setTeamId(created.id);
    setCreatingTeam(false);
    await load();
    await onRefreshSession();
    setNotice(`${created.name} is ready. Choose its slot and choose or add at least one player.`);
  }
  function addNamedPlayer() {
    const name = newPlayerName.trim();
    if (!data || !name || selectedCount >= STARTERS) return;
    const existing = data.pool.find((player) => player.ign.toLowerCase() === name.toLowerCase());
    if (existing) {
      if (!starters.includes(existing.id) && selectedCount < STARTERS) setStarters((current) => [...current, existing.id]);
      setNewPlayerName("");
      return;
    }
    if (newNames.some((value) => value.toLowerCase() === name.toLowerCase())) {
      setNewPlayerName("");
      return;
    }
    setNewNames((current) => [...current, name]);
    setNewPlayerName("");
  }
  async function save() {
    if (!day || !team || slot === null || busy) return;
    const names = newNames.map((value) => value.trim()).filter(Boolean);
    if (starters.length + names.length === 0) {
      setError("Choose or add at least one player for this team before registering.");
      return;
    }
    setBusy(true); setError(""); setNotice("");
    try {
      await api.registrationSave(token, day.day.id, {
        squad_id: team.id, slot_number: slot,
        player_ids: starters,
        ...(names.length > 0 ? { starter_names: names } : {}),
      });
      await load();
      setNotice(`${team.name} is registered in slot ${slot} for ${dayName(day.day.date)}.`);
    } catch (e) { setError(explain(e)); void load(); }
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
    try { await api.registrationCancel(token, day.day.id, team.id); await load(); setSlot(null); setStarters([]); setNewNames([]); setNewPlayerName(""); setNotice("Registration cancelled. Your slot is free again."); }
    catch (e) { setError(explain(e)); }
    finally { setBusy(false); }
  }
  function pickTab(next: DeskTab) {
    setTab(next);
    const url = new URL(window.location.href);
    url.searchParams.delete("tab");
    window.history.replaceState(null, "", `${url.pathname}${url.search}${next === "room" ? "#room" : ""}`);
    window.scrollTo({ top: 0, behavior: "smooth" });
  }
  const doneDays = new Set(days.filter((d) => team && d.mine.some((m) => m.squad_id === team.id)).map((d) => d.day.id));
  const toggle = (id: string) => setStarters((current) => {
    if (current.includes(id)) return current.filter((value) => value !== id);
    if (current.length + newNames.length >= STARTERS) return current;
    return [...current, id];
  });
  const changed = slot !== (mine?.slot ?? null)
    || starters.slice().sort().join() !== (mine?.player_ids ?? []).slice().sort().join()
    || newNames.length > 0;

  if (!data) return <div className="dr-page">{error ? <p className="dr-banner is-error" role="alert">{error}</p> : <p className="manage-notice">Loading registration…</p>}</div>;

  const tz = day?.day.timezone ?? "Africa/Lagos";
  return <div className="dr-page">
    <header className="dr-head">
      <span className="dr-kicker">SCRIM DESK</span>
      <h1>Daily scrims</h1>
      <p>Register teams, pick slots and run the day’s room code and printable team sheet.</p>
    </header>
    <nav className="dr-tabs" id="dr-tabs" role="tablist" aria-label="Registration sections">
      <button type="button" role="tab" id="dr-tab-registration" aria-selected={tab === "registration"} aria-controls="dr-panel-registration" className={tab === "registration" ? "is-active" : ""} onClick={() => pickTab("registration")}>
        <span className="dr-tab-icon" aria-hidden="true"><Icon name="trophy" /></span>
        <span className="dr-tab-copy"><b>Team registration</b><small>Teams, slots & players</small></span>
      </button>
      <button type="button" role="tab" id="dr-tab-room" aria-selected={tab === "room"} aria-controls="dr-panel-room" className={tab === "room" ? "is-active" : ""} onClick={() => pickTab("room")}>
        <span className="dr-tab-icon" aria-hidden="true"><Icon name="target" /></span>
        <span className="dr-tab-copy"><b>{data.can_override ? "Organizer desk" : "Day room"}</b><small>{data.can_override ? "Room code & team sheet" : "Room code & game times"}</small></span>
      </button>
    </nav>
    {days.length > 0 && day && <DayTabs days={days} currentId={day.day.id} onPick={setDayId} now={now} done={doneDays} />}
    {tab === "room" ? (
      <div className="dr-panel" id="dr-panel-room" role="tabpanel" aria-labelledby="dr-tab-room">
        {day ? <>
          <RoomCodes token={token} dayId={day.day.id} organizer={data.can_override} />
          {day.can_override && <DayTeamSheet day={day} />}
        </> : <p className="manage-notice">No event day is available for a room code yet.</p>}
      </div>
    ) : (
      <div className="dr-panel" id="dr-panel-registration" role="tabpanel" aria-labelledby="dr-tab-registration">
    {day && <p className={`dr-lock${locked ? " is-closed" : ""}`}>{locked ? `Registration closed at ${clock(day.closes_at, tz)}.${day.can_override ? " You can still add or move teams as an organizer." : " Ask an organizer to add you."}` : `Closes at ${clock(day.closes_at, tz)} · ${countdown(day.closes_at, now)}`} · {day.registered} of {day.capacity} slots taken</p>}
    {error && <p className="dr-banner is-error" role="alert">{error}<button type="button" onClick={() => setError("")} aria-label="Dismiss">×</button></p>}
    {notice && <p className="dr-banner" role="status">{notice}</p>}

    <div className="dr-team-head"><h2>1 · Your team</h2><a className="dr-manage-link" href="/manage/teams">Manage teams</a></div>
    {data.teams.length > 0 && <label className="dr-field">Choose a team
      <select value={showTeamForm ? "__new" : (team?.id ?? "")} onChange={(e) => {
        if (e.target.value === "__new") { setCreatingTeam(true); return; }
        setCreatingTeam(false);
        setTeamId(e.target.value);
        rememberTeam(e.target.value);
      }}>
        {data.teams.map((t) => <option key={t.id} value={t.id}>{t.name}{day?.mine.some((m) => m.squad_id === t.id) ? " ✓" : ""}</option>)}
        {!data.can_override && <option value="__new">＋ Create a new team</option>}
      </select></label>}
    {showTeamForm && <CreateTeamForm onCreate={createTeam} canCancel={data.teams.length > 0} onCancel={() => setCreatingTeam(false)} />}
    {!showTeamForm && team && <p className="dr-team">{team.name}{!team.owned ? " · managed team" : ""}</p>}
    {!day && <p className="manage-notice">No days are open for registration yet. Registration opens as soon as the week’s games are scheduled.</p>}

    {!showTeamForm && team && day && <>
      <h2>2 · Your slot {slot !== null && <span>— slot {slot}</span>}</h2>
      <div className="dr-grid" role="group" aria-label="Slots">{day.slots.map((s) => {
        const other = s.registration && s.registration.squad_id !== team.id;
        const own = s.registration && s.registration.squad_id === team.id;
        return <button type="button" key={s.slot} disabled={!canEdit || !!other} aria-pressed={slot === s.slot}
          className={`${slot === s.slot ? "is-picked" : ""}${own ? " is-mine" : ""}${other ? " is-taken" : ""}`} onClick={() => setSlot(s.slot)}>
          <b>{s.slot}</b><small>{other ? s.registration!.team : own ? "You" : "Free"}</small></button>;
      })}</div>

      <h2>3 · Players <span>— {selectedCount} of {STARTERS}</span></h2>
      <p className="dr-note">Choose from your account pool or add a new player. At least one player is required for this team before registering.</p>
      <h3 className="dr-pool-title">Account pool <span>— {data.pool.length} player{data.pool.length === 1 ? "" : "s"}</span></h3>
      {data.pool.length === 0
        ? <p className="dr-note">Your account pool is empty. Add a player below; they stay available to every team under this account.</p>
        : <ul className="dr-pool">{data.pool.map((p) => { const on = starters.includes(p.id); return <li key={p.id}><button type="button" aria-pressed={on} disabled={!canEdit || (!on && selectedCount >= STARTERS)} className={on ? "is-on" : ""} onClick={() => toggle(p.id)}><span>{on ? "✓" : ""}</span>{p.ign}</button></li>; })}</ul>}
      {newNames.length > 0 && <><h3 className="dr-pool-title">New players <span>— saved to your pool when you register</span></h3>
        <ul className="dr-pool dr-new-players">{newNames.map((name, index) => <li key={`${name}-${index}`}><button type="button" aria-pressed={true} className="is-on" disabled={!canEdit} onClick={() => setNewNames((current) => current.filter((_, i) => i !== index))}><span>✓</span>{name}<em>new</em></button></li>)}</ul></>}
      <form className="dr-add-player" onSubmit={(e) => { e.preventDefault(); addNamedPlayer(); }}>
        <label className="dr-field">Add player to your pool<input value={newPlayerName} disabled={!canEdit || selectedCount >= STARTERS} maxLength={100} placeholder="Player IGN" onChange={(e) => setNewPlayerName(e.target.value)} /></label>
        <button type="submit" disabled={!canEdit || selectedCount >= STARTERS || newPlayerName.trim() === ""}>Add player</button>
      </form>
      {selectedCount === 0 && <p className="dr-warn" role="status">Choose or add at least one player before registering this team.</p>}

      {day.can_override && day.unregistered && <details className="dr-board"><summary>Organizer board · {day.registered} registered · {day.unregistered.length} not yet</summary>
        <h3>Registered</h3><ul>{day.slots.filter((s) => s.registration).map((s) => <li key={s.slot}><b>{s.slot}</b> {s.registration!.team}<small>{s.registration!.starters?.length ? s.registration!.starters.map((p) => p.ign).join(", ") : "no starters named"}</small></li>)}</ul>
        <h3>Not registered</h3><ul>{day.unregistered.map((t) => <li key={t.id}><button type="button" className="dr-linkish" onClick={() => { setCreatingTeam(false); setTeamId(t.id); rememberTeam(t.id); window.scrollTo({ top: 0, behavior: "smooth" }); }}>{t.name}</button><small>{t.owner ?? "no owner"}</small></li>)}</ul>
        <button type="button" className="dr-share" onClick={() => void shareLineup()}>Share lineup for WhatsApp</button>
        <p className="dr-note">To register a team for someone, pick it in the Team box above (admins see every team).</p></details>}

      <div className="dr-bar">
        <div><strong>{team.name}</strong><small>{slot === null ? "Pick a slot" : `Slot ${slot} · ${selectedCount} player${selectedCount === 1 ? "" : "s"}`}</small></div>
        {mine && canEdit && <button type="button" className="dr-cancel" disabled={busy} onClick={() => void cancel()}>Cancel</button>}
        <button type="button" className="dr-go" disabled={!canEdit || busy || slot === null || selectedCount === 0 || (!!mine && !changed)} onClick={() => void save()}>{busy ? "…" : mine ? "Update" : "Register"}</button>
      </div>
    </>}
      </div>
    )}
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
  useEffect(() => {
    if (checking || session) return;
    const next = window.location.pathname + window.location.search + window.location.hash;
    window.location.replace(`/sign-in?next=${encodeURIComponent(next)}`);
  }, [checking, session]);
  const refreshSession = useCallback(async () => {
    if (!session) return;
    try { const { data } = await api.me(session.token); setSession({ token: session.token, user: data }); }
    catch { /* the next request will ask them to sign in again */ }
  }, [session]);
  async function logout() {
    if (session) { await disableAdminPush(session.token).catch(() => {}); await api.logout(session.token).catch(() => {}); }
    clearStoredToken(); setSession(null);
  }
  return <Shell session={session} onLogout={logout} section="register">
    {checking || !session
      ? <p className="manage-notice" role="status">{error || (checking ? "Checking your session…" : "Redirecting to sign in…")}</p>
      : <Desk token={session.token} onRefreshSession={refreshSession} />}
  </Shell>;
}
