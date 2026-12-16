import { useEffect, useMemo, useState } from "react";
import { api, ApiError } from "./api/client";
import { allPublicEvents } from "./api/events";
import type { EventSummary, PlayerRanking, PublicLobby, Standings } from "./api/types";
import { pageMetadata, usePageSeo } from "./seo";
import { SiteFooter, SiteHeader, SiteIcon, SiteTabs } from "./SiteChrome";
import "./home-evolved.css";

type Load<T> = { status: "loading" } | { status: "error"; message: string } | { status: "ready"; data: T };
const errorText = (error: unknown) => (error instanceof ApiError ? error.message : "Something went wrong. Please try again.");

function useLoad<T>(load: (signal: AbortSignal) => Promise<T>, key: string): [Load<T>, () => void] {
  const [state, setState] = useState<Load<T>>({ status: "loading" });
  const [attempt, setAttempt] = useState(0);
  useEffect(() => {
    const controller = new AbortController();
    setState({ status: "loading" });
    load(controller.signal)
      .then((data) => { if (!controller.signal.aborted) setState({ status: "ready", data }); })
      .catch((error) => { if (!controller.signal.aborted) setState({ status: "error", message: errorText(error) }); });
    return () => controller.abort();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [key, attempt]);
  return [state, () => setAttempt((n) => n + 1)];
}

function latestScored(events: EventSummary[]) {
  return [...events]
    .filter((event) => event.scored_match_count > 0)
    .sort((a, b) => (b.end_date ?? b.start_date ?? "").localeCompare(a.end_date ?? a.start_date ?? "") || b.id.localeCompare(a.id))[0];
}

function dayName(date: string) {
  return new Date(`${date}T12:00:00`).toLocaleDateString("en-GB", { weekday: "long", day: "numeric", month: "short" });
}

function clock(iso: string, timeZone: string, short = false) {
  const parts = new Intl.DateTimeFormat("en-GB", { hour: "numeric", minute: "2-digit", hour12: true, timeZone }).formatToParts(new Date(iso));
  const get = (type: string) => parts.find((p) => p.type === type)?.value ?? "";
  const minute = get("minute");
  return `${get("hour")}${short && minute === "00" ? "" : `:${minute}`} ${get("dayPeriod").toUpperCase()}`;
}

function untilText(ms: number) {
  if (ms <= 0) return "Locked";
  const minutes = Math.floor(ms / 60000);
  const days = Math.floor(minutes / 1440);
  if (days >= 1) return `${days}d ${Math.floor((minutes % 1440) / 60)}h`;
  return `${Math.floor(minutes / 60)}h ${String(minutes % 60).padStart(2, "0")}m`;
}

/** A short tag for a lobby tile: "Northern Elites Squad 2" → "NE2". */
function teamTag(name: string | null) {
  if (!name) return "—";
  const number = name.match(/(\d+)\s*$/)?.[1] ?? "";
  const words = name.replace(/squad\s*\d*\s*$/i, "").replace(/[^\p{L}\p{N}\s]/gu, " ").trim().split(/\s+/).filter(Boolean);
  const letters = words.length >= 2 ? words[0][0] + words[1][0] : (words[0] ?? "").slice(0, 2);
  return (letters.toUpperCase() + number).slice(0, 4) || name.slice(0, 3);
}

const STEPS = [
  ["Register your team", "One login can run several teams. Name them anything."],
  ["Pick a slot and your four", "Slots are first come, first served. Everyone else in your pool is a sub."],
  ["Play. We post it.", "Placement, kills and points go live after each game, read straight from the scoreboard."],
] as const;

function Retry({ text, retry }: { text: string; retry: () => void }) {
  return <p className="hx-empty">{text} <button type="button" onClick={retry}>Try again</button></p>;
}

function Hero({ lobby, now }: { lobby: Load<PublicLobby | null>; now: number }) {
  if (lobby.status === "loading") {
    return <section className="hx-hero is-loading" aria-busy="true"><div className="hx-pic" /><div className="hx-in"><h1>Loading tonight…</h1></div></section>;
  }
  if (lobby.status === "error" || !lobby.data) {
    return (
      <section className="hx-hero">
        <div className="hx-pic" />
        <div className="hx-in">
          <small>Arewa CODM · Battle Royale</small>
          <h1>Weekend scrims.<br /><span>Northern pride.</span></h1>
          <p>The next scrim day hasn't been posted yet. Results and standings are below.</p>
          <a className="hx-cta" href="/competitions">See all competitions <SiteIcon name="arrow" size={18} stroke={2.6} /></a>
        </div>
      </section>
    );
  }
  const l = lobby.data;
  const left = new Date(l.closes_at).getTime() - now;
  const open = l.open && left > 0;
  const taken = new Set(l.slots.map((s) => s.slot));
  return (
    <section className="hx-hero" aria-labelledby="hx-title">
      <div className="hx-pic"><span>{l.day.is_today ? "Tonight" : "Next"} · {dayName(l.day.date)}</span></div>
      <div className="hx-in">
        <small>{l.event.title}</small>
        {open
          ? <h1 id="hx-title">Pick your slot<br />before <span>{clock(l.closes_at, l.day.timezone, true)}.</span></h1>
          : <h1 id="hx-title">Lobby's locked.<br /><span>Games from {clock(l.first_game_at, l.day.timezone, true)}.</span></h1>}
        <p>
          {open
            ? <>{l.games.length} games, {clock(l.first_game_at, l.day.timezone)} to {clock(l.games[l.games.length - 1]?.starts_at ?? l.first_game_at, l.day.timezone)}. Register your team, choose your four, and you're in the lobby.</>
            : <>{l.registered} teams are in. Results go live after each game.</>}
        </p>
        <div className="hx-facts">
          <div><b>{l.registered}/{l.capacity}</b><span>slots taken</span></div>
          <div><b>{open ? untilText(left) : clock(l.first_game_at, l.day.timezone, true)}</b><span>{open ? "until lock" : "first game"}</span></div>
          <div><b>{l.games.length}</b><span>{l.games.length === 1 ? "game" : "games"}</span></div>
        </div>
        <div className="hx-dots" aria-hidden="true">{Array.from({ length: l.capacity }, (_, i) => <i key={i} className={taken.has(i + 1) ? "t" : ""} />)}</div>
        {open
          ? <a className="hx-cta" href="/register">Register your team <SiteIcon name="arrow" size={18} stroke={2.6} /></a>
          : <a className="hx-cta" href={`/competitions/${encodeURIComponent(l.event.slug)}`}>Follow the games <SiteIcon name="arrow" size={18} stroke={2.6} /></a>}
      </div>
    </section>
  );
}

function Head({ kicker, title, link }: { kicker: string; title: string; link?: { href: string; label: string } }) {
  return (
    <div className="hx-head">
      <div><small>{kicker}</small><h2>{title}<span>.</span></h2></div>
      {link && <a href={link.href}>{link.label} →</a>}
    </div>
  );
}

export default function LiveHome() {
  usePageSeo({
    ...pageMetadata.home,
    schema: {
      "@context": "https://schema.org",
      "@type": "WebPage",
      "@id": "https://arewavanta.com/#webpage",
      url: "https://arewavanta.com/",
      name: pageMetadata.home.title,
      description: pageMetadata.home.description,
      inLanguage: "en-NG",
      about: { "@id": "https://arewavanta.com/#organization" },
    },
  });
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => {
    const timer = window.setInterval(() => setNow(Date.now()), 30000);
    return () => window.clearInterval(timer);
  }, []);
  const [lobby, retryLobby] = useLoad((signal) => api.lobby(signal).then((r) => r.data), "lobby");
  const [events, retryEvents] = useLoad((signal) => allPublicEvents(signal), "events");
  const latest = useMemo(() => (events.status === "ready" ? latestScored(events.data) : undefined), [events]);
  const [standings, retryStandings] = useLoad<Standings | null>(
    (signal) => !latest ? Promise.resolve(null) : (latest.series_id ? api.seriesStandings(latest.series_id, signal) : api.eventStandings(latest.slug, signal)).then((r) => r.data),
    latest ? `${latest.slug}:${latest.series_id ?? ""}` : "none",
  );
  const [players, retryPlayers] = useLoad<PlayerRanking[]>((signal) => api.playerRankings(1, signal).then((r) => r.data), "players");
  const rows = standings.status === "ready" && standings.data ? standings.data.standings.filter((r) => r.matches_played > 0).slice(0, 5) : [];
  const tableHref = latest?.series_id ? `/leaderboard?series=${encodeURIComponent(latest.series_id)}` : "/leaderboard";
  const l = lobby.status === "ready" ? lobby.data : null;
  const open = !!l && l.open && new Date(l.closes_at).getTime() > now;
  const bySlot = new Map((l?.slots ?? []).map((s) => [s.slot, s]));

  return (
    <div className="site-page hx" id="home">
      <a className="skip-link" href="#content">Skip to content</a>
      <SiteHeader />
      <main id="content" className="hx-main">
        <div className="hx-wrap"><Hero lobby={lobby} now={now} /></div>
        {lobby.status === "error" && <div className="hx-wrap"><Retry text="Couldn't load tonight's lobby." retry={retryLobby} /></div>}

        <div className="hx-grid">
          {l && l.games.length > 0 && (
            <section className="hx-sec" aria-label="Games">
              <Head kicker={l.day.is_today ? "Tonight" : dayName(l.day.date)} title="The games" link={{ href: `/competitions/${encodeURIComponent(l.event.slug)}`, label: "Schedule" }} />
              <div className="hx-card">
                {l.games.map((game, i) => (
                  <a key={game.id} className="hx-game" href={`/competitions/${encodeURIComponent(l.event.slug)}/games/${encodeURIComponent(game.id)}`}>
                    <span className={`hx-thumb hx-thumb-${i % 2}`}><b>G{game.index}</b></span>
                    <span><strong>{game.map}</strong><small>{game.has_results ? "Results are in" : i === 0 ? `Registration locks ${clock(l.closes_at, l.day.timezone)}` : `${game.map === l.games[i - 1].map ? "Same lobby" : "New map"} · follows G${l.games[i - 1].index}`}</small></span>
                    <span className="hx-time">{clock(game.starts_at, l.day.timezone)}{game.has_results ? " ✓" : ""}</span>
                  </a>
                ))}
              </div>
            </section>
          )}

          <section className="hx-sec" aria-label="Standings">
            <Head kicker="Season" title="Standings" link={{ href: tableHref, label: "Full table" }} />
            {standings.status === "error" ? <Retry text="Couldn't load the standings." retry={retryStandings} />
              : events.status === "error" ? <Retry text="Couldn't load the standings." retry={retryEvents} />
              : (
                <div className="hx-card">
                  {rows.length === 0 && <p className="hx-empty">{standings.status === "loading" || events.status === "loading" ? "Loading standings…" : "No results yet."}</p>}
                  {rows.map((row) => (
                    <a key={row.squad.id} className="hx-row" href={`/teams/${encodeURIComponent(row.squad.slug)}`}>
                      <span className="hx-rank">{row.rank}</span>
                      <span><strong>{row.squad.name}</strong><small>{row.wins} {row.wins === 1 ? "win" : "wins"} · {row.total_kills} kills · {row.matches_played} games</small></span>
                      <span className="hx-pts">{Math.round(Number(row.total_points))}</span>
                    </a>
                  ))}
                </div>
              )}
          </section>

          <section className="hx-sec" aria-label="Top fraggers">
            <Head kicker="Most kills" title="Top fraggers" link={{ href: "/leaderboard?type=players", label: "All players" }} />
            {players.status === "error" ? <Retry text="Couldn't load the players." retry={retryPlayers} /> : (
              <div className="hx-frags">
                {(players.status === "ready" ? players.data.slice(0, 3) : []).map((p) => (
                  <a key={p.id} className="hx-frag" href={`/players/${encodeURIComponent(p.id)}`}>
                    <span className="hx-av">{p.ign.slice(0, 2).toUpperCase()}<i>{p.rank}</i></span>
                    <strong>{p.ign}</strong>
                    <b>{p.total_kills}</b>
                    <small>kills · {p.appearances} games</small>
                  </a>
                ))}
                {players.status === "loading" && <p className="hx-empty">Loading players…</p>}
              </div>
            )}
          </section>

          {l && (
            <section className="hx-sec" aria-label="Lobby">
              <Head kicker={dayName(l.day.date)} title={l.day.is_today ? "Tonight's lobby" : "The lobby"} link={open ? { href: "/register", label: "Pick a slot" } : undefined} />
              <div className="hx-card">
                <div className="hx-lobby">
                  {Array.from({ length: l.capacity }, (_, i) => {
                    const s = bySlot.get(i + 1);
                    return s ? (
                      <a key={i} className="hx-slot t" href={s.team_slug ? `/teams/${encodeURIComponent(s.team_slug)}` : undefined} title={s.team ?? undefined}><small>{i + 1}</small><b>{teamTag(s.team)}</b></a>
                    ) : (
                      <span key={i} className="hx-slot">{i + 1}</span>
                    );
                  })}
                </div>
                <p className="hx-note">{l.capacity - l.registered} slots open · first come, first served · clears every Sunday night</p>
              </div>
            </section>
          )}

          <section className="hx-sec" aria-label="How it works">
            <Head kicker="New here?" title="How it works" />
            <div className="hx-steps">
              {STEPS.map(([title, text], i) => (
                <div key={title} className="hx-step"><i>{i + 1}</i><div><strong>{title}</strong><p>{i === 1 && l ? `${text} Locks ${clock(l.closes_at, l.day.timezone)}.` : text}</p></div></div>
              ))}
            </div>
          </section>
        </div>
      </main>
      <SiteFooter />
      <SiteTabs />
    </div>
  );
}
