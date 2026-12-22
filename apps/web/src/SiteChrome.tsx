import type { ReactNode } from "react";
import { getStoredToken } from "./authStorage";
import "./site.css";

const paths: Record<string, string> = {
  home: "M3 11 12 4l9 7v9a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z",
  trophy: "M7 4h10v4a5 5 0 0 1-10 0zM7 6H4a3 3 0 0 0 3 4M17 6h3a3 3 0 0 1-3 4M12 13v4M8 21h8M9 17h6",
  plus: "M12 5v14M5 12h14",
  flag: "M5 21V4h11l-2 4 2 4H5",
  users: "M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM2 21a7 7 0 0 1 14 0M16 3.5a4 4 0 0 1 0 7.5M22 21a7 7 0 0 0-4-6.3",
  user: "M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM4 21a8 8 0 0 1 16 0",
  arrow: "M5 12h14M13 6l6 6-6 6",
};

export function SiteIcon({ name, size = 22, stroke = 2 }: { name: keyof typeof paths; size?: number; stroke?: number }) {
  return (
    <svg viewBox="0 0 24 24" width={size} height={size} fill="none" stroke="currentColor" strokeWidth={stroke} strokeLinecap="round" strokeLinejoin="round" aria-hidden="true">
      <path d={paths[name]} />
    </svg>
  );
}

export function SiteMark({ size = 30 }: { size?: number }) {
  return (
    <svg viewBox="0 0 64 64" width={size} height={size} aria-hidden="true">
      <rect width="64" height="64" rx="12" fill="#f04432" />
      <path d="M11 47 28 13h9L20 47Zm18 0 8-16 8 16h10L37 13l-5 10 12 24Z" fill="#f3f1e9" />
    </svg>
  );
}

type Section = "home" | "standings" | "register" | "results" | "teams" | "players" | "rules" | null;

function currentSection(): Section {
  const path = window.location.pathname.replace(/\/+$/, "") || "/";
  if (path === "/") return "home";
  if (path === "/leaderboard" || path.startsWith("/l/")) return "standings";
  if (path === "/register" || path === "/manage/register") return "register";
  if (path.startsWith("/competitions")) return "results";
  if (path.startsWith("/teams") || path.startsWith("/squads") || path.startsWith("/clans")) return "teams";
  if (path.startsWith("/players")) return "players";
  if (path.startsWith("/rules")) return "rules";
  return null;
}

const links: { id: Exclude<Section, null>; href: string; label: string; icon: keyof typeof paths }[] = [
  { id: "home", href: "/", label: "Home", icon: "home" },
  { id: "standings", href: "/leaderboard", label: "Standings", icon: "trophy" },
  { id: "register", href: "/register", label: "Register", icon: "plus" },
  { id: "results", href: "/competitions", label: "Results", icon: "flag" },
  { id: "teams", href: "/teams", label: "Teams", icon: "users" },
];

/** The one header every public page uses: brand, desktop links, Register and the account button. */
export function SiteHeader() {
  const section = currentSection();
  const signedIn = !!getStoredToken();
  return (
    <header className="site-bar">
      <div className="site-bar-inner">
        <a className="site-brand" href="/" aria-label="ArewaVanta home"><SiteMark /><span>arewavanta<i>.</i></span></a>
        <nav className="site-links" aria-label="Main navigation">
          {[...links.filter((l) => l.id !== "register"), { id: "players" as const, href: "/players", label: "Players", icon: "user" as const }, { id: "rules" as const, href: "/rules", label: "Rules", icon: "flag" as const }].map((link) => (
            <a key={link.id} href={link.href} aria-current={section === link.id ? "page" : undefined}>{link.label}</a>
          ))}
        </nav>
        <a className="site-register" href="/register">Register</a>
        <a className="site-account" href={signedIn ? "/manage/competitions" : "/sign-in"} aria-label={signedIn ? "Your account" : "Sign in"}><SiteIcon name="user" size={19} /></a>
      </div>
    </header>
  );
}

/** Phone tab bar, fixed to the bottom of the screen. Hidden on wide screens, where the header carries the links. */
export function SiteTabs() {
  const section = currentSection();
  return (
    <>
      <div className="site-tabs-space" aria-hidden="true" />
      <nav className="site-tabs" aria-label="Sections">
        {links.map((link) => link.id === "register" ? (
          <a key={link.id} href={link.href} className="site-tab site-tab-main" aria-current={section === link.id ? "page" : undefined}>
            <span><SiteIcon name="plus" size={26} stroke={2.6} /></span><b>{link.label}</b>
          </a>
        ) : (
          <a key={link.id} href={link.href} className={`site-tab${section === link.id ? " is-on" : ""}`} aria-current={section === link.id ? "page" : undefined}>
            <SiteIcon name={link.icon} /><b>{link.label}</b>
          </a>
        ))}
      </nav>
    </>
  );
}

export function SiteFooter() {
  return (
    <footer className="site-foot">
      <div className="site-foot-inner">
        <a className="site-brand" href="/"><SiteMark size={26} /><span>arewavanta<i>.</i></span></a>
        <nav aria-label="Footer">
          <a href="/rules">Rules</a>
          <a href="/players">Players</a>
          <a href="/competitions">All competitions</a>
          <a href="/manage/competitions">Organizer sign-in</a>
        </nav>
        <p>Arewa CODM Battle Royale · Northern Nigeria</p>
      </div>
    </footer>
  );
}

/** Header, page, footer and phone tabs together, for pages that have no frame of their own. */
export function SiteFrame({ children, className = "" }: { children: ReactNode; className?: string }) {
  return (
    <div className={`site-page ${className}`}>
      <a className="skip-link" href="#content">Skip to content</a>
      <SiteHeader />
      <main id="content">{children}</main>
      <SiteFooter />
      <SiteTabs />
    </div>
  );
}
