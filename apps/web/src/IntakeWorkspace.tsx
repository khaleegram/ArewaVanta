import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { api, ApiError } from "./api/client";
import type { ManageEventSummary, PublicPlayer } from "./api/types";
import type { IntakeBoard, IntakeCandidate, IntakeDraft, IntakeGameState, IntakeImpact, IntakeIssue, IntakeLine, IntakeMemory, IntakeOp, IntakePublishResult, IntakeRow } from "./intakeTypes";
import { Shell, SignIn, type Session } from "./CompetitionManager";
import { clearStoredToken, getStoredToken } from "./authStorage";
import { disableAdminPush } from "./AdminAlerts";
import { formatDate } from "./presentation";
import { extractFrames, isVideoFile } from "./videoFrames";
import "./intake.css";

const explain = (error: unknown) => error instanceof ApiError
  ? [...new Set([error.message, ...Object.values(error.errors).flat()])].slice(0, 3).join(" ")
  : error instanceof Error ? error.message : "Could not complete that request. Please try again.";
const ordinal = (n: number | null) => n === null ? "?" : n + (["th", "st", "nd", "rd"][(n % 100 >> 3) ^ 1 && n % 10 < 4 ? n % 10 : 0]);
const params = () => new URLSearchParams(location.search);
const urlFor = (eventId: string, draftId: string | null) => `/manage/assistant/results?event=${encodeURIComponent(eventId)}${draftId ? `&draft=${encodeURIComponent(draftId)}` : ""}`;
const STATE: Record<IntakeGameState, { label: string; tone: string }> = {
  empty: { label: "Empty", tone: "muted" }, upcoming: { label: "Not played", tone: "muted" }, saved: { label: "Saved", tone: "ok" },
  reading: { label: "Reading…", tone: "busy" }, failed: { label: "Failed", tone: "bad" }, needs_you: { label: "Needs you", tone: "warn" }, ready: { label: "Ready", tone: "go" },
};

function Sheet({ title, onClose, children }: { title: string; onClose: () => void; children: React.ReactNode }) {
  const ref = useRef<HTMLDialogElement>(null);
  useEffect(() => { ref.current?.showModal(); }, []);
  return <dialog className="ik-sheet" ref={ref} onClose={onClose} onClick={(e) => { if (e.target === ref.current) onClose(); }}><div className="ik-sheet-head"><h2>{title}</h2><button type="button" onClick={onClose} aria-label="Close">×</button></div><div className="ik-sheet-body">{children}</div></dialog>;
}

export default function IntakeWorkspace() {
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
  return <Shell session={session} onLogout={logout} section="assistant">
    {checking ? <p className="manage-notice">Checking your session…</p>
      : !session ? <><SignIn onSuccess={setSession} />{error && <p className="manage-error">{error}</p>}</>
      : <Desk token={session.token} />}
  </Shell>;
}

