import { useCallback, useEffect, useState } from "react";
import { api, ApiError } from "./api/client";
import type { RegistrationData, RegistrationDay, RegistrationTeam } from "./registrationTypes";
import { Shell, type Session } from "./CompetitionManager";
import RoomCodes from "./RoomCodes";
import { clearStoredToken, getStoredToken, storeToken } from "./authStorage";
import { disableAdminPush } from "./AdminAlerts";
import "./day-registration.css";

const explain = (error: unknown) => error instanceof ApiError ? error.message : "Something went wrong. Try again.";
const STARTERS = 4;
const emptyNames = () => Array.from({ length: STARTERS }, () => "");
const dayName = (date: string) => new Date(`${date}T12:00:00`).toLocaleDateString(undefined, { weekday: "short", day: "numeric", month: "short" });
const clock = (iso: string, timeZone: string) => new Date(iso).toLocaleTimeString(undefined, { hour: "numeric", minute: "2-digit", timeZone });
function countdown(iso: string, now: number): string {
  const ms = new Date(iso).getTime() - now;
  if (ms <= 0) return "Closed";
  const minutes = Math.floor(ms / 60000), days = Math.floor(minutes / 1440), hours = Math.floor((minutes % 1440) / 60);
  return days > 0 ? `${days}d ${hours}h left` : hours > 0 ? `${hours}h ${minutes % 60}m left` : `${minutes}m left`;
}

function DayTabs({ days, currentId, onPick, now, done }: {
  days: RegistrationDay[]; currentId: string; onPick: (id: string) => void; now: number; done?: Set<string>;
}) {
  return <nav className="dr-days" aria-label="Day">{days.map((d) => {
    const closed = !d.open || new Date(d.closes_at).getTime() <= now;
    return <button type="button" key={d.day.id} className={`${d.day.id === currentId ? "is-current" : ""}${closed ? " is-closed" : ""}`} onClick={() => onPick(d.day.id)}>
      <b>{dayName(d.day.date)}</b><small>{done?.has(d.day.id) ? "✓ Registered" : closed ? "Closed" : countdown(d.closes_at, now)}</small></button>;
  })}</nav>;
}

function SlotBoardPreview({ day, now }: { day: RegistrationDay; now: number }) {
  const locked = !day.open || new Date(day.closes_at).getTime() <= now;
  return <section className="dr-preview">
    <p className={`dr-lock${locked ? " is-closed" : ""}`}>{locked ? "Registration for this day is closed." : `Closes at ${clock(day.closes_at, day.day.timezone)} · ${countdown(day.closes_at, now)}`} · {day.registered} of {day.capacity} slots taken</p>
    <h2>Lobby slots <span>— {day.registered} of {day.capacity} taken</span></h2>
    <div className="dr-grid" role="list" aria-label="Slots">{day.slots.map((s) => <button type="button" disabled key={s.slot} className={s.registration ? "is-taken" : ""} aria-label={`Slot ${s.slot}: ${s.registration?.team ?? "free"}`}><b>{s.slot}</b><small>{s.registration?.team ?? "Free"}</small></button>)}</div>
    <p className="dr-note">Slots are first come, first served. Create your team below to claim a free slot.</p>
  </section>;
}

