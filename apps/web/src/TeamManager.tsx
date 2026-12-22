import { useCallback, useEffect, useState } from "react";
import { api, ApiError } from "./api/client";
import type { AccountTeam, AccountTeamDetail } from "./api/types";
import { Shell, type Session } from "./CompetitionManager";
import { clearStoredToken, getStoredToken } from "./authStorage";
import { disableAdminPush } from "./AdminAlerts";
import "./team-manager.css";

const explain = (error: unknown) => error instanceof ApiError
  ? [...new Set([error.message, ...Object.values(error.errors).flat()])].filter(Boolean).join(" ")
  : "Something went wrong. Try again.";
const createdLabel = (iso: string | null) => iso
  ? new Date(iso).toLocaleDateString(undefined, { day: "numeric", month: "short", year: "numeric" })
  : "—";

type DetailState = { teamId: string; loading: boolean; data: AccountTeamDetail | null; error: string };

function TeamsDesk({ token }: { token: string }) {
  const [teams, setTeams] = useState<AccountTeam[] | null>(null);
  const [error, setError] = useState("");
  const [notice, setNotice] = useState("");
  const [newName, setNewName] = useState("");
  const [creating, setCreating] = useState(false);
  const [createError, setCreateError] = useState("");
  const [editingId, setEditingId] = useState<string | null>(null);
  const [editName, setEditName] = useState("");
  const [editError, setEditError] = useState("");
  const [busy, setBusy] = useState("");
  const [detail, setDetail] = useState<DetailState | null>(null);

  const load = useCallback(async (signal?: AbortSignal) => {
    try {
      const { data } = await api.accountTeams(token, signal);
      setTeams(data);
      setError("");
    } catch (caught) {
      if (!signal?.aborted) setError(explain(caught));
    }
  }, [token]);
  useEffect(() => {
    const controller = new AbortController();
    void load(controller.signal);
    return () => controller.abort();
  }, [load]);

  async function createTeam(event: React.FormEvent) {
    event.preventDefault();
    const name = newName.trim();
    if (creating || name.length < 2) return;
    setCreating(true); setCreateError(""); setNotice("");
    try {
      const { data } = await api.createAccountTeam(token, name);
      setNewName("");
      await load();
      setNotice(`${data.name} created. It shares your account player pool.`);
    } catch (caught) {
      setCreateError(explain(caught));
    } finally {
      setCreating(false);
    }
  }

  async function toggleDetail(teamId: string) {
    if (detail?.teamId === teamId) { setDetail(null); return; }
    setDetail({ teamId, loading: true, data: null, error: "" });
    try {
      const { data } = await api.accountTeam(token, teamId);
      setDetail((current) => current?.teamId === teamId ? { teamId, loading: false, data, error: "" } : current);
    } catch (caught) {
      setDetail((current) => current?.teamId === teamId ? { teamId, loading: false, data: null, error: explain(caught) } : current);
    }
  }

  function startEdit(team: AccountTeam) {
    setEditingId(team.id);
    setEditName(team.name);
    setEditError("");
    setNotice("");
  }

  async function saveEdit(event: React.FormEvent, teamId: string) {
    event.preventDefault();
    const name = editName.trim();
    if (busy || name.length < 2) return;
    setBusy(teamId); setEditError(""); setNotice("");
    try {
      const { data } = await api.updateAccountTeam(token, teamId, name);
      setEditingId(null);
      await load();
      if (detail?.teamId === teamId) {
        const refreshed = await api.accountTeam(token, teamId);
        setDetail({ teamId, loading: false, data: refreshed.data, error: "" });
      }
      setNotice(`${data.name} renamed.`);
    } catch (caught) {
      setEditError(explain(caught));
    } finally {
      setBusy("");
    }
  }

  async function removeTeam(team: AccountTeam) {
    if (busy) return;
    if (!window.confirm(`Delete ${team.name}? Teams with competition history are archived instead of permanently deleted.`)) return;
    setBusy(team.id); setError(""); setNotice("");
    try {
      const { data } = await api.deleteAccountTeam(token, team.id);
      if (editingId === team.id) setEditingId(null);
      if (detail?.teamId === team.id) setDetail(null);
      await load();
      setNotice(data.message);
    } catch (caught) {
      setError(explain(caught));
    } finally {
      setBusy("");
    }
  }

  return <div className="tm-page">
    <header className="tm-head">
      <div>
        <p className="manage-eyebrow">ACCOUNT TEAMS</p>
        <h1>Your teams<span>.</span></h1>
        <p>Create, rename, inspect and remove the teams your account runs. Every team shares your account player pool.</p>
      </div>
      <a className="tm-register-link" href="/register">Daily registration →</a>
    </header>
    {error && <p className="manage-error" role="alert">{error}</p>}
    {notice && <p className="tm-notice" role="status">{notice}</p>}

    <section className="tm-panel" aria-labelledby="tm-create-title">
      <h2 id="tm-create-title">Create a team</h2>
      <form className="tm-create-form" onSubmit={(event) => void createTeam(event)}>
        <label htmlFor="tm-new-team">Team name</label>
        <div className="tm-create-row">
          <input id="tm-new-team" required minLength={2} maxLength={60} value={newName} placeholder="e.g. Kano Reapers" onChange={(event) => setNewName(event.target.value)} disabled={creating} />
          <button className="tm-primary" disabled={creating || newName.trim().length < 2}>{creating ? "Creating…" : "Create team"}</button>
        </div>
      </form>
      {createError && <p className="manage-error" role="alert">{createError}</p>}
      <p className="tm-hint">New teams join your account player pool, so players can be picked for any of your teams.</p>
    </section>

    <section className="tm-list" aria-labelledby="tm-list-title">
      <div className="tm-list-head"><h2 id="tm-list-title">Teams</h2><span>{teams ? teams.length : "…"}</span></div>
      {!teams ? <p className="manage-notice">Loading your teams…</p>
        : teams.length === 0 ? <div className="tm-empty"><strong>No teams yet.</strong><span>Create your first team above to start registering for daily scrims.</span></div>
          : <ul className="tm-cards">{teams.map((team) => {
            const editing = editingId === team.id;
            const open = detail?.teamId === team.id;
            return <li key={team.id} className={`tm-card${editing ? " is-editing" : ""}${open ? " is-open" : ""}`}>
              <div className="tm-card-main">
                {editing ? <form className="tm-edit-form" onSubmit={(event) => void saveEdit(event, team.id)}>
                  <label className="sr-only" htmlFor={`tm-edit-${team.id}`}>Team name</label>
                  <input id={`tm-edit-${team.id}`} autoFocus required minLength={2} maxLength={60} value={editName} onChange={(event) => setEditName(event.target.value)} disabled={busy === team.id} />
                  <button className="tm-primary" disabled={busy === team.id || editName.trim().length < 2}>{busy === team.id ? "Saving…" : "Save"}</button>
                  <button type="button" className="tm-secondary" onClick={() => { setEditingId(null); setEditError(""); }} disabled={busy === team.id}>Cancel</button>
                </form> : <div>
                  <h3>{team.name}</h3>
                  <p className="tm-meta">{team.owned ? "Owned by this account" : "Managed by this account"} · {team.roster_count} player{team.roster_count === 1 ? "" : "s"} in roster · created {createdLabel(team.created_at)}</p>
                </div>}
                {editError && editing && <p className="manage-error" role="alert">{editError}</p>}
              </div>
              <div className="tm-actions">
                {!editing && <button type="button" className="tm-secondary" onClick={() => void toggleDetail(team.id)} aria-expanded={open}>{open ? "Hide details" : "Details"}</button>}
                {!editing && <button type="button" className="tm-secondary" onClick={() => startEdit(team)}>Rename</button>}
                {!editing && <button type="button" className="tm-danger" onClick={() => void removeTeam(team)} disabled={busy === team.id}>{busy === team.id ? "Removing…" : "Delete"}</button>}
              </div>
              {open && <div className="tm-detail">
                {detail.loading ? <p className="tm-hint">Loading team details…</p>
                  : detail.error ? <p className="manage-error" role="alert">{detail.error}</p>
                    : detail.data && <>
                      <div className="tm-detail-grid">
                        <div><span>Owner</span><strong>{detail.data.owner ?? (detail.data.owned ? "This account" : "Account team")}</strong></div>
                        <div><span>Account pool</span><strong>{detail.data.pool.length} player{detail.data.pool.length === 1 ? "" : "s"}</strong></div>
                        <div><span>Roster</span><strong>{detail.data.roster.length} player{detail.data.roster.length === 1 ? "" : "s"}</strong></div>
                        <div><span>Status</span><strong>{detail.data.status}</strong></div>
                      </div>
                      <h4>Roster</h4>
                      {detail.data.roster.length ? <ul className="tm-chips">{detail.data.roster.map((member) => <li key={member.membership_id}>{member.ign}</li>)}</ul>
                        : <p className="tm-hint">No players in this team’s saved roster yet.</p>}
                      <h4>Account player pool</h4>
                      {detail.data.pool.length ? <ul className="tm-chips is-pool">{detail.data.pool.map((player) => <li key={player.id}>{player.ign}</li>)}</ul>
                        : <p className="tm-hint">Your account pool is still empty. Add players while registering or from Clans &amp; players.</p>}
                      {detail.data.upcoming.length > 0 && <>
                        <h4>Upcoming registrations</h4>
                        <ul className="tm-upcoming">{detail.data.upcoming.map((entry) => <li key={entry.day_id}><b>{entry.date}</b><span>{entry.event ?? "Competition"} · Slot {entry.slot}</span></li>)}</ul>
                      </>}
                    </>}
              </div>}
            </li>;
          })}</ul>}
    </section>
  </div>;
}