function Desk({ token }: { token: string }) {
  const [events, setEvents] = useState<ManageEventSummary[] | null>(null);
  const [eventId, setEventId] = useState<string | null>(() => params().get("event"));
  const [board, setBoard] = useState<IntakeBoard | null>(null);
  const [draftId, setDraftId] = useState<string | null>(() => params().get("draft"));
  const [error, setError] = useState("");
  const [busy, setBusy] = useState<string | null>(null);
  const [tile, setTile] = useState<{ matchId: string; title: string; state: IntakeGameState; saved: number } | null>(null);
  const [picker, setPicker] = useState(false);
  const [memory, setMemory] = useState(false);

  useEffect(() => {
    const controller = new AbortController();
    api.manageEvents(token, 1, controller.signal).then(({ data }) => {
      const today = new Date().toISOString().slice(0, 10);
      const sorted = [...data].filter((e) => !e.skipped_at).sort((a, b) => (b.start_date ?? "").localeCompare(a.start_date ?? ""));
      setEvents(sorted);
      setEventId((current) => current ?? sorted.find((e) => e.id === localStorage.getItem("assistant-last-event"))?.id ?? sorted.find((e) => (e.start_date ?? "") <= today)?.id ?? sorted[0]?.id ?? null);
    }).catch((e) => { if (!controller.signal.aborted) setError(explain(e)); });
    return () => controller.abort();
  }, [token]);

  const loadBoard = useCallback(async (signal?: AbortSignal) => {
    if (!eventId) return;
    try { const { data } = await api.intakeBoard(token, eventId, signal); setBoard(data); setError(""); }
    catch (e) { if (!signal?.aborted) setError(explain(e)); }
  }, [token, eventId]);
  useEffect(() => {
    if (!eventId) return;
    localStorage.setItem("assistant-last-event", eventId);
    const controller = new AbortController();
    void loadBoard(controller.signal);
    return () => controller.abort();
  }, [eventId, loadBoard]);
  const reading = board?.days.some((d) => d.games.some((g) => g.state === "reading")) || board?.unplaced.some((u) => u.status === "reading");
  useEffect(() => {
    if (!reading || draftId) return;
    const timer = setInterval(() => void loadBoard(), 4000);
    return () => clearInterval(timer);
  }, [reading, draftId, loadBoard]);

  function open(id: string | null) {
    setDraftId(id); setTile(null);
    if (eventId) history.pushState(null, "", urlFor(eventId, id));
    if (!id) void loadBoard();
  }
  useEffect(() => {
    const onPop = () => setDraftId(params().get("draft"));
    window.addEventListener("popstate", onPop);
    return () => window.removeEventListener("popstate", onPop);
  }, []);

  async function upload(selected: FileList | null, matchId: string | null) {
    if (!selected?.length || !eventId) return;
    setError(""); setTile(null);
    const picked = Array.from(selected);
    let files = picked.filter((f) => !isVideoFile(f));
    if (files.some((f) => !["image/jpeg", "image/png", "image/webp"].includes(f.type) || f.size > 5 * 1024 * 1024)) { setError("Use JPEG, PNG or WebP images up to 5 MB each, or a screen recording."); return; }
    try {
      for (const video of picked.filter(isVideoFile)) {
        setBusy(`Cutting frames from “${video.name}”…`);
        files = [...files, ...await extractFrames(video, () => {})];
      }
      if (files.length > 40) { setError("That is more than 40 files. Send fewer, or a shorter recording."); setBusy(null); return; }
      setBusy(`Uploading ${files.length} screenshot${files.length === 1 ? "" : "s"}…`);
      const { data } = await api.intakeUpload(token, eventId, files, matchId);
      setBusy(null);
      open(data.id);
    } catch (e) { setBusy(null); setError(explain(e)); }
  }

  if (!events || (eventId && !board && !error)) return <p className="manage-notice">Opening the assistant…</p>;
  if (!eventId) return <p className="manage-notice">No competitions yet.</p>;
  const current = events.find((e) => e.id === eventId);
  if (draftId) return <DraftView token={token} eventId={eventId} draftId={draftId} board={board} onClose={() => open(null)} onOpen={open} />;
  const needs = (board?.days ?? []).flatMap((d) => d.games.filter((g) => g.draft).map((g) => ({ ...g, date: d.date })));
  return <div className="ik-page">
    <header className="ik-top">
      <div><small>Result assistant</small><button type="button" className="ik-event" onClick={() => setPicker(true)}>{current?.title ?? board?.event.title} <span aria-hidden="true">▾</span></button></div>
      <span className="ik-top-actions"><a className="ik-chat" href="/manage/assistant">Ask</a><button type="button" className="ik-chat" onClick={() => setMemory(true)}>Memory</button></span>
    </header>
    {error && <p className="ik-banner is-error" role="alert">{error}<button type="button" onClick={() => setError("")} aria-label="Dismiss">×</button></p>}
    {busy && <p className="ik-banner" role="status">{busy}</p>}
    <label className="ik-drop">
      <input type="file" multiple accept="image/jpeg,image/png,image/webp,video/mp4,video/quicktime,video/webm,.mp4,.mov" disabled={!!busy} onChange={(e) => { void upload(e.target.files, null); e.target.value = ""; }} />
      <strong>Add screenshots or a screen recording</strong><span>I find the game, match the players, and show you a short review.</span>
    </label>
    {needs.length > 0 && <section className="ik-queue" aria-label="Waiting for you"><h2>Waiting for you</h2>
      {needs.map((g) => <button type="button" key={g.draft!.id} className={`ik-queue-item is-${STATE[g.state].tone}`} onClick={() => open(g.draft!.id)}>
        <b>{formatDate(g.date)} · G{g.game}</b><span>{g.state === "reading" ? "Reading the screenshots…" : g.state === "failed" ? "Could not read — open to retry" : g.draft!.questions > 0 ? `${g.draft!.questions} question${g.draft!.questions === 1 ? "" : "s"} · ${g.draft!.teams ?? "?"} teams` : `${g.draft!.teams ?? "?"} teams ready to save`}</span><i aria-hidden="true">›</i></button>)}
      {board?.unplaced.map((u) => <button type="button" key={u.id} className="ik-queue-item is-warn" onClick={() => open(u.id)}><b>Which game?</b><span>{u.status === "reading" ? "Reading…" : `${u.teams ?? "?"} teams read — pick the game`}</span><i aria-hidden="true">›</i></button>)}
    </section>}
    {board?.days.map((day) => <section key={day.date} className="ik-day"><h2>{formatDate(day.date)}{day.label ? <small> · {day.label}</small> : null}</h2>
      <div className="ik-games">{day.games.map((g) => <button type="button" key={g.match_id} className={`ik-game is-${STATE[g.state].tone}`}
        onClick={() => g.draft ? open(g.draft.id) : setTile({ matchId: g.match_id, title: `${formatDate(day.date)} · Game ${g.game}`, state: g.state, saved: g.saved_teams })}>
        <b>G{g.game}</b><small>{g.map ?? "Game"}</small><span>{STATE[g.state].label}</span><em>{g.state === "saved" ? `${g.saved_teams} teams` : g.draft ? `${g.draft.teams ?? "…"} teams` : " "}</em></button>)}</div></section>)}
    {tile && <Sheet title={tile.title} onClose={() => setTile(null)}>
      <p className="ik-note">{tile.state === "saved" ? `${tile.saved} teams are saved. Adding screenshots starts a review that changes only what you approve.` : "This game is empty."}</p>
      <label className="ik-primary-label"><input type="file" multiple accept="image/jpeg,image/png,image/webp,video/mp4,video/quicktime,video/webm,.mp4,.mov" onChange={(e) => { void upload(e.target.files, tile.matchId); e.target.value = ""; }} />Add screenshots for this game</label>
      <a className="ik-link" href={`/manage/competitions/${encodeURIComponent(eventId)}/results?match=${encodeURIComponent(tile.matchId)}`}>Open results by hand ↗</a>
    </Sheet>}
    {memory && <MemorySheet token={token} eventId={eventId} onClose={() => setMemory(false)} />}
    {picker && <Sheet title="Competition" onClose={() => setPicker(false)}><ul className="ik-pick">{events.map((e) => <li key={e.id}><button type="button" className={e.id === eventId ? "is-current" : ""} onClick={() => { setPicker(false); setBoard(null); setEventId(e.id); history.replaceState(null, "", urlFor(e.id, null)); }}><strong>{e.title}</strong><small>{e.start_date ?? "No date"} · {e.scored_match_count}/{e.match_count} games scored</small></button></li>)}</ul></Sheet>}
  </div>;
}

