import React from "react";
import ReactDOM from "react-dom/client";
import LiveHome from "./LiveHome";
import Rules from "./Rules";
import LiveLeaderboard from "./LiveLeaderboard";
import CompetitionManager from "./CompetitionManager";
import DirectoryManager from "./DirectoryManager";
import OrganizerManager from "./OrganizerManager";
import ClanMonthlyReport from "./ClanMonthlyReport";
import CompetitionCheckIn from "./CompetitionCheckIn";
import NotifyBanner from "./NotifyBanner";
import { AppUpdateNotice, startAppUpdates } from "./AppUpdates";
import { trackPageView } from "./analytics";
import ResultManager from "./ResultManager";
import CaptainInvite from "./CaptainInvite";
import CompetitionOrganizerInvite from "./CompetitionOrganizerInvite";
import { CreateAccountPage, SignInPage } from "./AccountFlow";
import TeamManager from "./TeamManager";
import {
  ForgotPasswordPage,
  ResetPasswordPage,
} from "./PasswordRecovery";
import {
  CompetitionListing,
  CompetitionDetail,
  MatchPage,
} from "./PublicCompetitions";
import {
  TeamListing,
  SquadPage,
  PlayerListing,
  PlayerPage,
} from "./PublicPeople";
import "./styles.css";
import "./home.css";
import "./live-home.css";
import "./light-theme.css";
import "./competition-overview.css";
import "./home-studio.css";
import "./public-detail.css";
import "./competition-listing.css";
import "./public-match.css";
import "./rankings-page.css";
import "./public-people-pages.css";
import "./inner-evolved.css";
import { applyPageSeo } from "./seo";
import "./workspace-theme.css";

const root = ReactDOM.createRoot(document.getElementById("root")!);
const IntakeWorkspace = React.lazy(() => import("./IntakeWorkspace"));
const AssistantChat = React.lazy(() => import("./AssistantChat"));
const DayRegistration = React.lazy(() => import("./DayRegistration"));
const AnalyticsDashboard = React.lazy(() => import("./AnalyticsDashboard"));

