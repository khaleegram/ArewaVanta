import { useCallback, useEffect, useState } from "react";
import { api, ApiError } from "./api/client";
import type { AnalyticsDashboard as AnalyticsData } from "./api/types";
import { canViewAnalytics, Shell, type Session } from "./CompetitionManager";
import { clearStoredToken, getStoredToken } from "./authStorage";
import { disableAdminPush } from "./AdminAlerts";
import "./analytics.css";

const RANGES = [7, 14, 30, 90] as const;
const number = (value: number) => new Intl.NumberFormat("en-GB").format(value);
const errorText = (error: unknown) => error instanceof ApiError ? error.message : "Something went wrong. Please try again.";
const viewTime = (iso: string | null) => iso
  ? new Date(iso).toLocaleString("en-GB", { day: "numeric", month: "short", hour: "numeric", minute: "2-digit" })
  : "—";
const dateOnly = (iso: string | null) => iso
  ? new Date(iso).toLocaleDateString("en-GB", { day: "numeric", month: "short", year: "numeric" })
  : "—";
const roleLabel = (role: string) => ({
  super_admin: "Super admin",
  platform_admin: "Platform admin",
  organizer: "Organizer",
  clan_captain: "Clan captain",
}[role] ?? role.replaceAll("_", " "));
const deviceLabel = (device: string) => device.charAt(0).toUpperCase() + device.slice(1);

function TrafficChart({ days }: { days: AnalyticsData["daily"] }) {
  const width = 720, height = 220, padX = 22, padTop = 18, padBottom = 34;
  const innerW = width - padX * 2, innerH = height - padTop - padBottom;
  const max = Math.max(1, ...days.map((day) => day.views));
  const x = (index: number) => days.length <= 1 ? padX + innerW / 2 : padX + (index / (days.length - 1)) * innerW;
  const y = (value: number) => padTop + innerH - (value / max) * innerH;
  const viewPoints = days.map((day, index) => `${x(index)},${y(day.views)}`).join(" ");
  const visitorPoints = days.map((day, index) => `${x(index)},${y(day.visitors)}`).join(" ");
  const area = `${padX},${padTop + innerH} ${viewPoints} ${x(days.length - 1)},${padTop + innerH}`;
  const labels = new Set([0, Math.floor((days.length - 1) / 2), days.length - 1]);

  return <div className="an-chart-wrap">
    <svg className="an-chart-svg" viewBox={`0 0 ${width} ${height}`} role="img" aria-label="Daily page views and unique visitors">
      <defs>
        <linearGradient id="an-view-fill" x1="0" y1="0" x2="0" y2="1">
          <stop offset="0%" stopColor="#1e5941" stopOpacity=".28" />
          <stop offset="100%" stopColor="#1e5941" stopOpacity="0" />
        </linearGradient>
      </defs>
      {[0, 0.25, 0.5, 0.75, 1].map((fraction) => <line key={fraction} x1={padX} x2={width - padX} y1={padTop + innerH * fraction} y2={padTop + innerH * fraction} stroke="#e2e9de" strokeWidth="1" strokeDasharray="3 5" />)}
      <polygon points={area} fill="url(#an-view-fill)" />
      <polyline points={viewPoints} fill="none" stroke="#1e5941" strokeWidth="2.6" strokeLinejoin="round" strokeLinecap="round" />
      <polyline points={visitorPoints} fill="none" stroke="#d95f43" strokeWidth="2" strokeLinejoin="round" strokeLinecap="round" strokeDasharray="5 5" />
      {days.length <= 31 && days.map((day, index) => <circle key={day.date} cx={x(index)} cy={y(day.views)} r="3" fill="#fffefa" stroke="#1e5941" strokeWidth="2"><title>{`${day.label}: ${number(day.views)} views · ${number(day.visitors)} visitors`}</title></circle>)}
      {days.map((day, index) => labels.has(index) ? <text key={`label-${day.date}`} x={x(index)} y={height - 8} textAnchor={index === 0 ? "start" : index === days.length - 1 ? "end" : "middle"} fontSize="10.5" fill="#6a796f" fontWeight="650">{day.label}</text> : null)}
    </svg>
    <div className="an-chart-legend"><span><i className="an-dot is-views" />Page views</span><span><i className="an-dot is-visitors" />Unique visitors</span></div>
  </div>;
}