function NumberField({ value, label, onCommit, disabled }: { value: number | null; label: string; onCommit: (v: number | null) => void; disabled?: boolean }) {
  const [text, setText] = useState(value === null ? "" : String(value));
  useEffect(() => setText(value === null ? "" : String(value)), [value]);
  const commit = () => {
    const parsed = text.trim() === "" ? null : Number(text);
    if (parsed !== null && (!Number.isInteger(parsed) || parsed < 0 || parsed > 999)) { setText(value === null ? "" : String(value)); return; }
    if (parsed !== value) onCommit(parsed);
  };
  return <input className="ik-num" inputMode="numeric" aria-label={label} value={text} disabled={disabled} onChange={(e) => setText(e.target.value.replace(/[^0-9]/g, ""))} onBlur={commit} onKeyDown={(e) => { if (e.key === "Enter") e.currentTarget.blur(); }} />;
}

function DraftView({ token, eventId, draftId, board, onClose, onOpen }: { token: string; eventId: string; draftId: string; board: IntakeBoard | null; onClose: () => void; onOpen: (id: string | null) => void }) {
  const [draft, setDraft] = useState<IntakeDraft | null>(null);
  const [error, setError] = useState("");
  const [busy, setBusy] = useState(false);
  const [saved, setSaved] = useState<IntakePublishResult | null>(null);
  const [open, setOpen] = useState<string | null>(null);
  const [chooser, setChooser] = useState<{ line: IntakeLine; row: IntakeRow } | { game: true } | { proof: true } | null>(null);
  const [conflict, setConflict] = useState(false);
  const [impact, setImpact] = useState<IntakeImpact | null>(null);
  const [command, setCommand] = useState("");
  const [reply, setReply] = useState("");

  const load = useCallback(async (signal?: AbortSignal) => {
    try { const { data } = await api.intakeDraft(token, draftId, signal); setDraft(data); setError(""); }
    catch (e) { if (!signal?.aborted) setError(explain(e)); }
  }, [token, draftId]);
  useEffect(() => { const c = new AbortController(); void load(c.signal); return () => c.abort(); }, [load]);
  useEffect(() => {
    if (draft?.status !== "reading") return;
    const timer = setInterval(() => void load(), 2500);
    return () => clearInterval(timer);
  }, [draft?.status, load]);

  useEffect(() => {
    if (draft?.status !== "ready" || !draft.match) { setImpact(null); return; }
    const controller = new AbortController();
    const timer = setTimeout(() => { api.intakeImpact(token, draft.id, controller.signal).then(({ data }) => setImpact(data)).catch(() => {}); }, 400);
    return () => { clearTimeout(timer); controller.abort(); };
  }, [token, draft?.id, draft?.version, draft?.status, draft?.match?.id]);

  async function ask(event: React.FormEvent) {
    event.preventDefault();
    if (!draft || busy || !command.trim()) return;
    setBusy(true); setError(""); setReply("");
    try { const { data, reply: answer } = await api.intakeCommand(token, draft.id, draft.version, command.trim()); setDraft(data); setReply(answer); setCommand(""); }
    catch (e) { setError(explain(e)); if (e instanceof ApiError && e.status === 409) void load(); }
    finally { setBusy(false); }
  }
  async function undo() {
    if (!draft || busy) return;
    setBusy(true); setError("");
    try { const { data } = await api.intakeUndo(token, draft.id); setDraft(data); setSaved(null); }
    catch (e) { setError(explain(e)); }
    finally { setBusy(false); }
  }
  async function always(active: boolean) {
    if (!draft) return;
    await edit([{ op: "ruling", kind: "wrong_slot_zero", active }]);
  }

  async function edit(ops: IntakeOp[]) {
    if (!draft || busy) return;
    setBusy(true); setError("");
    try { const { data } = await api.intakeEdit(token, draft.id, draft.version, ops); setDraft(data); }
    catch (e) { setError(explain(e)); if (e instanceof ApiError && e.status === 409) void load(); }
    finally { setBusy(false); }
  }
  async function save() {
    if (!draft || busy) return;
    setBusy(true); setError(""); setConflict(false);
    try { const { data } = await api.intakePublish(token, draft.id); setDraft(data.draft); setSaved(data.result); }
    catch (e) { if (e instanceof ApiError && e.status === 409) setConflict(true); setError(explain(e)); }
    finally { setBusy(false); }
  }
  async function discard() {
    if (!draft || busy) return;
    setBusy(true);
    try { await api.intakeDiscard(token, draft.id); onClose(); } catch (e) { setError(explain(e)); setBusy(false); }
  }

  if (!draft) return <div className="ik-page">{error ? <p className="ik-banner is-error" role="alert">{error} <button type="button" onClick={onClose}>Back</button></p> : <p className="manage-notice">Opening review…</p>}</div>;
  const body = draft.draft;
  const rows = body?.rows ?? [];
  const questions = body?.questions ?? [];
  const notes = (body?.issues ?? []).filter((i) => i.level === "warning" || (i.level === "info" && i.code === "new_players"));
  const kills = rows.reduce((sum, row) => sum + (row.team_kills ?? 0), 0);
  const savable = rows.filter((row) => row.squad_id !== null);
  const held = rows.length - savable.length;
  const title = draft.match ? `${formatDate(draft.match.date)} · Game ${draft.match.game}` : "Which game is this?";
  const games = (board?.days ?? []).flatMap((d) => d.games.map((g) => ({ ...g, date: d.date })));
  const finished = draft.status === "published" || saved !== null;
  const outOfSlot = rows.some((r) => r.status === "out_of_slot");

  return <div className="ik-page ik-draft">
    <header className="ik-top">
      <button type="button" className="ik-back" onClick={onClose} aria-label="Back to the weekend">←</button>
      <div className="ik-title"><strong>{title}</strong>
        {draft.match && draft.game && !finished && <button type="button" className="ik-game-chip" onClick={() => setChooser({ game: true })}>{draft.game.source === "inferred" && !draft.game.certain ? "Assumed — change" : draft.game.source === "inferred" ? "Found from the scoreboard" : "Change game"}</button>}</div>
      {draft.files.length > 0 && <button type="button" className="ik-chat" onClick={() => setChooser({ proof: true })}>{draft.files.length} 📷</button>}
    </header>
    {error && <p className="ik-banner is-error" role="alert">{error}<button type="button" onClick={() => setError("")} aria-label="Dismiss">×</button></p>}
    {conflict && <p className="ik-banner is-warn">The game changed after you started. <button type="button" onClick={() => { setConflict(false); void edit([{ op: "rebase" }]); }}>Review on top of the latest</button></p>}

    {draft.status === "reading" && <p className="ik-working" role="status"><span className="ik-dots" aria-hidden="true"><i /><i /><i /></span>Reading {draft.files.length} screenshot{draft.files.length === 1 ? "" : "s"}… <small>Usually under a minute. You can leave; it keeps going.</small></p>}
    {draft.status === "failed" && <div className="ik-fail"><strong>I could not read that.</strong><p>{draft.error}</p><div className="ik-actions"><button type="button" onClick={() => void discard()}>Discard and try again</button><a href={`/manage/competitions/${encodeURIComponent(eventId)}/results`}>Enter by hand ↗</a></div></div>}
    {draft.status === "ready" && !draft.match && <GamePicker draft={draft} games={games} busy={busy} onPick={(matchId) => void edit([{ op: "set_game", match_id: matchId }])} />}

    {draft.status === "undone" && <section className="ik-done"><h2>Undone</h2><p>The game is back to how it was before you saved this review.</p><div className="ik-actions"><button type="button" className="ik-primary" onClick={() => onOpen(null)}>Back to the weekend</button></div></section>}
    {draft.status === "published" && !saved && <section className="ik-done"><h2>✓ Saved</h2><p>This review was saved{draft.published_at ? ` on ${formatDate(draft.published_at.slice(0, 10))}` : ""}.</p><div className="ik-actions">{draft.can_undo && <button type="button" disabled={busy} onClick={() => void undo()}>Undo this save</button>}<button type="button" className="ik-primary" onClick={() => onOpen(null)}>Back to the weekend</button></div></section>}
    {finished && saved && <section className="ik-done"><h2>✓ Saved</h2><p><strong>{saved.saved_teams}</strong> teams{saved.created_players > 0 ? <> · <strong>{saved.created_players}</strong> new player{saved.created_players === 1 ? "" : "s"} created</> : null}</p>
      {saved.held.length > 0 && <p className="ik-note">{saved.held.length} team{saved.held.length === 1 ? "" : "s"} could not be saved because the slot has no squad in this game: {saved.held.map((h) => `slot ${h.slot ?? "?"} (${h.placement !== null ? ordinal(h.placement) : "no place"}, ${h.team_kills ?? "?"} kills)`).join(", ")}. Add the squad to the game, then send the screenshots again.</p>}
      <div className="ik-actions"><a href={`/manage/competitions/${encodeURIComponent(eventId)}/results?match=${encodeURIComponent(draft.match?.id ?? "")}`}>View results ↗</a>{draft.can_undo && <button type="button" disabled={busy} onClick={() => void undo()}>Undo this save</button>}<button type="button" className="ik-primary" onClick={() => onOpen(null)}>Back to the weekend</button></div></section>}

    {draft.status === "ready" && draft.match && body && !finished && <>
      <p className="ik-summary"><strong>{rows.length}</strong> teams · <strong>{kills}</strong> kills{body.stats.new > 0 && <> · <strong>{body.stats.new}</strong> new</>}</p>
      {questions.length > 0 ? <section className="ik-needs"><h2>Needs you · {questions.length}</h2>{questions.map((q, i) => <Question key={`${q.name}:${i}`} issue={q} busy={busy} onOp={(op) => void edit([op])} onSearch={() => { const line = rows.flatMap((r) => r.players.map((p) => ({ line: p, row: r }))).find((x) => x.line.printed === q.name); if (line) setChooser(line); }} />)}</section>
        : <p className="ik-ok">✓ Nothing needs you. Check the teams, then save.</p>}
      {notes.length > 0 && <details className="ik-notes"><summary>{notes.length} note{notes.length === 1 ? "" : "s"}</summary>{notes.map((n, i) => <p key={i} className={`is-${n.level}`}>{n.text}</p>)}</details>}
      {outOfSlot && <p className="ik-rule">{draft.rule_wrong_slot_zero ? <>Rule on: a squad playing out of its slot scores 0. <button type="button" className="ik-linkish" disabled={busy} onClick={() => void always(false)}>Turn off</button></> : <>A squad played out of its slot. Open it to penalise it, or <button type="button" className="ik-linkish" disabled={busy} onClick={() => void always(true)}>always score 0 for this</button>.</>}</p>}
      {impact && impact.rows.length > 0 && <details className="ik-impact"><summary>Standings after saving · {impact.rows.length} change{impact.rows.length === 1 ? "" : "s"}</summary><ul>{impact.rows.slice(0, 12).map((r) => <li key={r.squad_id}><b>{r.after_rank}</b><span>{r.clan ?? `Slot ${r.slot ?? "?"}`}</span><em>{r.before_rank === null ? "new" : r.before_rank === r.after_rank ? "=" : r.before_rank > r.after_rank ? `▲${r.before_rank - r.after_rank}` : `▼${r.after_rank - r.before_rank}`}</em><i>{Number(r.after_points)} pts</i></li>)}</ul></details>}
      <ul className="ik-teams">{rows.map((row) => <TeamRow key={row.key} row={row} body={body} open={open === row.key} busy={busy} onToggle={() => setOpen(open === row.key ? null : row.key)} onOp={(op) => void edit([op])} onPlayer={(line) => setChooser({ line, row })} />)}</ul>
      {draft.drops.length > 0 && <p className="ik-note">Removed: {draft.drops.map((key) => <button type="button" className="ik-linkish" key={key} onClick={() => void edit([{ op: "restore", key }])}>slot {key} · restore</button>)}</p>}
      <form className="ik-command" onSubmit={(e) => void ask(e)}>
        <input value={command} maxLength={500} disabled={busy} onChange={(e) => setCommand(e.target.value)} placeholder="Tell me a change…" aria-label="Tell the assistant a change" />
        <button type="submit" disabled={busy || !command.trim()}>Send</button></form>
      {reply && <p className="ik-reply" role="status">{reply}</p>}
      <div className="ik-savebar"><div><strong>{savable.length}</strong> teams{held > 0 ? <small> · {held} held</small> : null}</div>
        <button type="button" className="ik-discard" disabled={busy} onClick={() => void discard()}>Discard</button>
        <button type="button" className="ik-primary" disabled={busy || savable.length === 0} onClick={() => void save()}>{busy ? "…" : `Save ${savable.length} teams`}</button></div>
    </>}

    {chooser && "game" in chooser && <Sheet title="Which game is this?" onClose={() => setChooser(null)}><GamePicker draft={draft} games={games} busy={busy} onPick={(matchId) => { setChooser(null); void edit([{ op: "set_game", match_id: matchId }]); }} /></Sheet>}
    {chooser && "proof" in chooser && <Sheet title="Your screenshots" onClose={() => setChooser(null)}><Proof token={token} draft={draft} /></Sheet>}
    {chooser && "line" in chooser && <PlayerSheet token={token} line={chooser.line} row={chooser.row} busy={busy} onClose={() => setChooser(null)} onOp={(op) => { setChooser(null); void edit([op]); }} />}
  </div>;
}