function SignupPanel({ onSignedIn }: { onSignedIn: (session: Session) => void }) {
  const [mode, setMode] = useState<"signup" | "signin">("signup");
  const [teamName, setTeamName] = useState("");
  const [name, setName] = useState("");
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [confirm, setConfirm] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");
  const switchMode = (next: "signup" | "signin") => { setMode(next); setError(""); };
  async function submit(e: React.FormEvent) {
    e.preventDefault();
    if (busy) return;
    setError("");
    if (mode === "signup" && password !== confirm) { setError("The passwords do not match."); return; }
    setBusy(true);
    try {
      const { data } = mode === "signup"
        ? await api.register({ name: name.trim(), email: email.trim(), password, password_confirmation: confirm, team_name: teamName.trim() })
        : await api.login(email.trim(), password);
      storeToken(data.token);
      onSignedIn({ token: data.token, user: data.user });
    } catch (err) { setError(explain(err)); }
    finally { setBusy(false); }
  }
  return <section className="dr-auth" aria-labelledby="dr-auth-title">
    <p className="manage-eyebrow">OPEN ONLINE REGISTRATION</p>
    <h2 id="dr-auth-title">{mode === "signup" ? "Create your team" : "Welcome back"}</h2>
    <p className="dr-auth-copy">{mode === "signup" ? "No invite or organizer approval needed. Your team is created instantly so you can take a slot and name your starters." : "Sign in to register a team or manage your slot."}</p>
    <div className="dr-auth-tabs" role="tablist" aria-label="Account">
      <button type="button" role="tab" aria-selected={mode === "signup"} className={mode === "signup" ? "is-on" : ""} onClick={() => switchMode("signup")}>New team</button>
      <button type="button" role="tab" aria-selected={mode === "signin"} className={mode === "signin" ? "is-on" : ""} onClick={() => switchMode("signin")}>I have an account</button>
    </div>
    <form className="dr-auth-form" onSubmit={(e) => void submit(e)}>
      {mode === "signup" && <>
        <label className="dr-field">Team name<input value={teamName} onChange={(e) => setTeamName(e.target.value)} required minLength={2} maxLength={60} autoComplete="organization" placeholder="e.g. Kano Reapers" /></label>
        <label className="dr-field">Your name<input value={name} onChange={(e) => setName(e.target.value)} required maxLength={255} autoComplete="name" /></label>
      </>}
      <label className="dr-field">Email<input type="email" value={email} onChange={(e) => setEmail(e.target.value)} required autoComplete="email" /></label>
      <label className="dr-field">Password<input type="password" value={password} onChange={(e) => setPassword(e.target.value)} required minLength={mode === "signup" ? 12 : undefined} autoComplete={mode === "signup" ? "new-password" : "current-password"} />{mode === "signup" && <small>At least 12 characters.</small>}</label>
      {mode === "signup" && <label className="dr-field">Confirm password<input type="password" value={confirm} onChange={(e) => setConfirm(e.target.value)} required minLength={12} autoComplete="new-password" /></label>}
      {mode === "signin" && <a className="manage-auth-link" href={email.trim() ? `/forgot-password?email=${encodeURIComponent(email.trim())}` : "/forgot-password"}>Forgot password?</a>}
      {error && <p className="dr-banner is-error" role="alert">{error}</p>}
      <button type="submit" className="dr-auth-go" disabled={busy}>{busy ? "Please wait…" : mode === "signup" ? "Create team & continue" : "Sign in & continue"}</button>
    </form>
  </section>;
}

function OpenRegistration({ onSignedIn }: { onSignedIn: (session: Session) => void }) {
  const [data, setData] = useState<RegistrationData | null>(null);
  const [error, setError] = useState("");
  const [dayId, setDayId] = useState<string | null>(null);
  const [now, setNow] = useState(() => Date.now());
  const load = useCallback(async (signal?: AbortSignal) => {
    try { const { data: next } = await api.publicRegistration(signal); setData(next); setError(""); }
    catch (e) { if (!signal?.aborted) setError(explain(e)); }
  }, []);
  useEffect(() => {
    const controller = new AbortController();
    void load(controller.signal);
    const timer = window.setInterval(() => { void load(); }, 30000);
    return () => { controller.abort(); window.clearInterval(timer); };
  }, [load]);
  useEffect(() => { const t = window.setInterval(() => setNow(Date.now()), 30000); return () => window.clearInterval(t); }, []);

  const days = data?.days ?? [];
  const day = days.find((d) => d.day.id === dayId) ?? days.find((d) => d.open && new Date(d.closes_at).getTime() > now) ?? days[0];
  return <div className="dr-page">
    <header><h1>Register your team</h1><p>Open to every team. Create your team, pick a free slot and name your starters — all online, first come, first served.</p></header>
    {error && <p className="dr-banner is-error" role="alert">{error}</p>}
    {!data && !error && <p className="manage-notice">Loading open days…</p>}
    {data && days.length === 0 && <p className="manage-notice">No days are open for registration yet. Create your account now and come back as soon as the next games are scheduled.</p>}
    {days.length > 0 && day && <>
      <DayTabs days={days} currentId={day.day.id} onPick={setDayId} now={now} />
      <SlotBoardPreview day={day} now={now} />
    </>}
    <SignupPanel onSignedIn={onSignedIn} />
  </div>;
}