function RankList({ items, empty = "No data recorded in this range yet." }: { items: { name: string; views: number }[]; empty?: string }) {
  if (items.length === 0) return <p className="an-empty">{empty}</p>;
  const max = Math.max(1, ...items.map((item) => item.views));
  return <ul className="an-rank-list">{items.map((item) => <li key={item.name}>
    <div><span>{item.name}</span><b>{number(item.views)}</b></div>
    <i><em style={{ width: `${Math.max(4, (item.views / max) * 100)}%` }} /></i>
  </li>)}</ul>;
}

function AnalyticsDesk({ token }: { token: string }) {
  const [days, setDays] = useState<number>(30);
  const [data, setData] = useState<AnalyticsData | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [refresh, setRefresh] = useState(0);

  const load = useCallback((signal?: AbortSignal) => {
    return api.analytics(token, days, signal)
      .then(({ data: next }) => { setData(next); setError(""); })
      .catch((caught) => { if (!signal?.aborted) setError(errorText(caught)); });
  }, [token, days]);

  useEffect(() => {
    const controller = new AbortController();
    setLoading(true);
    void load(controller.signal).finally(() => { if (!controller.signal.aborted) setLoading(false); });
    return () => controller.abort();
  }, [load, refresh]);

  const overview = data?.overview;
  const platform = data?.platform;
  const maxSource = Math.max(1, ...(data?.sources.map((source) => source.views) ?? [1]));

  return <div className="an-page">
    <header className="an-head">
      <div>
        <span className="an-kicker">SUPER ADMIN · LIVE INTELLIGENCE</span>
        <h1>Analytics<span>.</span></h1>
        <p>Site views, audience, registrations and platform totals in one live desk.</p>
      </div>
      <div className="an-head-tools">
        <div className="an-range" role="group" aria-label="Date range">
          {RANGES.map((range) => <button key={range} type="button" aria-pressed={days === range} onClick={() => setDays(range)}>{range}d</button>)}
        </div>
        <button type="button" className="an-refresh" disabled={loading} onClick={() => setRefresh((value) => value + 1)}>{loading ? "Updating…" : "Refresh"}</button>
      </div>
    </header>

    {error && <p className="manage-error" role="alert">{error}</p>}
    {loading && !data && <p className="manage-notice" role="status">Loading analytics…</p>}

    {data && overview && platform && <>
      <section className="an-top-grid" aria-label="Traffic overview">
        <article className="an-card an-traffic-card">
          <div className="an-traffic-head">
            <div>
              <span className="an-card-label">TOTAL SITE VIEWS</span>
              <strong>{number(overview.views_total)}</strong>
              <p>{number(overview.visitors_total)} unique visitors all-time</p>
            </div>
            <span className="an-live"><i />{number(overview.visitors_online)} online now</span>
          </div>
          <div className="an-period-grid">
            <div><span>Today</span><b>{number(overview.views_today)}</b><small>{number(overview.visitors_today)} visitors</small></div>
            <div><span>Last 7 days</span><b>{number(overview.views_7d)}</b><small>{number(overview.visitors_7d)} visitors</small></div>
            <div><span>Last 30 days</span><b>{number(overview.views_30d)}</b><small>{number(overview.visitors_30d)} visitors</small></div>
            <div><span>Selected {days}d</span><b>{number(overview.views_range)}</b><small>{number(overview.visitors_range)} visitors</small></div>
          </div>
        </article>
        <div className="an-kpi-stack">
          <article className="an-card an-kpi"><span className="an-card-label">ACCOUNTS</span><strong>{number(platform.users_total)}</strong><small>+{number(platform.users_new_7d)} this week · +{number(platform.users_new_30d)} this month</small></article>
          <article className="an-card an-kpi"><span className="an-card-label">TEAMS</span><strong>{number(platform.squads_active)}</strong><small>{number(platform.squads_total)} teams total</small></article>
          <article className="an-card an-kpi"><span className="an-card-label">PLAYERS</span><strong>{number(platform.players_active)}</strong><small>{number(platform.players_total)} players total</small></article>
          <article className="an-card an-kpi"><span className="an-card-label">COMPETITIONS</span><strong>{number(platform.events_total)}</strong><small>{number(platform.events_upcoming)} upcoming</small></article>
        </div>
      </section>

      <section className="an-card an-chart-card" aria-labelledby="an-traffic-title">
        <header className="an-card-head"><div><span className="an-kicker">TRAFFIC</span><h2 id="an-traffic-title">Page views over time</h2></div><small>Last {days} days · {number(overview.views_range)} views</small></header>
        <TrafficChart days={data.daily} />
      </section>

      <div className="an-two-col">
        <section className="an-card" aria-labelledby="an-pages-title">
          <header className="an-card-head"><div><span className="an-kicker">CONTENT</span><h2 id="an-pages-title">Top pages</h2></div><small>Last {days} days</small></header>
          {data.top_pages.length === 0 ? <p className="an-empty">No page views recorded in this range yet.</p> : <div className="an-table-wrap"><table className="an-table">
            <thead><tr><th>Page</th><th>Views</th><th>Visitors</th></tr></thead>
            <tbody>{data.top_pages.map((page) => <tr key={page.path}><td><a href={page.path}>{page.path}</a></td><td>{number(page.views)}</td><td>{number(page.visitors)}</td></tr>)}</tbody>
          </table></div>}
        </section>
        <section className="an-card" aria-labelledby="an-sources-title">
          <header className="an-card-head"><div><span className="an-kicker">ACQUISITION</span><h2 id="an-sources-title">Traffic sources</h2></div><small>Last {days} days</small></header>
          {data.sources.length === 0 ? <p className="an-empty">No traffic sources recorded yet.</p> : <ul className="an-source-list">
            {data.sources.map((source) => <li key={source.source}><div><span>{source.source}</span><b>{number(source.views)}</b></div><i><em style={{ width: `${Math.max(4, (source.views / maxSource) * 100)}%` }} /></i></li>)}
          </ul>}
        </section>
      </div>

      <div className="an-three-col">
        <section className="an-card"><header className="an-card-head"><div><span className="an-kicker">DEVICES</span><h2>Audience devices</h2></div></header><RankList items={data.devices.map((item) => ({ name: deviceLabel(item.device), views: item.views }))} /></section>
        <section className="an-card"><header className="an-card-head"><div><span className="an-kicker">BROWSERS</span><h2>Browsers</h2></div></header><RankList items={data.browsers.map((item) => ({ name: item.browser, views: item.views }))} /></section>
        <section className="an-card"><header className="an-card-head"><div><span className="an-kicker">SYSTEMS</span><h2>Operating systems</h2></div></header><RankList items={data.operating_systems.map((item) => ({ name: item.os, views: item.views }))} /></section>
      </div>

      <div className="an-two-col">
        <section className="an-card" aria-labelledby="an-platform-title">
          <header className="an-card-head"><div><span className="an-kicker">PLATFORM</span><h2 id="an-platform-title">Everything at a glance</h2></div></header>
          <dl className="an-facts">
            <div><dt>Super &amp; platform admins</dt><dd>{number(platform.admins_total)}</dd></div>
            <div><dt>Organizers</dt><dd>{number(platform.organizers_total)}</dd></div>
            <div><dt>Clans</dt><dd>{number(platform.clans_total)}</dd></div>
            <div><dt>Teams</dt><dd>{number(platform.squads_total)}</dd></div>
            <div><dt>Players</dt><dd>{number(platform.players_total)}</dd></div>
            <div><dt>Competitions</dt><dd>{number(platform.events_total)}</dd></div>
            <div><dt>Daily registrations</dt><dd>{number(platform.registrations_total)}</dd></div>
            <div><dt>Day room codes</dt><dd>{number(platform.rooms_total)}</dd></div>
          </dl>
        </section>
        <section className="an-card" aria-labelledby="an-countries-title">
          <header className="an-card-head"><div><span className="an-kicker">GEOGRAPHY</span><h2 id="an-countries-title">Countries</h2></div></header>
          <RankList items={data.countries.map((item) => ({ name: item.country, views: item.views }))} empty="Country data appears when the network shares a country header." />
        </section>
      </div>

      <section className="an-card" aria-labelledby="an-recent-views-title">
        <header className="an-card-head"><div><span className="an-kicker">LIVE FEED</span><h2 id="an-recent-views-title">Recent site views</h2></div><small>Latest 25 views</small></header>
        {data.recent_views.length === 0 ? <p className="an-empty">No site views have been recorded yet. Visit the public site to start collecting traffic.</p> : <div className="an-table-wrap"><table className="an-table an-views-table">
          <thead><tr><th>When</th><th>Page</th><th>Visitor</th><th>Device</th><th>Source</th></tr></thead>
          <tbody>{data.recent_views.map((view) => <tr key={view.id}>
            <td>{viewTime(view.viewed_at)}</td>
            <td><a href={view.path}>{view.path}</a></td>
            <td>{view.user ?? `Visitor ${view.visitor_id.slice(0, 8)}`}</td>
            <td>{deviceLabel(view.device)}{view.browser ? ` · ${view.browser}` : ""}{view.os ? ` · ${view.os}` : ""}</td>
            <td>{view.source}</td>
          </tr>)}</tbody>
        </table></div>}
      </section>

      <div className="an-two-col">
        <section className="an-card" aria-labelledby="an-users-title">
          <header className="an-card-head"><div><span className="an-kicker">ACCOUNTS</span><h2 id="an-users-title">Newest accounts</h2></div></header>
          {data.recent_users.length === 0 ? <p className="an-empty">No accounts yet.</p> : <ul className="an-people-list">
            {data.recent_users.map((user) => <li key={user.id}>
              <span className="an-avatar" aria-hidden="true">{user.name.trim().split(/\s+/).slice(0, 2).map((part) => part[0]).join("").toUpperCase() || "?"}</span>
              <div><strong>{user.name}</strong><small>{user.email} · {dateOnly(user.created_at)}</small></div>
              <span className="an-role-tags">{user.roles.length > 0 ? user.roles.slice(0, 2).map((role) => <em key={role}>{roleLabel(role)}</em>) : <em>Player</em>}</span>
            </li>)}
          </ul>}
        </section>
        <section className="an-card" aria-labelledby="an-activity-title">
          <header className="an-card-head"><div><span className="an-kicker">AUDIT</span><h2 id="an-activity-title">Recent admin activity</h2></div></header>
          {data.recent_activity.length === 0 ? <p className="an-empty">No admin activity recorded yet.</p> : <ul className="an-activity-list">
            {data.recent_activity.map((item) => <li key={item.id}>
              <i aria-hidden="true" />
              <div><strong>{item.actor ?? "System"} · {item.action.replace(/[._]/g, " ")}</strong><small>{item.entity_type ? `${item.entity_type}${item.entity_id ? ` · ${item.entity_id}` : ""}` : "platform"} · {viewTime(item.occurred_at)}</small></div>
            </li>)}
          </ul>}
        </section>
      </div>
      <p className="an-foot">Last updated {viewTime(data.generated_at)} · {data.timezone} · Range: last {data.range_days} days</p>
    </>}
  </div>;
}

export default function AnalyticsDashboard() {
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
          setError(errorText(caught));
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

  return <Shell session={session} onLogout={() => void logout()} section="analytics">
    {checking || !session
      ? <p className="manage-notice" role="status">{error || (checking ? "Checking your session…" : "Redirecting to sign in…")}</p>
      : !canViewAnalytics(session.user)
        ? <div className="an-denied"><span className="an-kicker">RESTRICTED</span><h1>Super admin only<span>.</span></h1><p>This analytics desk is available to super administrators.</p><a className="manage-secondary" href="/manage/competitions">Back to competitions</a></div>
        : <AnalyticsDesk token={session.token} />}
  </Shell>;
}