function GamePicker({ draft, games, busy, onPick }: { draft: IntakeDraft; games: { match_id: string; game: number; map: string | null; state: IntakeGameState; date: string }[]; busy: boolean; onPick: (matchId: string) => void }) {
  const ranked = draft.game?.ranked ?? [];
  const label = (m: { date: string; game: number }) => `${formatDate(m.date)} · Game ${m.game}`;
  return <section className="ik-games-pick"><p className="ik-note">{ranked.length ? "Most likely first:" : "Pick the game these screenshots belong to."}</p>
    {ranked.map((r) => <button type="button" key={r.match_id} disabled={busy} className="ik-pick-game" onClick={() => onPick(r.match_id)}><b>{label(r)}</b><small>{r.reasons.slice(0, 2).join(" · ")}</small></button>)}
    <label className="ik-field">Another game<select disabled={busy} value="" onChange={(e) => e.target.value && onPick(e.target.value)}><option value="">Choose…</option>{games.map((g) => <option key={g.match_id} value={g.match_id}>{label(g)} · {STATE[g.state].label}</option>)}</select></label></section>;
}

function Question({ issue, busy, onOp, onSearch }: { issue: IntakeIssue; busy: boolean; onOp: (op: IntakeOp) => void; onSearch: () => void }) {
  const name = issue.name ?? "";
  return <div className="ik-card"><p><strong>Who is “{name}”?</strong><span>{issue.text.replace(/^Who is[^?]*\?\s*/, "")}</span></p>
    <div className="ik-choices">{(issue.candidates ?? []).slice(0, 3).map((c: IntakeCandidate) => <button type="button" key={c.id} disabled={busy} onClick={() => onOp({ op: "link", name, player_id: c.id })}>It’s {c.ign}</button>)}
      <button type="button" disabled={busy} onClick={onSearch}>Someone else</button><button type="button" disabled={busy} onClick={() => onOp({ op: "create", name })}>New player</button><button type="button" className="ik-quiet" disabled={busy} onClick={() => onOp({ op: "skip", name })}>Leave out</button></div></div>;
}