export default function TeamManager() {
  const [session, setSession] = useState<Session | null>(null);
  const [checking, setChecking] = useState(true);
  const [error, setError] = useState("");

  useEffect(() => {
    const token = getStoredToken();
    if (!token) { setChecking(false); return; }
    const controller = new AbortController();
    api.me(token, controller.signal).then(({ data }) => setSession({ token, user: data }))
      .catch((caught) => {
        if (!controller.signal.aborted) {
          if (caught instanceof ApiError && caught.status === 401) clearStoredToken();
          setError(explain(caught));
        }
      })
      .finally(() => { if (!controller.signal.aborted) setChecking(false); });
    return () => controller.abort();
  }, []);
  useEffect(() => {
    if (checking || session) return;
    const next = window.location.pathname + window.location.search;
    window.location.replace(`/sign-in?next=${encodeURIComponent(next)}`);
  }, [checking, session]);
  async function logout() {
    if (session) { await disableAdminPush(session.token).catch(() => {}); await api.logout(session.token).catch(() => {}); }
    clearStoredToken(); setSession(null);
  }
  return <Shell session={session} onLogout={() => void logout()} section="teams">
    {checking || !session
      ? <p className="manage-notice" role="status">{error || (checking ? "Checking your session…" : "Redirecting to sign in…")}</p>
      : <TeamsDesk token={session.token} />}
  </Shell>;
}
