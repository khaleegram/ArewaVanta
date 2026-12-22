import { useState } from "react";
import { api, ApiError } from "./api/client";
import { SiteFrame } from "./SiteChrome";
import { storeToken } from "./authStorage";
import "./account-flow.css";

function nextTarget(): string {
  const next = new URLSearchParams(window.location.search).get("next");
  return next && next.startsWith("/") && !next.startsWith("//") ? next : "/register";
}

function accountError(error: unknown): string {
  if (error instanceof ApiError) {
    const messages = [error.message, ...Object.values(error.errors).flat()].filter(Boolean);
    return [...new Set(messages)].join(" ");
  }
  if (error instanceof Error && error.message) return error.message;
  return "We couldn’t complete that request. Check your connection and try again.";
}

function AccountTabs({ active, next }: { active: "signin" | "create"; next: string }) {
  return <nav className="account-tabs" aria-label="Account access">
    <a href={`/sign-in?next=${encodeURIComponent(next)}`} aria-current={active === "signin" ? "page" : undefined}>Sign in</a>
    <a href={`/create-account?next=${encodeURIComponent(next)}`} aria-current={active === "create" ? "page" : undefined}>Create account</a>
  </nav>;
}

export function SignInPage() {
  const next = nextTarget();
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");

  async function submit(event: React.FormEvent) {
    event.preventDefault();
    if (busy) return;
    setBusy(true);
    setError("");
    try {
      const { data } = await api.login(email.trim(), password);
      storeToken(data.token);
      window.location.assign(next);
    } catch (caught) {
      setError(accountError(caught));
      setBusy(false);
    }
  }

  return <SiteFrame className="account-page">
    <div className="account-wrap">
      <section className="account-card" aria-labelledby="signin-title">
        <AccountTabs active="signin" next={next} />
        <p className="account-eyebrow">AREWAVANTA ACCOUNTS</p>
        <h1 id="signin-title">Sign in<span>.</span></h1>
        <p className="account-copy">Sign in to manage your teams, account player pool and daily scrim registrations.</p>
        <form className="account-form" onSubmit={(event) => void submit(event)}>
          <label>
            Email
            <input
              type="email"
              required
              maxLength={255}
              autoComplete="username"
              autoCapitalize="none"
              value={email}
              onChange={(event) => setEmail(event.target.value)}
              disabled={busy}
            />
          </label>
          <label>
            Password
            <input
              type="password"
              required
              maxLength={255}
              autoComplete="current-password"
              value={password}
              onChange={(event) => setPassword(event.target.value)}
              disabled={busy}
            />
          </label>
          <div className="account-row">
            <span />
            <a href={email.trim() ? `/forgot-password?email=${encodeURIComponent(email.trim())}` : "/forgot-password"}>Forgot password?</a>
          </div>
          {error && <p className="account-error" role="alert">{error}</p>}
          <button className="account-submit" disabled={busy}>
            {busy ? "Signing in…" : "Sign in"}
          </button>
        </form>
      </section>
    </div>
  </SiteFrame>;
}

export function CreateAccountPage() {
  const next = nextTarget();
  const [name, setName] = useState("");
  const [email, setEmail] = useState("");
  const [password, setPassword] = useState("");
  const [confirmation, setConfirmation] = useState("");
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState("");

  async function submit(event: React.FormEvent) {
    event.preventDefault();
    if (busy) return;
    if (password !== confirmation) {
      setError("The passwords do not match.");
      return;
    }
    setBusy(true);
    setError("");
    try {
      const { data } = await api.register({
        name: name.trim(),
        email: email.trim(),
        password,
        password_confirmation: confirmation,
      });
      storeToken(data.token);
      window.location.assign(next);
    } catch (caught) {
      setError(accountError(caught));
      setBusy(false);
    }
  }

  return <SiteFrame className="account-page">
    <div className="account-wrap">
      <section className="account-card" aria-labelledby="create-account-title">
        <AccountTabs active="create" next={next} />
        <p className="account-eyebrow">NEW AREWAVANTA ACCOUNT</p>
        <h1 id="create-account-title">Create account<span>.</span></h1>
        <p className="account-copy">One account keeps your teams, player pool and daily scrim registrations together. After creating it, choose a team or create one for the day.</p>
        <form className="account-form" onSubmit={(event) => void submit(event)}>
          <label>
            Your name
            <input
              required
              maxLength={255}
              autoComplete="name"
              value={name}
              onChange={(event) => setName(event.target.value)}
              disabled={busy}
            />
          </label>
          <label>
            Email
            <input
              type="email"
              required
              maxLength={255}
              autoComplete="email"
              autoCapitalize="none"
              value={email}
              onChange={(event) => setEmail(event.target.value)}
              disabled={busy}
            />
          </label>
          <label>
            Password
            <input
              type="password"
              required
              minLength={12}
              maxLength={255}
              autoComplete="new-password"
              value={password}
              onChange={(event) => setPassword(event.target.value)}
              disabled={busy}
            />
            <small>Use at least 12 characters.</small>
          </label>
          <label>
            Confirm password
            <input
              type="password"
              required
              minLength={12}
              maxLength={255}
              autoComplete="new-password"
              value={confirmation}
              onChange={(event) => setConfirmation(event.target.value)}
              disabled={busy}
            />
          </label>
          {error && <p className="account-error" role="alert">{error}</p>}
          <button className="account-submit" disabled={busy}>
            {busy ? "Creating account…" : "Create account"}
          </button>
        </form>
      </section>
    </div>
  </SiteFrame>;
}