function TeamRow({ row, body, open, busy, onToggle, onOp, onPlayer }: { row: IntakeRow; body: NonNullable<IntakeDraft["draft"]>; open: boolean; busy: boolean; onToggle: () => void; onOp: (op: IntakeOp) => void; onPlayer: (line: IntakeLine) => void }) {
  const flag = row.status === "unassigned" ? "No squad" : row.status === "out_of_slot" ? "Out of slot" : null;
  return <li className={`ik-team${open ? " is-open" : ""}${row.squad_id === null ? " is-held" : ""}`}>
    <button type="button" className="ik-team-head" aria-expanded={open} onClick={onToggle}>
      <b>{ordinal(row.placement)}</b><span><strong>{row.squad_id === null ? `Slot ${row.slot ?? "?"}` : `Slot ${row.slot ?? "?"} · ${row.clan ?? row.squad_name}`}</strong>{flag && <em className="ik-flag">{flag}</em>}</span><i>{row.team_kills ?? "?"} kills</i></button>
    {open && <div className="ik-team-body">
      <div className="ik-team-numbers"><label>Place<NumberField value={row.placement} label="Placement" disabled={busy} onCommit={(v) => onOp({ op: "row", key: row.key, placement: v })} /></label>
        <label>Team kills<NumberField value={row.team_kills} label="Team kills" disabled={busy} onCommit={(v) => onOp({ op: "row", key: row.key, team_kills: v })} /></label></div>
      {row.status !== "matched" && <label className="ik-field">{row.status === "unassigned" ? "This slot has no squad in the game. Use squad:" : "Played by another squad? Use squad:"}<select disabled={busy} value="" onChange={(e) => e.target.value && onOp({ op: "squad", key: row.key, squad_id: e.target.value })}><option value="">{row.suggested_squad ? `Suggested: ${row.suggested_squad.name}` : "Choose…"}</option>{body.squads.map((s) => <option key={s.squad_id} value={s.squad_id}>Slot {s.slot} · {s.name}</option>)}</select></label>}
      <ul className="ik-players">{row.players.map((line) => <li key={line.printed}>
        <button type="button" className={`ik-player is-${line.status}`} onClick={() => onPlayer(line)}><span><strong>{line.ign ?? line.printed}</strong>{line.ign && line.ign !== line.printed ? <small>read as “{line.printed}”</small> : null}</span><em>{{ matched: "", linked: "✓ yours", probable: "check", new: "new", ambiguous: "who?", unattributed: "no profile", unreadable: "unreadable", skipped: "left out" }[line.status]}</em></button>
        <NumberField value={line.kills} label={`Kills for ${line.printed}`} disabled={busy} onCommit={(v) => onOp({ op: "kills", key: row.key, name: line.printed, kills: v })} /></li>)}</ul>
      {row.unattributed_kills > 0 && <p className="ik-note">{row.unattributed_kills} kills belong to players without a profile; they stay in the team total.</p>}
      {row.status === "out_of_slot" && <label className="ik-check"><input type="checkbox" disabled={busy} checked={row.penalty !== null} onChange={(e) => onOp({ op: "penalty", key: row.key, on: e.target.checked })} /> Score this team 0 points (played out of its slot)</label>}
      <button type="button" className="ik-quiet" disabled={busy} onClick={() => onOp({ op: "drop", key: row.key })}>Remove this team from the review</button>
    </div>}
  </li>;
}