function CreateTeamForm({ onCreate }: { onCreate: (name: string) => Promise<void> }) {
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
    <p className="dr-note">Your team is created instantly. No organizer approval or invite needed.</p>
    <label className="dr-field">Team name<input value={name} onChange={(e) => setName(e.target.value)} required minLength={2} maxLength={60} autoComplete="organization" placeholder="e.g. Kano Reapers" /></label>
    {error && <p className="dr-banner is-error" role="alert">{error}</p>}
    <button type="submit" className="dr-auth-go" disabled={busy || name.trim().length < 2}>{busy ? "Creating team…" : "Create team & continue"}</button>
  </form>;
}

function Desk({ token, onRefreshSession }: { token: string; onRefreshSession: () => Promise<void> }) {
  const [data, setData] = useState<RegistrationData | null>(null);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [dayId, setDayId] = useState<string | null>(null);
  const [teamId, setTeamId] = useState<string | null>(() => localStorage.getItem("register-team"));
  const [slot, setSlot] = useState<number | null>(null);
  const [starters, setStarters] = useState<string[]>([]);
  const [starterNames, setStarterNames] = useState<string[]>(emptyNames);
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

  useEffect(() => { setSlot(mine?.slot ?? null); setStarters(mine?.player_ids ?? []); setStarterNames(emptyNames()); setNotice(""); }, [day?.day.id, team?.id, mine?.slot, mine?.player_ids.join(",")]);

  async function createTeam(name: string) {
    const { data: created } = await api.registrationCreateTeam(token, name);
    localStorage.setItem("register-team", created.id);
    setTeamId(created.id);
    await load();
    await onRefreshSession();
    setNotice(`${created.name} is ready. Pick a free slot and name your starters.`);
  }
  async function save() {
    if (!day || !team || slot === null || busy) return;
    setBusy(true); setError(""); setNotice("");
    try {
      const names = starterNames.map((value) => value.trim()).filter(Boolean);
      const byName = team.pool.length === 0;
      await api.registrationSave(token, day.day.id, {
        squad_id: team.id, slot_number: slot,
        player_ids: byName ? [] : starters,
        ...(byName && names.length > 0 ? { starter_names: names } : {}),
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
    try { await api.registrationCancel(token, day.day.id, team.id); await load(); setSlot(null); setStarters([]); setStarterNames(emptyNames()); setNotice("Registration cancelled. Your slot is free again."); }
    catch (e) { setError(explain(e)); }
    finally { setBusy(false); }
  }
  const doneDays = new Set(days.filter((d) => team && d.mine.some((m) => m.squad_id === team.id)).map((d) => d.day.id));

  if (!data) return <div className="dr-page">{error ? <p className="dr-banner is-error" role="alert">{error}</p> : <p className="manage-notice">Loading registration…</p>}</div>;
  if (data.teams.length === 0) return <div className="dr-page">
    <header><h1>Register your team</h1><p>You are signed in. Create your team below to take a slot — no organizer approval needed.</p></header>
    {error && <p className="dr-banner is-error" role="alert">{error}</p>}
    <CreateTeamForm onCreate={createTeam} />
  </div>;
  if (!day) return <div className="dr-page"><h1>Register for the day</h1><p className="manage-notice">No days are open for registration yet. Registration opens as soon as the week’s games are scheduled.</p></div>;

  const tz = day.day.timezone;
  const toggle = (id: string) => setStarters((cur) => cur.includes(id) ? cur.filter((x) => x !== id) : cur.length >= STARTERS ? cur : [...cur, id]);
  const changed = slot !== (mine?.slot ?? null)
    || starters.slice().sort().join() !== (mine?.player_ids ?? []).slice().sort().join()
    || (team?.pool.length === 0 && starterNames.some((name) => name.trim() !== ""));

  return <div className="dr-page">
    <header><h1>Register for the day</h1><p>Pick your slot and your starters. Slots are first come, first served and reset every week.</p></header>
    <RoomCodes token={token} />
    <DayTabs days={days} currentId={day.day.id} onPick={setDayId} now={now} done={doneDays} />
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

    <h2>2 · Your starters <span>— {team?.pool.length === 0 ? `${starterNames.filter((n) => n.trim()).length} named` : `${starters.length} of ${STARTERS}`}</span></h2>
    {team && team.pool.length === 0
      ? <div className="dr-starters-new">
          <p className="dr-note">Type your starting players’ in-game names. We’ll add them to your team pool automatically so you can pick them next time.</p>
          <div className="dr-name-grid">{Array.from({ length: STARTERS }, (_, i) => <label key={i} className="dr-field">Starter {i + 1}
            <input value={starterNames[i] ?? ""} disabled={!canEdit} maxLength={100} placeholder="Player IGN" onChange={(e) => setStarterNames((cur) => cur.map((value, index) => index === i ? e.target.value : value))} /></label>)}</div>
        </div>
      : <><p className="dr-note">Everyone else in your pool counts as a sub, with nothing to fill in.</p>
        <ul className="dr-pool">{team?.pool.map((p) => { const on = starters.includes(p.id); return <li key={p.id}><button type="button" aria-pressed={on} disabled={!canEdit || (!on && starters.length >= STARTERS)} className={on ? "is-on" : ""} onClick={() => toggle(p.id)}><span>{on ? "✓" : ""}</span>{p.ign}</button></li>; })}</ul></>}

    {!data.can_override && <details className="dr-add-team"><summary>Register another team</summary><CreateTeamForm onCreate={createTeam} /></details>}

    {day.can_override && day.unregistered && <details className="dr-board"><summary>Organizer board · {day.registered} registered · {day.unregistered.length} not yet</summary>
      <h3>Registered</h3><ul>{day.slots.filter((s) => s.registration).map((s) => <li key={s.slot}><b>{s.slot}</b> {s.registration!.team}<small>{s.registration!.starters?.length ? s.registration!.starters.map((p) => p.ign).join(", ") : "no starters named"}</small></li>)}</ul>
      <h3>Not registered</h3><ul>{day.unregistered.map((t) => <li key={t.id}><button type="button" className="dr-linkish" onClick={() => { setTeamId(t.id); localStorage.setItem("register-team", t.id); window.scrollTo({ top: 0, behavior: "smooth" }); }}>{t.name}</button><small>{t.owner ?? "no owner"}</small></li>)}</ul>
      <button type="button" className="dr-share" onClick={() => void shareLineup()}>Share lineup for WhatsApp</button>
      <p className="dr-note">To register a team for someone, pick it in the Team box above (admins see every team).</p></details>}

    <div className="dr-bar">
      <div><strong>{team?.name}</strong><small>{slot === null ? "Pick a slot" : `Slot ${slot} · ${team?.pool.length === 0 ? `${starterNames.filter((n) => n.trim()).length} named` : `${starters.length} starter${starters.length === 1 ? "" : "s"}`}`}</small></div>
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
    {checking ? <p className="manage-notice">Checking your session…</p>
      : !session ? <>{error && <p className="manage-error" role="alert">{error}</p>}<OpenRegistration onSignedIn={setSession} /></>
      : <Desk token={session.token} onRefreshSession={refreshSession} />}
  </Shell>;
}
