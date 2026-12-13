import { useCallback, useEffect, useRef, useState } from "react";
import { api, ApiError } from "./api/client";
import type { ChatCard, ChatMessage, ChatSummary } from "./chatTypes";
import { Shell, SignIn, type Session } from "./CompetitionManager";
import { clearStoredToken, getStoredToken } from "./authStorage";
import { disableAdminPush } from "./AdminAlerts";
import "./assistant-chat.css";

const explain = (error: unknown) => error instanceof ApiError ? error.message : "Something went wrong. Try again.";
const params = () => new URLSearchParams(location.search);
const SUGGESTIONS = [
  "A player's kills don't add up. Trace where they went.",
  "Show me Alpha Four team 3 and where they placed in every game",
  "Who leads the standings right now?",
  "Which games are missing player kills?",
];

function Inline({ text }: { text: string }) {
  return <>{text.split(/(\*\*[^*]+\*\*|`[^`]+`)/g).map((part, i) => part.startsWith("**") && part.endsWith("**") && part.length > 4 ? <strong key={i}>{part.slice(2, -2)}</strong>
    : part.startsWith("`") && part.endsWith("`") && part.length > 2 ? <code key={i}>{part.slice(1, -1)}</code> : <span key={i}>{part}</span>)}</>;
}
function Prose({ text }: { text: string }) {
  const blocks: { list: boolean; lines: string[] }[] = [];
  for (const raw of text.split("\n")) {
    const line = raw.trimEnd();
    if (!line.trim()) { blocks.push({ list: false, lines: [] }); continue; }
    const item = /^\s*[-*•]\s+(.*)$/.exec(line) ?? /^\s*\d+[.)]\s+(.*)$/.exec(line);
    const last = blocks[blocks.length - 1];
    if (item) { if (last?.list) last.lines.push(item[1]); else blocks.push({ list: true, lines: [item[1]] }); }
    else if (last && !last.list && last.lines.length) last.lines.push(line);
    else blocks.push({ list: false, lines: [line] });
  }
  return <>{blocks.filter((b) => b.lines.length).map((b, i) => b.list ? <ul key={i}>{b.lines.map((l, j) => <li key={j}><Inline text={l} /></li>)}</ul>
    : <p key={i}>{b.lines.map((l, j) => <span key={j}>{j > 0 && <br />}<Inline text={l} /></span>)}</p>)}</>;
}

function Typed({ text, animate }: { text: string; animate: boolean }) {
  const [shown, setShown] = useState(animate ? 0 : text.length);
  useEffect(() => {
    if (!animate || window.matchMedia("(prefers-reduced-motion: reduce)").matches) { setShown(text.length); return; }
    setShown(0);
    const timer = setInterval(() => setShown((n) => { if (n >= text.length) { clearInterval(timer); return n; } return Math.min(text.length, n + Math.max(2, Math.ceil(text.length / 120))); }), 16);
    return () => clearInterval(timer);
  }, [text, animate]);
  return <Prose text={text.slice(0, shown)} />;
}

function Card({ card, onConfirm }: { card: ChatCard; onConfirm: (id: string) => Promise<void> }) {
  const [busy, setBusy] = useState(false);
  if (card.type === "table") return <section className="gc-card"><h3>{card.title}</h3>
    <div className="gc-scroll"><table><thead><tr>{card.columns.map((c) => <th key={c}>{c}</th>)}</tr></thead><tbody>{card.rows.map((r, i) => <tr key={i}>{r.map((v, j) => <td key={j}>{v}</td>)}</tr>)}</tbody></table></div>
    {card.notes.length > 0 && <ul className="gc-notes">{card.notes.map((n, i) => <li key={i}>{n}</li>)}</ul>}</section>;
  const done = card.status === "done";
  return <section className={`gc-card gc-action${done ? " is-done" : ""}`}><h3>{done ? "✓ Done" : card.kind === "merge_players" ? "Merge profiles" : "Remember this name"}</h3>
    <p>{card.summary}</p>
    <p className="gc-params">{card.kind === "merge_players" ? <><b>{card.params.source}</b> → <b>{card.params.target}</b></> : <>“<b>{card.params.alias}</b>” → <b>{card.params.player}</b></>}</p>
    {done ? <p className="gc-result">{card.result}</p> : <button type="button" disabled={busy} onClick={async () => { setBusy(true); try { await onConfirm(card.id); } finally { setBusy(false); } }}>{busy ? "Working…" : "Confirm"}</button>}</section>;
}

function Chat({ token }: { token: string }) {
  const [chatId, setChatId] = useState<string | null>(() => params().get("chat"));
  const [eventId] = useState<string | null>(() => params().get("event") ?? localStorage.getItem("assistant-last-event"));
  const [messages, setMessages] = useState<ChatMessage[]>([]);
  const [text, setText] = useState("");
  const [live, setLive] = useState<{ steps: string[]; cards: ChatCard[] } | null>(null);
  const [error, setError] = useState("");
  const [history, setHistory] = useState<ChatSummary[] | null>(null);
  const [drawer, setDrawer] = useState(false);
  const [fresh, setFresh] = useState(-1);
  const endRef = useRef<HTMLDivElement>(null);
  const inputRef = useRef<HTMLTextAreaElement>(null);
  const abort = useRef<AbortController | null>(null);
  const created = useRef<string | null>(null);

  useEffect(() => {
    if (!chatId || created.current === chatId) return;
    const c = new AbortController();
    api.chat(token, chatId, c.signal).then(({ data }) => setMessages(data.messages ?? [])).catch((e) => { if (!c.signal.aborted) { setError(explain(e)); if (e instanceof ApiError && e.status === 404) setChatId(null); } });
    return () => c.abort();
  }, [token, chatId]);
  useEffect(() => { endRef.current?.scrollIntoView({ behavior: "smooth", block: "end" }); }, [messages, live]);
  useEffect(() => {
    const el = inputRef.current; if (!el) return;
    el.style.height = "auto"; el.style.height = `${Math.min(el.scrollHeight, 160)}px`;
  }, [text]);

  const loadHistory = useCallback(async () => { try { setHistory((await api.chats(token)).data); } catch (e) { setError(explain(e)); } }, [token]);

  async function send(question: string) {
    const body = question.trim();
    if (!body || live) return;
    setText(""); setError("");
    setMessages((m) => [...m, { role: "user", text: body }]);
    setLive({ steps: [], cards: [] });
    const controller = new AbortController(); abort.current = controller;
    try {
      let id = chatId;
      if (!id) {
        id = (await api.chatCreate(token, eventId)).data.id; created.current = id; setChatId(id);
        history_replace(id);
      }
      await api.chatSend(token, id, body, eventId, (event) => {
        if (event.type === "step") setLive((l) => l && { ...l, steps: [...l.steps, event.label] });
        else if (event.type === "card") setLive((l) => l && { ...l, cards: [...l.cards, event.card] });
        else if (event.type === "answer") { setMessages((m) => { setFresh(m.length); return [...m, { role: "assistant", text: event.text, cards: event.cards, steps: [] }]; }); setLive(null); }
        else if (event.type === "error") { setError(event.message); setLive(null); }
      }, controller.signal);
    } catch (e) { if (!controller.signal.aborted) setError(explain(e)); }
    finally { setLive(null); }
  }
  function history_replace(id: string) { const q = new URLSearchParams(location.search); q.set("chat", id); window.history.replaceState(null, "", `/manage/assistant?${q}`); }
  async function confirm(index: number, actionId: string) {
    if (!chatId) return;
    try {
      const { data } = await api.chatConfirm(token, chatId, actionId);
      setMessages((all) => all.map((m, i) => i !== index ? m : { ...m, cards: m.cards?.map((c) => c.type === "action" && c.id === actionId ? data : c) }));
    } catch (e) { setError(explain(e)); }
  }
  function newChat() { abort.current?.abort(); setChatId(null); setMessages([]); setLive(null); setError(""); setDrawer(false); window.history.replaceState(null, "", "/manage/assistant"); }
  async function openChat(id: string) { setDrawer(false); setMessages([]); setChatId(id); history_replace(id); }
  async function removeChat(id: string) { try { await api.chatDelete(token, id); setHistory((h) => h?.filter((c) => c.id !== id) ?? null); if (id === chatId) newChat(); } catch (e) { setError(explain(e)); } }

  const empty = messages.length === 0 && !live;
  return <div className="gc-page">
    <header className="gc-top">
      <button type="button" className="gc-icon" aria-label="Chats" onClick={() => { setDrawer(true); void loadHistory(); }}>☰</button>
      <strong>Assistant</strong>
      <nav><a href="/manage/assistant/results">Add results</a><a href="/manage/competitions" aria-label="Back to competitions">✕</a></nav>
    </header>
    <main className="gc-scrollarea">
      {empty ? <div className="gc-hello"><h1><span>Hello,</span> what shall we look into?</h1>
        <p>Ask about any player, team or game. I search the records, trace where numbers come from, and can fix duplicates when you confirm.</p>
        <div className="gc-suggest">{SUGGESTIONS.map((s) => <button type="button" key={s} onClick={() => void send(s)}>{s}</button>)}</div></div>
        : <div className="gc-thread">
          {messages.map((m, i) => m.role === "user" ? <div key={i} className="gc-user"><p>{m.text}</p></div>
            : <div key={i} className="gc-bot"><span className="gc-spark" aria-hidden="true">✦</span><div>
              {m.cards?.map((c, j) => <Card key={j} card={c} onConfirm={(id) => confirm(i, id)} />)}
              <Typed text={m.text} animate={fresh === i} /></div></div>)}
          {live && <div className="gc-bot"><span className="gc-spark is-busy" aria-hidden="true">✦</span><div>
            <ul className="gc-steps">{live.steps.map((s, i) => <li key={i}>✓ {s}</li>)}<li className="gc-thinking">{live.steps.length ? "Putting it together" : "Looking into it"}<i /><i /><i /></li></ul>
            {live.cards.map((c, j) => <Card key={j} card={c} onConfirm={async () => {}} />)}</div></div>}
          <div ref={endRef} />
        </div>}
      {error && <p className="gc-error" role="alert">{error}<button type="button" onClick={() => setError("")} aria-label="Dismiss">×</button></p>}
    </main>
    <form className="gc-composer" onSubmit={(e) => { e.preventDefault(); void send(text); }}>
      <div><textarea ref={inputRef} rows={1} value={text} maxLength={1500} placeholder="Ask about a player, team or game" aria-label="Message the assistant"
        onChange={(e) => setText(e.target.value)} onKeyDown={(e) => { if (e.key === "Enter" && !e.shiftKey && !window.matchMedia("(pointer: coarse)").matches) { e.preventDefault(); void send(text); } }} />
        <button type="submit" disabled={!text.trim() || !!live} aria-label="Send">↑</button></div>
      <small>Answers come from your saved results. Check important changes.</small>
    </form>
    {drawer && <div className="gc-drawer-wrap" onClick={() => setDrawer(false)}><aside className="gc-drawer" onClick={(e) => e.stopPropagation()}>
      <button type="button" className="gc-new" onClick={newChat}>＋ New chat</button>
      <h2>Recent</h2>
      {history === null ? <p className="gc-muted">Loading…</p> : history.length === 0 ? <p className="gc-muted">Nothing yet.</p> :
        <ul>{history.map((c) => <li key={c.id} className={c.id === chatId ? "is-current" : ""}><button type="button" onClick={() => void openChat(c.id)}>{c.title}</button><button type="button" className="gc-del" aria-label="Delete chat" onClick={() => void removeChat(c.id)}>🗑</button></li>)}</ul>}
    </aside></div>}
  </div>;
}

export default function AssistantChat() {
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
      : <Chat token={session.token} />}
  </Shell>;
}