function PlayerSheet({ token, line, row, busy, onClose, onOp }: { token: string; line: IntakeLine; row: IntakeRow; busy: boolean; onClose: () => void; onOp: (op: IntakeOp) => void }) {
  const [term, setTerm] = useState("");
  const [found, setFound] = useState<PublicPlayer[]>([]);
  useEffect(() => {
    if (term.trim().length < 2) { setFound([]); return; }
    const controller = new AbortController();
    const timer = setTimeout(() => api.players(1, term.trim(), controller.signal).then(({ data }) => setFound(data.slice(0, 8))).catch(() => {}), 250);
    return () => { clearTimeout(timer); controller.abort(); };
  }, [term]);
  const name = line.printed;
  void token;
  return <Sheet title={`“${name}” · slot ${row.slot ?? "?"}`} onClose={onClose}>
    {line.reason && <p className="ik-note">{line.reason}</p>}
    <div className="ik-choices is-column">
      {line.candidates.map((c) => <button type="button" key={c.id} disabled={busy} onClick={() => onOp({ op: "link", name, player_id: c.id })}>It’s {c.ign}</button>)}
      <button type="button" disabled={busy} onClick={() => onOp({ op: "create", name })}>New player</button>
      <button type="button" disabled={busy} onClick={() => onOp({ op: "skip", name })}>Leave without a profile</button></div>
    <label className="ik-field">Someone else<input value={term} onChange={(e) => setTerm(e.target.value)} placeholder="Search players" /></label>
    <ul className="ik-pick">{found.map((p) => <li key={p.id}><button type="button" disabled={busy} onClick={() => onOp({ op: "link", name, player_id: p.id })}><strong>{p.current_ign}</strong></button></li>)}</ul>
  </Sheet>;
}