function renderRoute() {
  const path = window.location.pathname.replace(/\/+$/, "") || "/";
  const shortLeaderboard = /^\/l\/[a-z0-9]{8}$/i.test(path);
  const eventMatch = path.match(/^\/competitions\/([^/]+)(?:\/games\/([^/]+))?$/);
  const personMatch = path.match(/^\/(teams|squads|players)\/([^/]+)$/);
  const managerResultsMatch = path.match(/^\/manage\/competitions\/([^/]+)\/results$/);
  const managerAssistantMatch = path.match(/^\/manage\/competitions\/([^/]+)\/assistant(?:\/[^/]+)?$/);
  const managerEntriesMatch = path.match(/^\/manage\/competitions\/([^/]+)\/entries$/);
  const managerCompetitionMatch = path.match(/^\/manage\/competitions\/([^/]+)$/);
  const checkInMatch = path.match(/^\/manage\/competitions\/([^/]+)\/check-in$/);
  const monthlyMatch = path.match(/^\/manage\/clans\/([^/]+)\/reports$/);
  let page: React.ReactNode;

  if (managerAssistantMatch || managerEntriesMatch) {
    window.location.replace(managerAssistantMatch ? "/manage/assistant" : "/manage/register");
    return null;
  }
  if (path === "/clans" || path.startsWith("/clans/")) {
    window.location.replace("/teams");
    return null;
  }
  if (path === "/rules") page = <Rules />;
  else if (path === "/leaderboard" || shortLeaderboard) page = <LiveLeaderboard />;
  else if (checkInMatch) page = <CompetitionCheckIn eventId={decodeURIComponent(checkInMatch[1])} />;
  else if (monthlyMatch) page = <ClanMonthlyReport clanId={decodeURIComponent(monthlyMatch[1])} />;
  else if (path === "/manage/organizers") page = <OrganizerManager />;
  else if (path === "/manage/analytics") page = <React.Suspense fallback={<p role="status">Loading analytics…</p>}><AnalyticsDashboard /></React.Suspense>;
  else if (managerResultsMatch) page = <ResultManager eventId={decodeURIComponent(managerResultsMatch[1])} />;
  else if (path === "/manage/register" || path === "/register") page = <React.Suspense fallback={<p role="status">Loading registration…</p>}><DayRegistration /></React.Suspense>;
  else if (path === "/manage/assistant/results" || path === "/assistant/results") page = <React.Suspense fallback={<p role="status">Loading organizer assistant…</p>}><IntakeWorkspace /></React.Suspense>;
  else if (path === "/manage/assistant" || path === "/assistant") page = <React.Suspense fallback={<p role="status">Loading organizer assistant…</p>}><AssistantChat /></React.Suspense>;
  else if (managerCompetitionMatch) page = <CompetitionManager workspaceEventId={decodeURIComponent(managerCompetitionMatch[1])} />;
  else if (path === "/manage/competitions") page = <CompetitionManager />;
  else if (path === "/manage/teams") page = <TeamManager />;
  else if (path === "/manage/directory") page = <DirectoryManager />;
  else if (path === "/sign-in") page = <SignInPage />;
  else if (path === "/create-account") page = <CreateAccountPage />;
  else if (path === "/captain-invite") page = <CaptainInvite />;
  else if (path === "/competition-organizer-invite") page = <CompetitionOrganizerInvite />;
  else if (path === "/forgot-password") page = <ForgotPasswordPage />;
  else if (path === "/reset-password") page = <ResetPasswordPage />;
  else if (path === "/competitions") page = <CompetitionListing />;
  else if (path === "/teams") page = <TeamListing />;
  else if (path === "/players") page = <PlayerListing />;
  else if (personMatch) {
    try {
      const id = decodeURIComponent(personMatch[2]);
      page = personMatch[1] === "players" ? <PlayerPage id={id} /> : <SquadPage slug={id} />;
    } catch {
      page = <TeamListing />;
    }
  } else if (eventMatch) {
    try {
      const slug = decodeURIComponent(eventMatch[1]);
      page = eventMatch[2]
        ? <MatchPage slug={slug} matchId={decodeURIComponent(eventMatch[2])} />
        : <CompetitionDetail slug={slug} />;
    } catch {
      page = <CompetitionListing />;
    }
  } else if (path === "/") page = <LiveHome />;
  else page = (
    <main style={{ padding: "3rem" }}>
      <h1>Page not found</h1>
      <a href="/">Back to homepage</a>
    </main>
  );

  const privateRoute = path.startsWith("/manage/") || [
    "/sign-in",
    "/create-account",
    "/captain-invite",
    "/competition-organizer-invite",
    "/forgot-password",
    "/reset-password",
  ].includes(path);
  if (privateRoute) {
    applyPageSeo({
      title: "Account access | ArewaVanta",
      description: "Private ArewaVanta account and competition management.",
      path,
      noIndex: true,
    });
  } else if (path === "/register") {
    applyPageSeo({
      title: "Daily scrim registration | ArewaVanta",
      description: "Sign in to choose your team, pick a free daily slot and choose players from your account pool.",
      path,
    });
  } else if (![
    "/",
    "/leaderboard",
    "/competitions",
    "/teams",
    "/players",
    "/rules",
  ].includes(path) && !shortLeaderboard && !eventMatch && !personMatch) {
    applyPageSeo({
      title: "Page not found | ArewaVanta",
      description: "This ArewaVanta page could not be found.",
      path,
      noIndex: true,
    });
  }

  root.render(
    <React.StrictMode>
      <React.Fragment key={`${window.location.pathname}${window.location.search}`}>
        {page}
        <NotifyBanner />
      </React.Fragment>
      <AppUpdateNotice />
    </React.StrictMode>,
  );
}

function handleInternalNavigation(event: MouseEvent) {
  if (
    event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey ||
    event.shiftKey || event.altKey
  ) return;

  const source = event.target;
  const anchor = source instanceof Element ? source.closest("a") : null;
  if (!anchor || anchor.hasAttribute("download") || (anchor.target && anchor.target !== "_self")) return;

  const destination = new URL(anchor.href, window.location.href);
  if (destination.origin !== window.location.origin) return;

  const current = new URL(window.location.href);
  if (destination.pathname === current.pathname && destination.search === current.search) {
    if (destination.hash) return;
    event.preventDefault();
    return;
  }

  event.preventDefault();
  window.history.pushState(null, "", `${destination.pathname}${destination.search}${destination.hash}`);
  renderRoute();
  trackPageView();
  if (destination.hash) {
    requestAnimationFrame(() => {
      const id = decodeURIComponent(destination.hash.slice(1));
      const target = document.getElementById(id);
      const previousBehavior = document.documentElement.style.scrollBehavior;
      document.documentElement.style.scrollBehavior = "auto";
      target?.scrollIntoView();
      requestAnimationFrame(() => {
        document.documentElement.style.scrollBehavior = previousBehavior;
      });
    });
  } else {
    const previousBehavior = document.documentElement.style.scrollBehavior;
    document.documentElement.style.scrollBehavior = "auto";
    window.scrollTo(0, 0);
    requestAnimationFrame(() => {
      document.documentElement.style.scrollBehavior = previousBehavior;
    });
  }
}

function handlePopState() {
  renderRoute();
  trackPageView();
}

document.addEventListener("click", handleInternalNavigation);
window.addEventListener("popstate", handlePopState);
renderRoute();
trackPageView();
const stopUpdates = startAppUpdates();

if (import.meta.hot) {
  import.meta.hot.dispose(() => {
    stopUpdates();
    document.removeEventListener("click", handleInternalNavigation);
    window.removeEventListener("popstate", handlePopState);
  });
}