function Proof({ token, draft }: { token: string; draft: IntakeDraft }) {
  const [urls, setUrls] = useState<Record<string, string>>({});
  const created = useRef<string[]>([]);
  useEffect(() => {
    const controller = new AbortController();
    draft.files.slice(0, 12).forEach((file) => api.intakeFile(token, draft.id, file.id, controller.signal).then((blob) => { const url = URL.createObjectURL(blob); created.current.push(url); if (!controller.signal.aborted) setUrls((old) => ({ ...old, [file.id]: url })); }).catch(() => {}));
    return () => { controller.abort(); created.current.forEach((u) => URL.revokeObjectURL(u)); };
  }, [token, draft.id, draft.files]);
  const list = useMemo(() => draft.files.slice(0, 12), [draft.files]);
  return <div className="ik-proof">{list.map((f) => urls[f.id] ? <img key={f.id} src={urls[f.id]} alt={f.name} /> : <p key={f.id} className="ik-note">Loading {f.name}…</p>)}{draft.files.length > 12 && <p className="ik-note">+{draft.files.length - 12} more not shown.</p>}</div>;
}

function MemorySheet({ token, eventId, onClose }: { token: string; eventId: string; onClose: () => void }) {
  const [memory, setMemory] = useState<IntakeMemory | null>(null);
  const [error, setError] = useState("");
  useEffect(() => { const c = new AbortController(); api.intakeMemory(token, eventId, c.signal).then(({ data }) => setMemory(data)).catch((e) => { if (!c.signal.aborted) setError(explain(e)); }); return () => c.abort(); }, [token, eventId]);
  const wrongSlot = memory?.rules.find((r) => r.kind === "wrong_slot_zero")?.active ?? false;
  async function toggle() { try { await api.intakeRule(token, eventId, "wrong_slot_zero", !wrongSlot); setMemory((m) => m && { ...m, rules: [{ kind: "wrong_slot_zero", active: !wrongSlot }] }); } catch (e) { setError(explain(e)); } }
  async function forget(id: string) { try { await api.intakeForget(token, eventId, id); setMemory((m) => m && { ...m, aliases: m.aliases.filter((a) => a.id !== id) }); } catch (e) { setError(explain(e)); } }
  return <Sheet title="What I remember" onClose={onClose}>
    {error && <p className="ik-banner is-error" role="alert">{error}</p>}
    {!memory ? <p className="ik-note">Loading…</p> : <>
      <label className="ik-check"><input type="checkbox" checked={wrongSlot} onChange={() => void toggle()} /> A squad playing out of its slot scores 0 points</label>
      <h3>Names I know ({memory.aliases.length})</h3>
      {memory.aliases.length === 0 ? <p className="ik-note">Nothing yet. Every answer you give becomes a remembered name.</p> :
        <ul className="ik-memory">{memory.aliases.map((a) => <li key={a.id}><span><strong>{a.alias}</strong> → {a.player ?? "?"}</span><button type="button" onClick={() => void forget(a.id)} aria-label={`Forget ${a.alias}`}>Forget</button></li>)}</ul>}
    </>}
  </Sheet>;
}
